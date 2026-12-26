<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;

/** Optional external channel with independent, durable delivery per consent generation. */
interface DeviceDeliveryChannel extends DeliveryChannel
{
    /** @return list<string> Under the existing recipient preference guard. */
    public function recipientKeys(StaffNotificationEvent $event, User $recipient, EventType $type): array;
    public function acceptsDevice(StaffNotificationEvent $event, User $recipient, EventType $type, string $key): bool;
    public function prepareDevice(StaffNotificationEvent $event, User $recipient, EventType $type, string $key, string $notificationId): ?array;
}
