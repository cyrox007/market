<?php

namespace App\Services\StaffNotifications;

interface LinksStaffNotificationTarget extends EventType
{
    /** Только доверенный ресурс и ключ объекта, не URL из полезной нагрузки. */
    public function target(array $payload): ?StaffNotificationTarget;
}
