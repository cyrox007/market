<?php

return [
    'recovery_enabled' => env('STAFF_NOTIFICATIONS_RECOVERY_ENABLED', false),

    // Email сотрудникам остаётся следующим этапом (N04).
    'planned' => [
        'order.created' => [
            'title' => 'Поступил новый заказ',
            'description' => 'Служебное уведомление о новом заказе покупателя.',
            'category' => 'Заказы',
            'channels' => ['mail' => true],
            'recipients' => 'Сотрудники с правом просмотра и редактирования заказа, подписанные на событие',
            'payload' => ['order_id' => 'int'],
            'mail_event' => 'order.created.manager',
        ],
    ],
    'events' => [
        \App\Services\StaffNotifications\NewOrderEvent::CODE => \App\Services\StaffNotifications\NewOrderEvent::class,
    ],
    'channels' => [],
];
