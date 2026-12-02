<?php

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/../hostedai_brand.php';
require_once __DIR__ . '/../hostedai_wallet.php';

/**
 * Decides a new client's Hosted AI Wallet currency once, at signup, based
 * on which Multibrand domain they signed up under:
 *   - local/Tunisia brand domain  -> TND, always
 *   - international brand domain  -> whatever currency WHMCS's own
 *     multi-currency system already assigned this client (tblclients.currency)
 *
 * Fires on WHMCS's native ClientAdd hook point — real signup, real
 * $_SERVER['HTTP_HOST'] — not on provisioning (CreateAccount), which can be
 * delayed/admin-triggered and has no reliable request context.
 *
 * Creates the wallet row immediately with balance 0 so the currency is
 * locked in before any top-up/usage ever touches it; a client who somehow
 * already has a wallet row (shouldn't happen for a brand-new signup) is
 * left untouched rather than overwritten.
 */
add_hook('ClientAdd', 1, function ($vars) {
    $clientId = (int) ($vars['userid'] ?? 0);
    if ($clientId <= 0) {
        return;
    }

    hostedai_wallet_ensure_tables();

    $existing = Capsule::table('mod_hostedai_wallet')->where('client_id', $clientId)->first();
    if ($existing) {
        return;
    }

    $host = $_SERVER['HTTP_HOST'] ?? '';
    $currency = hostedai_brand_decide_currency($host, $clientId);

    Capsule::table('mod_hostedai_wallet')->insert([
        'client_id'  => $clientId,
        'balance'    => 0,
        'currency'   => $currency,
        'updated_at' => gmdate('Y-m-d H:i:s'),
    ]);

    logActivity("hostedai brand currency: client {$clientId} signed up via host '{$host}' -> wallet currency {$currency}");
});
