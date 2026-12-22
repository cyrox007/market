<?php

namespace App\Services\StaffNotifications;

interface LinksStaffNotificationTarget extends EventType
{
    /**
     * Только доверенный ресурс и ключ объекта, не URL из полезной нагрузки.
     * allows() и пакетная проверка должны соблюдать тот же отбор строк ресурса и
     * правила доступа конкретного получателя, что и recipientQuery цели.
     * Для фонового URL recipientQuery обязателен и не должен читать текущую сессию.
     */
    public function target(array $payload): ?StaffNotificationTarget;
}
