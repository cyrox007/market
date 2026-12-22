<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use Illuminate\Support\Str;

/** Единственный системный допуск; UUID разделяет периоды включения канала. */
final class StaffMailActivation
{
    public static function current(): ?string
    {
        $id = config('staff_notifications.mail_activation_id');
        if (config('staff_notifications.mail_enabled') !== true || ! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        return strtolower($id);
    }

    public static function allowsId(?string $activationId): bool
    {
        $current = self::current();

        return $current !== null && $activationId !== null && hash_equals($current, $activationId);
    }

    public static function allows(StaffNotificationEvent $event): bool
    {
        return self::allowsId($event->mail_activation_id);
    }
}
