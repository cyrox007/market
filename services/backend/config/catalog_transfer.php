<?php

return [
    'ozon_production_write' => (bool) env('CATALOG_TRANSFER_OZON_PRODUCTION_WRITE', false),
    'ozon_client_id' => env('CATALOG_TRANSFER_OZON_CLIENT_ID'),
    'ozon_api_key' => env('CATALOG_TRANSFER_OZON_API_KEY'),
    // Ozon description category and type, joined by a colon, mapped to a site taxon ID.
    'ozon_categories' => [],
];
