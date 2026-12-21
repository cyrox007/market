<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use Filament\Facades\Filament;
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

    public function allowsEvent(StaffNotificationEvent $event, User $user): bool
    {
        try {
            $type = $this->registry->event($event->type);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $this->allows($type, $user, $event->payload);
    }

    private function canAccessPanel(User $user): bool
    {
        $panel = Filament::getPanel('admin_sv', true);

        return $panel && $user->canAccessPanel($panel);
    }
}
