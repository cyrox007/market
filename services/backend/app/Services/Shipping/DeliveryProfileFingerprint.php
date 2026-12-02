<?php

namespace App\Services\Shipping;

use App\Models\Shipping\WarehouseDeliveryProfile;

/** Снимок условий: изменение общей зоны также требует нового расчёта. */
class DeliveryProfileFingerprint
{
    public function make(WarehouseDeliveryProfile $profile, bool $lock = false): string
    {
        $attributes = $profile->getAttributes();
        if ($profile->delivery_zone_id === null) {
            return hash('sha256', json_encode($attributes));
        }

        $query = $profile->deliveryZone();
        $zone = $lock ? $query->lockForUpdate()->first() : $query->first();

        return hash('sha256', json_encode([$attributes, $zone?->getAttributes()]));
    }
}
