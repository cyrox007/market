<?php

namespace App\Services\StaffNotifications;

use App\Models\User;
use Illuminate\Support\Collection;

abstract class OrderLifecycleNotification implements BatchAuthorizesStaffNotifications, LinksStaffNotificationTarget, ConfiguresStaffNotificationPreferences, MailStaffNotificationEvent
{
    public function __construct(protected NewOrderEvent $orderAccess) {}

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
}
