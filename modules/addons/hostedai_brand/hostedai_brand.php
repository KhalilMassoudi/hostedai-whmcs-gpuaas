<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Hosted AI Brand Currency — lets an admin maintain the local/Tunisia
 * Multibrand domain list from the WHMCS admin panel (Setup > Addon Modules
 * > Hosted AI Brand Currency > Configure), instead of editing the database
 * directly. Read by includes/hostedai_brand.php.
 */

function hostedai_brand_config()
{
    return [
        'name'        => 'Hosted AI Brand Currency',
        'description' => 'Lists which Multibrand domain(s) count as the local/Tunisia brand for Hosted AI Wallet currency. Any signup domain not listed here is treated as international and uses the currency WHMCS already assigned that client.',
        'version'     => '1.0',
        'author'      => 'Hosted AI',
        'fields'      => [
            'local_domains' => [
                'FriendlyName' => 'Local / Tunisia Brand Domain(s)',
                'Type'         => 'textarea',
                'Rows'         => '5',
                'Cols'         => '60',
                'Description'  => 'One domain per line (e.g. secure.example.com), no http:// and no trailing slash. A client who signs up under one of these domains always gets a TND wallet.',
                'Default'      => '',
            ],
        ],
    ];
}

function hostedai_brand_activate()
{
    return ['status' => 'success', 'description' => 'Hosted AI Brand Currency activated.'];
}

function hostedai_brand_deactivate()
{
    return ['status' => 'success'];
}

function hostedai_brand_output(array $vars)
{
    echo '<p>Configure the local/Tunisia brand domain(s) under the <strong>Configure</strong> tab above. '
       . 'Every domain listed there gets a TND wallet at signup; every other domain is treated as international.</p>';
}
