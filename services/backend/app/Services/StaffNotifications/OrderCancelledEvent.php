<?php

namespace App\Services\StaffNotifications;

use App\Models\User;
use Illuminate\Support\Collection;

final class OrderCancelledEvent implements BatchAuthorizesStaffNotifications, LinksStaffNotificationTarget, ConfiguresStaffNotificationPreferences, MailStaffNotificationEvent
{
    public const CODE = 'order.cancelled';

    public function __construct(private NewOrderEvent $orderAccess) {}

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

    public function payload(array $input): array
    {
        return $this->orderAccess->payload($input);
    }

    public function allowsPreferences(User $user): bool
    {
        return $this->orderAccess->allowsPreferences($user);
    }

    public function recipients(array $payload): iterable
    {
        return $this->orderAccess->recipients($payload);
    }

    public function allows(User $user, array $payload): bool
    {
        return $this->orderAccess->allows($user, $payload);
    }

    public function allowedEventIds(User $user, Collection $events): array
    {
        return $this->orderAccess->allowedEventIds($user, $events);
    }

    public function target(array $payload): ?StaffNotificationTarget
    {
        return $this->orderAccess->target($payload);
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
