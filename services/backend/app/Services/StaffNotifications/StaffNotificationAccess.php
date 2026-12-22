<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final class StaffNotificationAccess
{
    public function __construct(private Registry $registry) {}

    public function freshRecipient(User $user): ?User
    {
        $fresh = $user->fresh();

        return $fresh && $this->canAccessPanel($fresh) ? $fresh : null;
    }

    public function allows(EventType $type, User $user, array $payload): bool
    {
        return $this->canAccessPanel($user) && $type->allows($user, $payload);
    }

    /** Тип доступен в настройках только при явно определённой проверке
     * на уровне типа; сообщения и права на конкретные записи остаются отдельными.
     */
    public function allowsPreferences(EventType $event, User $user): bool
    {
        return $this->canAccessPanel($user)
            && $event instanceof ConfiguresStaffNotificationPreferences
            && $event->allowsPreferences($user);
    }

    public function allowsEvent(StaffNotificationEvent $event, User $user): bool
    {
        $type = $this->registeredType($event->type);

        return $type !== null && $this->allows($type, $user, $event->payload);
    }

    /**
     * @param  Collection<int, StaffNotificationEvent>  $events
     * @return array<int, true>
     */
    public function allowedEventIdSet(Collection $events, User $user): array
    {
        if (! $this->canAccessPanel($user)) {
            return [];
        }

        $allowed = [];
        foreach ($events->groupBy('type') as $code => $group) {
            $type = $this->registeredType((string) $code);
            if (! $type) {
                continue;
            }

            if ($type instanceof BatchAuthorizesStaffNotifications) {
                $requested = $group->keyBy('id');
                foreach ($type->allowedEventIds($user, $requested) as $id) {
                    if ($requested->has($id)) {
                        $allowed[$id] = true;
                    }
                }

                continue;
            }

            foreach ($group as $event) {
                if ($type->allows($user, $event->payload)) {
                    $allowed[$event->id] = true;
                }
            }
        }

        return $allowed;
    }

    public function hasTarget(string $type): bool
    {
        return $this->registeredType($type) instanceof LinksStaffNotificationTarget;
    }

    public function targetLabel(string $code): ?string
    {
        $type = $this->registeredType($code);

        return $type instanceof LinksStaffNotificationTarget
            ? ($type->definition()['action'] ?? 'Открыть объект')
            : null;
    }

    /** Проверяет тот же доступ к объекту до формирования доверенной цели. */
    public function linkedTarget(StaffNotificationEvent $event, User $user): ?StaffNotificationTarget
    {
        $type = $this->registeredType($event->type);
        if (! $type instanceof LinksStaffNotificationTarget || ! $this->allows($type, $user, $event->payload)) {
            return null;
        }

        return $type->target($event->payload);
    }

    private function registeredType(string $code): ?EventType
    {
        try {
            return $this->registry->event($code);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function canAccessPanel(User $user): bool
    {
        $panel = Filament::getPanel('admin_sv', true);

        return $panel && $user->canAccessPanel($panel);
    }
}
