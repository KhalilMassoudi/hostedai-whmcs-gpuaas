<?php

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Multibrand brand -> wallet currency.
 *
 * No domain is ever hardcoded in PHP — Multibrand's own brand/domain
 * mapping is ionCube-encoded and not readable from here, and domains can
 * change over time, so the local/Tunisia brand domain list is a plain
 * admin-editable setting instead: Setup > Addon Modules > Hosted AI Brand
 * Currency > Configure (see modules/addons/hostedai_brand/hostedai_brand.php),
 * one domain per line. No database access needed to change it.
 *
 * Any domain not listed there is treated as international (see
 * hostedai_brand_is_local_domain below) — so the field only ever needs to
 * carry the local/Tunisia brand domain(s), not every international one.
 */

const HOSTEDAI_BRAND_ADDON_MODULE = 'hostedai_brand';

/** The configured local/Tunisia brand domains, lowercased and trimmed. */
function hostedai_brand_get_local_domains()
{
    $raw = Capsule::table('tbladdonmodules')
        ->where('module', HOSTEDAI_BRAND_ADDON_MODULE)
        ->where('setting', 'local_domains')
        ->value('value');

    if (empty($raw)) {
        return [];
    }

    $domains = preg_split('/[\r\n,]+/', $raw);
    $domains = array_map(function ($d) {
        return strtolower(trim($d));
    }, $domains);

    return array_values(array_filter($domains, function ($d) {
        return $d !== '';
    }));
}

/**
 * Whether $host (e.g. $_SERVER['HTTP_HOST']) is one of the domains
 * configured as the local/Tunisia brand. Anything not listed — including
 * an empty/unknown host, or the addon module not yet configured/activated —
 * is treated as international, never as local by default, so a missing or
 * stale setting can only make us under- not over-apply the TND rule.
 */
function hostedai_brand_is_local_domain($host)
{
    $host = strtolower(trim((string) $host));
    if ($host === '') {
        return false;
    }

    return in_array($host, hostedai_brand_get_local_domains(), true);
}

/**
 * Decide the wallet currency for a client based on which brand domain they
 * signed up under:
 *  - local/Tunisia brand domain -> always TND
 *  - any other (international) domain -> whatever currency WHMCS's own
 *    multi-currency system already assigned this client (tblclients.currency),
 *    since that system already decides EUR vs USD vs GBP etc. per client —
 *    this never re-decides that, just reads it.
 *
 * Falls back to 'USD' only if the client row or its currency can't be
 * resolved at all (should not happen in practice).
 */
function hostedai_brand_decide_currency($host, $clientId)
{
    if (hostedai_brand_is_local_domain($host)) {
        return 'TND';
    }

    $client = Capsule::table('tblclients')->where('id', $clientId)->first();
    if (!$client || empty($client->currency)) {
        return 'USD';
    }

    $code = Capsule::table('tblcurrencies')->where('id', $client->currency)->value('code');
    return $code ?: 'USD';
}
