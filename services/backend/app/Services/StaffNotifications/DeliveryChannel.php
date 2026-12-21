<?php

namespace App\Services\StaffNotifications;

use App\Models\User;

interface DeliveryChannel
{
    public function name(): string;

    /** Адаптер должен переиспользовать ключ при повторе той же доставки. */
    public function send(User $recipient, array $message, string $deliveryKey): void;
}
