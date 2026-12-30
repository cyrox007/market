<?php

namespace App\Services\Product;

use App\Models\Product\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Server-owned optimistic price snapshot; no new persisted price mode. */
final class ManualBasePrice
{
    public static function linked(Product $product, array $data = [], ?Product $parent = null): bool
    {
        $code = (string) ($data['external_id'] ?? $product->external_id);
        $parentId = $data['parent_product_id'] ?? $product->parent_product_id;
        $variable = (bool) ($data['is_variable'] ?? $product->is_variable);
        $bundle = (bool) ($data['is_sellable_bundle'] ?? $product->is_sellable_bundle);
        return $code !== '' && trim($code) === $code && mb_strlen($code) <= 36
            && !$bundle && (!$variable || $parentId !== null) && !($parent ?? $product->parentProduct)?->is_sellable_bundle;
    }

    private static function amount(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : number_format((float) str_replace(',', '.', (string) $value), 2, '.', '');
    }

    public static function snapshot(Product $product): array
    {
        return ['id'=>(int)$product->id, 'price'=>self::amount($product->getRawOriginal('price')), 'locked'=>(bool)$product->onec_price_locked];
    }

    /** The caller already holds the current product row lock. */
    public static function updateData(Product $current, array $data, array $opened, string $field): array
    {
        unset($data['onec_price_locked']); // Never trust a client-supplied mode.
        if (!array_key_exists('price', $data)) { return $data; }
        if (($opened['id'] ?? null) !== (int)$current->id) {
            throw ValidationException::withMessages([$field=>'Обновите форму перед изменением цены.']);
        }
        if (self::amount($data['price']) === $opened['price']) {
            unset($data['price']); // An untouched stale field is not an edit.
            return $data;
        }
        if (self::snapshot($current) !== $opened) {
            throw ValidationException::withMessages([$field=>'Цена изменилась после открытия формы. Сравните актуальную цену и повторите изменение.']);
        }
        if (self::linked($current, $data)) {
            $data['onec_price_locked'] = true;
        }
        return $data;
    }

    public static function createData(array $data, ?Product $parent = null, ?array $default = null): array
    {
        unset($data['onec_price_locked']);
        $candidate = new Product;
        if (array_key_exists('price',$data) && self::amount($data['price']) !== null && self::linked($candidate,$data,$parent)
            && ($default === null || self::amount($data['price']) !== $default['price'] || ($default['preserve_lock'] ?? false))) {
            $data['onec_price_locked'] = true;
        }
        return $data;
    }

    /** Re-enable the existing 1C authority without changing price or fetching stock. */
    public static function release(Product $product, array $opened): Product
    {
        return DB::transaction(function () use ($product,$opened): Product {
            if ($product->parent_product_id) {
                Product::lockForUpdate()->findOrFail($product->parent_product_id);
            }
            $fresh = Product::lockForUpdate()->findOrFail($product->id);
            if (!self::linked($fresh) || !$fresh->onec_price_locked || self::snapshot($fresh) !== $opened) {
                throw ValidationException::withMessages(['price'=>'Цена или привязка товара изменилась. Обновите карточку.']);
            }
            $fresh->update(['onec_price_locked'=>false]);
            return $fresh;
        });
    }
}
