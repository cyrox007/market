<?php

return [
    'recovery_enabled' => env('STAFF_NOTIFICATIONS_RECOVERY_ENABLED', false),

    // Служебные письма используют отдельный экземпляр штатного прямого SMTP.
    'mailer' => env('STAFF_NOTIFICATIONS_MAILER', 'smtp'),

    // Fail closed: новый UUID задаётся при каждом явном включении.
    'mail_enabled' => env('STAFF_NOTIFICATIONS_MAIL_ENABLED', false),
    'mail_activation_id' => env('STAFF_NOTIFICATIONS_MAIL_ACTIVATION_ID') ?: null,

    'web_push' => [
        'enabled' => env('STAFF_NOTIFICATION_WEB_PUSH_ENABLED', false),
        'activation_id' => env('STAFF_NOTIFICATION_WEB_PUSH_ACTIVATION_ID'),
        'subject' => env('STAFF_NOTIFICATION_WEB_PUSH_SUBJECT'),
        'public_key' => env('STAFF_NOTIFICATION_WEB_PUSH_PUBLIC_KEY'),
        'private_key' => env('STAFF_NOTIFICATION_WEB_PUSH_PRIVATE_KEY'),
    ],

    'events' => [
        \App\Services\StaffNotifications\SupportNewEvent::CODE => \App\Services\StaffNotifications\SupportNewEvent::class,
        \App\Services\StaffNotifications\SupportMessageEvent::CODE => \App\Services\StaffNotifications\SupportMessageEvent::class,
        \App\Services\StaffNotifications\SupportReviewEvent::CODE => \App\Services\StaffNotifications\SupportReviewEvent::class,
        \App\Services\StaffNotifications\SupportReviewOverdueEvent::CODE => \App\Services\StaffNotifications\SupportReviewOverdueEvent::class,
        \App\Services\StaffNotifications\FiscalFailureEvent::CODE => \App\Services\StaffNotifications\FiscalFailureEvent::class,
        \App\Services\StaffNotifications\NewOrderEvent::CODE => \App\Services\StaffNotifications\NewOrderEvent::class,
        \App\Services\StaffNotifications\OrderCancelledEvent::CODE => \App\Services\StaffNotifications\OrderCancelledEvent::class,
        \App\Services\StaffNotifications\OrderCancellationRequestedEvent::CODE => \App\Services\StaffNotifications\OrderCancellationRequestedEvent::class,
    ],
    'channels' => [
        'mail' => \App\Services\StaffNotifications\MailDeliveryChannel::class,
        'web_push' => \App\Services\StaffNotifications\WebPush\StaffPushDeliveryChannel::class,
    ],
];
