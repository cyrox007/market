<?php

namespace App\Services\StaffNotifications;

use App\Models\User;

/** Тип события, который явно определяет допуск к персональным настройкам. */
interface ConfiguresStaffNotificationPreferences extends EventType
{
    public function allowsPreferences(User $user): bool;
}
