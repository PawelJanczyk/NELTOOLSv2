<?php

return [
    'admin_email' => env('ADMIN_EMAIL'),
    'admin_password' => env('ADMIN_PASSWORD'),

    'shopify' => [
        'shop_domain' => env('SHOPIFY_SHOP_DOMAIN'),
        'admin_access_token' => env('SHOPIFY_ADMIN_ACCESS_TOKEN'),
        // Dane aplikacji — pozwalają aplikacji samodzielnie odnowić token po wygaśnięciu.
        'client_id' => env('SHOPIFY_CLIENT_ID'),
        'client_secret' => env('SHOPIFY_CLIENT_SECRET'),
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

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        // Domyślny model — tani i wystarczający do przeredagowania tytułów/opisów.
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
        // Dokładniejszy model do porównywania zdjęć przy wystawianiu na Allegro (używany rzadko).
        'vision_model' => env('OPENAI_VISION_MODEL', 'gpt-4.1'),
        // Ceny za 1 mln tokenów (USD) — do szacowania kosztu. Aktualizowalne w .env.
        'price_input_per_1m' => (float) env('OPENAI_PRICE_INPUT', 0.40),
        'price_output_per_1m' => (float) env('OPENAI_PRICE_OUTPUT', 1.60),
        'usd_pln' => (float) env('OPENAI_USD_PLN', 4.0),
    ],

    // Hurtownia DropXL (feed.vidaxl.io). Linki zawierają prywatny klucz — tylko w .env, nigdy w repo.
    // Facebook + Instagram (Graph API). Token wklejany w panelu (zakładka Social), nie w .env.
    'meta' => [
        'graph_version' => env('META_GRAPH_VERSION', 'v24.0'),
    ],

    // Allegro: Client ID i Client Secret wpisywane w panelu (zakładka Allegro), nie w .env.
    'allegro' => [
        'app_name' => env('ALLEGRO_APP_NAME', 'NELTOOLS'), // taka sama nazwa jak aplikacji na apps.developer.allegro.pl
        'sandbox' => (bool) env('ALLEGRO_SANDBOX', false),
    ],

    'trends' => [
        'pause_ms' => (int) env('TRENDS_PAUSE_MS', 1500), // przerwa między zapytaniami do Google Trends
    ],

    'dropxl' => [
        'feed_url' => env('DROPXL_FEED_URL'),     // główny plik: vidaXL_pl_dropshipping.csv.zip (raz na dobę)
        'offer_url' => env('DROPXL_OFFER_URL'),   // stany i ceny: vidaXL_pl_dropshipping_offer.csv (co godzinę)
        'download_timeout' => (int) env('DROPXL_DOWNLOAD_TIMEOUT', 900),
        'catalog_time' => env('DROPXL_CATALOG_TIME', '04:30'), // codzienne odświeżenie katalogu
        // Przycisk „Synchronizuj” uruchamia proces w tle od razu (nie czeka na harmonogram).
        'background_launch' => (bool) env('DROPXL_BACKGROUND_LAUNCH', true),
        'php_binary' => env('DROPXL_PHP_BINARY'), // puste = wykryj automatycznie (php CLI)
    ],
];
