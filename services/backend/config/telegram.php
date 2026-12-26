<?php

return [
    // Реальное подключение бота — отдельная эксплуатационная приёмка.
    'enabled' => env('TELEGRAM_ENABLED', false),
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
