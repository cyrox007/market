<?php

namespace App\Models\Shipping;

use Illuminate\Database\Eloquent\Model;

/** Геометрия только для карты; не является источником адресной принадлежности заказа. */
class DeliveryTerritoryBoundary extends Model
{
    protected $fillable = [
        'external_id', 'region_external_id', 'label', 'kind', 'hierarchy',
        'geometry', 'source', 'source_date',
    ];

    protected $casts = ['hierarchy' => 'array', 'geometry' => 'array', 'source_date' => 'date:Y-m-d'];
}
