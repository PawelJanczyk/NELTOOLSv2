<?php

return [
    'admin_email' => env('ADMIN_EMAIL'),
    'admin_password' => env('ADMIN_PASSWORD'),

    'shopify' => [
        'shop_domain' => env('SHOPIFY_SHOP_DOMAIN'),
        'admin_access_token' => env('SHOPIFY_ADMIN_ACCESS_TOKEN'),
        'api_version' => env('SHOPIFY_API_VERSION', '2026-04'),
        'location_id' => env('SHOPIFY_LOCATION_ID'),
        // Bezpiecznik: dopóki false, aplikacja NIGDY nie wykonuje zapisów do Shopify.
        'enable_writes' => filter_var(env('SHOPIFY_ENABLE_WRITES', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'songmics' => [
        // Domyślny URL feedu — może być nadpisany w ustawieniach w bazie.
        'default_csv_url' => env('SONGMICS_CSV_URL', 'https://emes-eu2.songmics.com/pl/songmics-product-2b.csv'),
        'download_timeout' => (int) env('SONGMICS_DOWNLOAD_TIMEOUT', 120),
    ],
];
