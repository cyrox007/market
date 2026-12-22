<?php

namespace App\Services\StaffNotifications;

/** Явная схема письма для типа события; без клиентской персональной информации. */
interface MailStaffNotificationEvent extends EventType
{
    /** @return array{template: string, variables: array<string, string>}|null */
    public function mailMessage(array $payload): ?array;
}
