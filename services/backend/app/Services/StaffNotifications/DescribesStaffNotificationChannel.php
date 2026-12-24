<?php

namespace App\Services\StaffNotifications;

/** Метаданные зарегистрированного внешнего канала для настроек. */
interface DescribesStaffNotificationChannel extends DeliveryChannel
{
    public function preferenceLabel(): string;

    public function systemAvailable(): bool;
}
