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

    /** @return iterable<string, EventType> */
    public function events(): iterable
    {
        foreach (array_keys($this->events ?? config('staff_notifications.events', [])) as $code) {
            yield $code => $this->event($code);
        }
    }

    /** Staff Push is only opt-in for existing types that already provide a trusted resource target. */
    public function deliveryChannels(EventType $event): array
    {
        $defaults = $event->definition()['channels'];
        if ($event instanceof LinksStaffNotificationTarget && $event instanceof ConfiguresStaffNotificationPreferences
            && WebPush\StaffPushActivation::current() !== null && $this->channel('web_push') instanceof DeviceDeliveryChannel) {
            $defaults['web_push'] = false;
        }
        return $defaults;
    }

    /** @return array<string, array{label:string,default:bool,system_available:bool}> */
    public function preferenceChannels(EventType $event): array
    {
        $definition = $event->definition();
        $channels = [
            StaffNotificationSubscriptions::INBOX => [
                'label' => 'Центр уведомлений',
                'default' => $definition['inbox'] ?? true,
                'system_available' => true,
            ],
        ];

        foreach ($this->deliveryChannels($event) as $name => $default) {
            $channel = $this->channel($name);
            if (! $channel || $name === StaffNotificationSubscriptions::INBOX || $name === StaffNotificationSubscriptions::ALL_CHANNELS) {
                continue;
            }

            $channels[$name] = [
                'label' => $channel instanceof DescribesStaffNotificationChannel ? $channel->preferenceLabel() : $channel->name(),
                'default' => $default,
                'system_available' => $channel instanceof DescribesStaffNotificationChannel ? $channel->systemAvailable() : true,
            ];
        }

        return $channels;
    }

    public function channel(string $name): ?DeliveryChannel
    {
        $channels = $this->channels ?? config('staff_notifications.channels', []);

        return isset($channels[$name]) ? app($channels[$name]) : null;
    }
}
