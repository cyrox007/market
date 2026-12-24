<?php

namespace App\Services\StaffNotifications;

final class OrderCancellationRequestedEvent extends OrderLifecycleNotification
{
    public const CODE = 'order.cancellation_requested';

    public function code(): string
    {
        return self::CODE;
    }

    public function definition(): array
    {
        return [
            'title' => 'Новая заявка на отмену заказа',
            'description' => 'Покупатель отправил заявку на отмену. Заказ ожидает решения сотрудника.',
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
            'title' => $number !== null ? 'Заявка на отмену заказа №'.$number : 'Заявка на отмену заказа',
            'body' => 'Покупатель просит отменить заказ. Причина указана в карточке заказа.',
        ];
    }

    public function mailMessage(array $payload): ?array
    {
        $number = $this->orderAccess->orderNumber($payload);

        return $number === null ? null : [
            'template' => 'order.cancellation_requested.manager',
            'variables' => ['order_number' => $number],
        ];
    }
}
