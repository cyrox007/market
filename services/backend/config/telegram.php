<?php

return [
    // Реальное подключение бота — отдельная эксплуатационная приёмка.
    'enabled' => env('TELEGRAM_ENABLED', false),
    'checkout_enabled' => env('TELEGRAM_CHECKOUT_ENABLED', false),
    'legal_version' => env('TELEGRAM_LEGAL_VERSION'),
    // Empty disables photo delivery. Must match the HTTPS public Media disk origin.
    'public_media_origin' => env('TELEGRAM_PUBLIC_MEDIA_ORIGIN'),
    'bots' => [
        'test' => [
            'id' => env('TELEGRAM_TEST_BOT_ID'),
            'token' => env('TELEGRAM_TEST_BOT_TOKEN'),
            'secret' => env('TELEGRAM_TEST_WEBHOOK_SECRET'),
        ],
        'production' => [
            'id' => env('TELEGRAM_PRODUCTION_BOT_ID'),
            'token' => env('TELEGRAM_PRODUCTION_BOT_TOKEN'),
            'secret' => env('TELEGRAM_PRODUCTION_WEBHOOK_SECRET'),
        ],
    ],
];
