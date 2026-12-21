<?php

namespace App\Services\StaffNotifications;

use InvalidArgumentException;

final class Registry
{
    /** @param array<class-string<EventType>> $events @param array<class-string<DeliveryChannel>> $channels */
    public function __construct(private ?array $events = null, private ?array $channels = null) {}

    public function event(string $code): EventType
    {
        $events = $this->events ?? config('staff_notifications.events', []);
        if (! isset($events[$code])) {
            throw new InvalidArgumentException('Тип служебного события не зарегистрирован.');
        }

        return app($events[$code]);
    }

    public function channel(string $name): ?DeliveryChannel
    {
        $channels = $this->channels ?? config('staff_notifications.channels', []);

        return isset($channels[$name]) ? app($channels[$name]) : null;
    }
}
