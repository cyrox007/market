<?php

return [
    'mode' => env('FISCAL_MODE', 'off'),
    'live' => env('FISCAL_LIVE', false),
    // Read-only OFD status; enable only after the merchant confirms access.
    'sber_readback_enabled' => env('FISCAL_SBER_READBACK_ENABLED', false),
    'ferma_readback_enabled' => env('FISCAL_FERMA_READBACK_ENABLED', false),
    'cutover_at' => env('FISCAL_CUTOVER_AT'),
    'inn' => env('FERMA_INN', '4823025960'),
    'device_id' => env('FERMA_DEVICE_ID'),
    'login' => env('FERMA_LOGIN'),
    'password' => env('FERMA_PASSWORD'),
    'taxation' => env('FERMA_TAXATION'),
    'goods_vat' => env('FERMA_GOODS_VAT'),
    'services_vat' => env('FERMA_SERVICES_VAT'),
    'settlement_address' => env('FERMA_SETTLEMENT_ADDRESS'),
];
