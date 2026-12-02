<?php

namespace App\Services\Shipping;

use App\Models\Shipping\WarehouseDeliveryProfile;

/** Снимок условий: изменение общей зоны также требует нового расчёта. */
class DeliveryProfileFingerprint
{
    public function make(WarehouseDeliveryProfile $profile, bool $lock = false): string
    {
        // Расчёт может использовать клон с индивидуальными условиями. Хешируем сохранённое правило.
        $attributes = $profile->getRawOriginal();
        if ($profile->delivery_zone_id === null && $profile->delivery_service_profile_id === null) {
            return hash('sha256', json_encode($attributes));
        }

        $related = [];
        foreach (['deliveryZone' => 'delivery_zone_id', 'serviceProfile' => 'delivery_service_profile_id'] as $relation => $key) {
            if ($profile->{$key} === null) {
                continue;
            }
            $query = $profile->{$relation}();
            $record = $lock ? $query->lockForUpdate()->first() : $profile->{$relation};
            $related[$relation] = $record?->getAttributes();
        }

        return hash('sha256', json_encode([$attributes, $related]));
    }
}
