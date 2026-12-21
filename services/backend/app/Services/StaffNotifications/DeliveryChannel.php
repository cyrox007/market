<?php

namespace App\Services\StaffNotifications;

use App\Models\User;

interface DeliveryChannel
{
    public function name(): string;

    /**
     * Ключ не меняется между попытками. Для достоверного непринятия транспортом
     * выбрасывать RetryableDeliveryFailure, прочие исключения означают неизвестный исход.
     */
    public function send(User $recipient, array $message, string $deliveryKey): void;
}
