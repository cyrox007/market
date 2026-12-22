<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;

/** Дополнительный контракт канала, требующего пригодного получателя и контекст события. */
interface ContextualDeliveryChannel extends DeliveryChannel
{
    /** Проверка без внешних операций. */
    public function accepts(User $recipient): bool;

    /** Данные для конкретной доставки, либо null при отсутствии безопасной цели. */
    public function prepare(StaffNotificationEvent $event, User $recipient, EventType $type): ?array;
}
