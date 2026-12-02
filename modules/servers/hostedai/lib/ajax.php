<?php

// Set headers for AJAX response
header('Content-Type: application/json');

// Initialize WHMCS if not already done
if (!defined('WHMCS')) {
    $possiblePaths = [
        dirname(dirname(dirname(dirname(__FILE__)))) . '/init.php',
        '../../../init.php',
        '../../../../init.php',
        dirname($_SERVER['DOCUMENT_ROOT']) . '/init.php',
        $_SERVER['DOCUMENT_ROOT'] . '/init.php'
    ];
    
    $whmcsInitialized = false;
    foreach ($possiblePaths as $path) {
        if (file_exists($path)) {
            require_once $path;
            $whmcsInitialized = true;
            break;
        }
    }
    
    if (!$whmcsInitialized) {
        // No path details in the response — this is reachable by anyone,
        // logged in or not, and server filesystem paths are nobody's
        // business. The real paths tried are still in the server's own
        // error/activity log if this ever needs debugging.
        error_log('hostedai ajax.php: WHMCS initialization failed. Tried paths: ' . implode(', ', $possiblePaths));
        echo json_encode([
            'success' => false,
            'message' => 'WHMCS initialization failed'
        ]);
        exit;
    }
}

use WHMCS\Module\Server\HosteDai\Helper;
use WHMCS\Database\Capsule;

if (!defined('HOSTEDAI_TERMINAL_JWT_SECRET')) {
    // The real secret lives outside the webroot entirely — in Plesk's
    // per-domain "private/" folder, a sibling of httpdocs/ that the
    // webserver never serves no matter what (unlike a file sitting
    // inside the module, which only stays safe as long as PHP keeps
    // executing it correctly). That file just does:
    //   <?php define('HOSTEDAI_TERMINAL_JWT_SECRET', 'the-real-secret');
    // Must match TERMINAL_JWT_SECRET in the terminal-sidecar's systemd
    // environment exactly. Generate one with: openssl rand -hex 32
    $secretsFile = dirname($_SERVER['DOCUMENT_ROOT']) . '/private/hostedai-secrets.php';
    if (file_exists($secretsFile)) {
        require $secretsFile;
    } else {
        define('HOSTEDAI_TERMINAL_JWT_SECRET', '');
    }
}

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'generate_terminal_token') {
        generateTerminalToken();
    } elseif ($action === 'check_service_status') {
        checkServiceStatus();
    } else {
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
}

/**
 * Mints a short-lived, single-use token for the browser SSH terminal
 * sidecar, carrying only an instance ID — never the SSH password. The
 * sidecar fetches live credentials itself from Hosted AI at connection
 * time, so nothing more sensitive than an instance reference ever sits
 * in a token the browser holds or that rides in a URL. The token
 * expires in 2 minutes and can only open one session.
 *
 * Ownership is checked against the logged-in client's own session
 * ($_SESSION['uid']), not anything the client supplies — the client only
 * ever sends a service_id.
 */
