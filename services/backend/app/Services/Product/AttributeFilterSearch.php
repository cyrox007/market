<?php

namespace App\Services\Product;

use App\Models\Product\Attribute;
use App\Models\Product\Product;
use Illuminate\Support\Facades\DB;

/** Строка поиска в фильтре у характеристик со слишком большим числом значений. */
class AttributeFilterSearch
{
    public const THRESHOLD = 150;

    /** Приводит галочку в соответствие с порогом; возвращает число изменённых характеристик. */
    public function sync(): int
    {
        $crowded = DB::table('product_product_attributes as pivot')
            ->leftJoin('product_attribute_values as value', 'value.id', '=', 'pivot.attribute_value_id')
            ->groupBy('pivot.attribute_id')
            ->havingRaw('COUNT(DISTINCT COALESCE(value.value, pivot.custom_value)) > ?', [self::THRESHOLD])
            ->pluck('pivot.attribute_id');
        // Производитель и размер выводятся отдельными разделами по списку значений.
        $listOnly = Attribute::whereIn('slug', [Attribute::SLUG_MANUFACTURER, Attribute::SLUG_SIZE])->pluck('id');
        $crowded = $crowded->diff($listOnly);

        $changed = Attribute::whereIn('id', $crowded)->where('filter_by_search', false)->update(['filter_by_search' => true])
            + Attribute::whereNotIn('id', $crowded)->where('filter_by_search', true)->update(['filter_by_search' => false]);
        if ($changed > 0) {
            Product::flushAllProductCaches();
        }

        return $changed;
    }
}
