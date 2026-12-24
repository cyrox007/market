<?php

namespace App\Services\Catalog\Transfer;

use App\Models\Product\Category;
use App\Models\Product\Product;
use Illuminate\Support\Facades\DB;

final class OzonCategoryMapping
{
    private const PREFIX = 'ozon_category:';

    public function categoryId(string $source): ?int
    {
        $id = (int) (DB::table('catalog_transfer_settings')->where('key', self::PREFIX.$source)->value('value')
            ?? config('catalog_transfer.ozon_categories', [])[$source] ?? 0);

        return $id > 0 && Category::whereKey($id)->exists() ? $id : null;
    }

    public function saveAndApply(string $source, Category $category): int
    {
        DB::table('catalog_transfer_settings')->upsert([
            ['key' => self::PREFIX.$source, 'value' => (string) $category->id, 'created_at' => now(), 'updated_at' => now()],
        ], ['key'], ['value', 'updated_at']);

        $changed = 0;
        $rows = DB::table('catalog_transfer_rows')->where('status', 'applied')
            ->where('result->ozon_category', $source)->whereNotNull('applied_product_id');
        $rows->select('id', 'applied_product_id')->chunkById(100, function ($batch) use ($category, &$changed): void {
            $products = Product::whereKey($batch->pluck('applied_product_id')->all())->get(['id', 'parent_product_id']);
            foreach ($products->map(fn (Product $product) => $product->parent_product_id ?: $product->id)->unique() as $id) {
                $changed += (int) DB::transaction(function () use ($id, $category): bool {
                    $product = Product::whereKey($id)->lockForUpdate()->first();
                    if ($product === null || $product->taxons()->where('taxons.taxonomy_id', $category->taxonomy_id)->exists()) {
                        return false;
                    }
                    $product->taxons()->syncWithoutDetaching([$category->id]);
                    $product->flushCache();

                    return true;
                });
            }
        });

        if ($changed > 0) {
            Product::flushAllProductCaches();
        }

        return $changed;
    }
}
