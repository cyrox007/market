<?php

return [
    // Переключение выбирается в транзакции нового факта. Старые очереди сохраняют прежний маршрут.
    'mail' => [
        'created' => env('CUSTOMER_NOTIFICATION_MAIL_CREATED', false),
        'status' => env('CUSTOMER_NOTIFICATION_MAIL_STATUS', false),
        'cancelled' => env('CUSTOMER_NOTIFICATION_MAIL_CANCELLED', false),
        'extended' => env('CUSTOMER_NOTIFICATION_MAIL_EXTENDED', false),
        'support_reply' => env('CUSTOMER_NOTIFICATION_MAIL_SUPPORT_REPLY', false),
    ],
    'web_push' => [
        'enabled' => env('CUSTOMER_NOTIFICATION_WEB_PUSH_ENABLED', false),
        'subject' => env('CUSTOMER_NOTIFICATION_WEB_PUSH_SUBJECT'),
        'public_key' => env('CUSTOMER_NOTIFICATION_WEB_PUSH_PUBLIC_KEY'),
        'private_key' => env('CUSTOMER_NOTIFICATION_WEB_PUSH_PRIVATE_KEY'),
    ],
    'telegram_enabled' => env('CUSTOMER_NOTIFICATION_TELEGRAM_ENABLED', false),
    'recovery_enabled' => env('CUSTOMER_NOTIFICATION_RECOVERY_ENABLED', true),
];
