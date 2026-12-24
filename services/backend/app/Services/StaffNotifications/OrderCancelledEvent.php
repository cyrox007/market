<?php

namespace App\Services\StaffNotifications;

final class OrderCancelledEvent extends OrderLifecycleNotification
{
    public const CODE = 'order.cancelled';

    public function code(): string
    {
        return self::CODE;
    }

    public function definition(): array
    {
        return [
            'title' => 'Заказ отменён',
            'description' => 'Служебное уведомление после отмены заказа.',
            'category' => 'Заказы',
            'channels' => ['mail' => true],
            'inbox' => true,
            'subscribed' => true,
            'action' => 'Открыть заказ',
        ];
    }

    public function message(array $payload): array
    {
        $number = $this->orderAccess->orderNumber($payload);

        return [
            'title' => $number !== null ? 'Заказ №'.$number.' отменён' : 'Заказ отменён',
            'body' => 'Заказ переведён в статус «Отменён».',
        ];
    }

    public function mailMessage(array $payload): ?array
    {
        $number = $this->orderAccess->orderNumber($payload);

        return $number === null ? null : [
            'template' => 'order.cancelled.manager',
            'variables' => ['order_number' => $number],
        ];
    }
}
