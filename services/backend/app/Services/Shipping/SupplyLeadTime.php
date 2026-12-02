<?php

namespace App\Services\Shipping;

use App\Models\Inventory\SourceProductAvailability;
use App\Models\Inventory\Warehouse;

/** Срок поставки: у физических остатков нет фабричного этапа. */
class SupplyLeadTime
{
    /** @return array{0:int,1:int} */
    public function days(Warehouse $warehouse, ?SourceProductAvailability $availability = null, bool $regional = false): array
    {
        if ($regional && $warehouse->stock_mode === 'quantity') {
            return [0, 0];
        }

        $min = max(0, (int) $warehouse->processing_days_min);
        $max = max($min, (int) $warehouse->processing_days_max);
        if ($warehouse->stock_mode === 'availability' && $availability !== null) {
            $min = max($min, (int) $availability->processing_days_min);
            $max = max($max, $min, (int) $availability->processing_days_max);
        }

        return [$min, $max];
    }
}