function generateTerminalToken()
{
    try {
        // check_token("WHMCS.default") only ever succeeds when a page is
        // loaded through WHMCS's real front controller (clientarea.php),
        // which runs the full framework bootstrap. This file is reached
        // via lib/terminal.php's own minimal, manual init.php require —
        // not equivalent — so check_token() can never pass here (confirmed
        // in production: every single call logged "Invalid CSRF Protection
        // Token", even for a legitimate same-browser request). A same-
        // origin check accomplishes the thing CSRF protection actually
        // needs here — reject a request that didn't originate from this
        // site — without depending on WHMCS-internal session state this
        // script never properly initializes.
        if (!hostedai_terminal_verify_same_origin()) {
            logActivity('hostedai terminal: token request rejected — Origin/Referer did not match this site');
            echo json_encode(['success' => false, 'message' => 'Invalid request origin']);
            return;
        }

        if (empty($_SESSION['uid'])) {
            echo json_encode(['success' => false, 'message' => 'Not logged in']);
            return;
        }

        $serviceId = (int) ($_POST['service_id'] ?? 0);
        if (!$serviceId) {
            echo json_encode(['success' => false, 'message' => 'Missing service_id']);
            return;
        }

        $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
        if (!$service || (int) $service->userid !== (int) $_SESSION['uid']) {
            logActivity("hostedai terminal: denied token request for service #{$serviceId} (session client #{$_SESSION['uid']})");
            echo json_encode(['success' => false, 'message' => 'Service not found']);
            return;
        }

        if ($service->domainstatus !== 'Active') {
            logActivity("hostedai terminal: denied token request for service #{$serviceId} — status is {$service->domainstatus}, not Active");
            echo json_encode(['success' => false, 'message' => 'This service is not active.']);
            return;
        }

        // Confirm this service actually belongs to the hostedai module before
        // touching any server credentials — same safety goal as the old
        // tblservers-type check, but verified via the product's own
        // servertype instead of requiring this specific service to have an
        // individual WHMCS Server assigned. tblhosting.server is 0 for any
        // service whose product only configures a GPU Pool (Module Settings)
        // and never a WHMCS "Server" — common for Pay Per Use products.
        // Helper's own constructor already falls back to "the one
        // hostedai-type server" whenever no serverhostname/serverpassword is
        // passed in (see Helper.php), which is exactly how every other
        // hostedai.php function (CreateAccount, ClientArea, etc.) already
        // gets its credentials — so do the same here instead of requiring an
        // exact per-service server match that may never exist.
        $product = Capsule::table('tblproducts')->where('id', $service->packageid)->first();
        if (!$product || $product->servertype !== 'hostedai') {
            logActivity("hostedai terminal: denied token request for service #{$serviceId} — product servertype is not hostedai");
            echo json_encode(['success' => false, 'message' => 'Service not found']);
            return;
        }

        $helper = new Helper();

        $instanceId = $helper->getPoolSubscriptionIdFromNotes($serviceId);
        if (empty($instanceId)) {
            echo json_encode(['success' => false, 'message' => 'Instance not provisioned yet']);
            return;
        }

        $credResponse = $helper->getInstanceCredentials($instanceId);
        if ($credResponse['httpcode'] != 200 || empty($credResponse['result'])) {
            echo json_encode(['success' => false, 'message' => 'Could not retrieve SSH credentials']);
            return;
        }

        $cred = $credResponse['result'];
        if (empty($cred->ip) || empty($cred->username) || empty($cred->password)) {
            echo json_encode(['success' => false, 'message' => 'SSH credentials not available yet']);
            return;
        }

        if (HOSTEDAI_TERMINAL_JWT_SECRET === '') {
            logActivity('hostedai terminal: HOSTEDAI_TERMINAL_JWT_SECRET is not configured in ajax.php');
            echo json_encode(['success' => false, 'message' => 'Terminal feature is not configured yet']);
            return;
        }

        // The token carries only the instance ID — never the SSH password.
        // The sidecar fetches live credentials itself, directly from
        // Hosted AI, at connection time. A signed JWT is not an encrypted
        // one: anything embedded in it is trivially recoverable by
        // base64-decoding the payload, and this token also rides in the
        // WebSocket URL (so it lands in reverse-proxy access logs) — it
        // must never carry anything more sensitive than an instance
        // reference.
        $payload = [
            'jti' => bin2hex(random_bytes(16)),
            'exp' => time() + 120,
            'instanceId' => $instanceId,
            // Lets the sidecar poll check_service_status (below) while a
            // session is open, so a service suspended mid-session gets its
            // terminal killed instead of running indefinitely.
            'serviceId' => $serviceId,
        ];

        $token = hostedai_terminal_jwt_encode($payload, HOSTEDAI_TERMINAL_JWT_SECRET);

        echo json_encode(['success' => true, 'token' => $token]);
    } catch (Exception $e) {
        logActivity('hostedai terminal token AJAX error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'An error occurred']);
    }
}

/**
 * Server-to-server only — called by the terminal sidecar itself (not a
 * browser, no session/cookies involved), polled periodically for the
 * lifetime of an open terminal session, so a service suspended mid-
 * session gets its terminal killed instead of running indefinitely.
 * Authenticated with the same shared secret the sidecar already holds
 * (the signing secret) rather than a WHMCS session, since the caller
 * has none.
 */
function checkServiceStatus()
{
    try {
        $secret = $_POST['secret'] ?? '';
        if (HOSTEDAI_TERMINAL_JWT_SECRET === '' || !hash_equals(HOSTEDAI_TERMINAL_JWT_SECRET, (string) $secret)) {
            echo json_encode(['success' => false, 'message' => 'Unauthorized']);
            return;
        }

        $serviceId = (int) ($_POST['service_id'] ?? 0);
        if (!$serviceId) {
            echo json_encode(['success' => false, 'message' => 'Missing service_id']);
            return;
        }

        $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
        echo json_encode([
            'success' => true,
            'active'  => (bool) ($service && $service->domainstatus === 'Active'),
        ]);
    } catch (Exception $e) {
        logActivity('hostedai check_service_status error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'An error occurred']);
    }
}

/**
 * Same-origin check used in place of WHMCS's check_token() for the
 * terminal token endpoint (see generateTerminalToken()). Accepts the
 * request only if its Origin (preferred — sent by fetch()/XHR POSTs in
 * every modern browser) or, failing that, its Referer, matches this
 * site's own scheme+host. Rejects if neither header is present at all,
 * rather than failing open.
 */
function hostedai_terminal_verify_same_origin()
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!$host) {
        return false;
    }

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $originHost = parse_url($origin, PHP_URL_HOST);
        return $originHost !== null && strcasecmp($originHost, parse_url('http://' . $host, PHP_URL_HOST)) === 0;
    }

    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if ($referer !== '') {
        $refererHost = parse_url($referer, PHP_URL_HOST);
        return $refererHost !== null && strcasecmp($refererHost, parse_url('http://' . $host, PHP_URL_HOST)) === 0;
    }

    return false;
}

/** Minimal dependency-free HS256 JWT encoder — matches what the Node
 *  sidecar verifies with jsonwebtoken's jwt.verify(). */
function hostedai_terminal_jwt_encode(array $payload, $secret)
{
    $header = ['typ' => 'JWT', 'alg' => 'HS256'];
    $segments = [
        hostedai_terminal_base64url_encode(json_encode($header)),
        hostedai_terminal_base64url_encode(json_encode($payload)),
    ];
    $signingInput = implode('.', $segments);
    $signature = hash_hmac('sha256', $signingInput, $secret, true);
    $segments[] = hostedai_terminal_base64url_encode($signature);
    return implode('.', $segments);
}

function hostedai_terminal_base64url_encode($data)
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}