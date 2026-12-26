<?php

return [
    // Переключение выбирается в транзакции нового факта. Старые очереди сохраняют прежний маршрут.
    'mail' => [
        'created' => env('CUSTOMER_NOTIFICATION_MAIL_CREATED', false),
        'status' => env('CUSTOMER_NOTIFICATION_MAIL_STATUS', false),
        'cancelled' => env('CUSTOMER_NOTIFICATION_MAIL_CANCELLED', false),
        'extended' => env('CUSTOMER_NOTIFICATION_MAIL_EXTENDED', false),
    ],
    'telegram_enabled' => env('CUSTOMER_NOTIFICATION_TELEGRAM_ENABLED', false),
    'recovery_enabled' => env('CUSTOMER_NOTIFICATION_RECOVERY_ENABLED', true),
];
