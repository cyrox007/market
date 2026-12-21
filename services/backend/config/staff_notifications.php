<?php

return [
    'recovery_enabled' => env('STAFF_NOTIFICATIONS_RECOVERY_ENABLED', false),

    // Зарезервировано для N03/N04: не зарегистрировано для обработки в N01.
    'planned' => [
        'order.created' => [
            'title' => 'Поступил новый заказ',
            'description' => 'Служебное уведомление о новом заказе покупателя.',
            'category' => 'Заказы',
            'channels' => ['mail' => true],
            'recipients' => 'manager с доступом к админке и конкретному заказу',
            'payload' => ['order_id' => 'int'],
            'mail_event' => 'order.created.manager',
        ],
    ],
    'events' => [],
    'channels' => [],
];
