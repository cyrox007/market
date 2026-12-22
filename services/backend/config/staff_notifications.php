<?php

return [
    'recovery_enabled' => env('STAFF_NOTIFICATIONS_RECOVERY_ENABLED', false),

    // Служебные письма используют отдельный экземпляр штатного прямого SMTP.
    'mailer' => env('STAFF_NOTIFICATIONS_MAILER', 'smtp'),

    'events' => [
        \App\Services\StaffNotifications\NewOrderEvent::CODE => \App\Services\StaffNotifications\NewOrderEvent::class,
    ],
    'channels' => [
        'mail' => \App\Services\StaffNotifications\MailDeliveryChannel::class,
    ],
];
