<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product\Product;
use App\Services\Integration\OneCProductExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OneCProductsReadController extends Controller
{
    public function index(Request $request, OneCProductExport $export): JsonResponse
    {
        $filters = $request->validate([
            'product_id' => 'sometimes|integer|min:1',
            'external_id' => 'sometimes|string|max:255',
            'sku' => 'sometimes|string|max:255',
            'after_id' => 'sometimes|integer|min:0',
            'snapshot_max_id' => 'sometimes|integer|min:0',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);

        // Use the same individual-position scope as the catalog: never count
        // a variant parent as a separate SKU or borrow a sibling's identifiers.
        $query = Product::query()->catalogItems();
        if (isset($filters['product_id'])) {
            $query->whereKey((int) $filters['product_id']);
        }
        foreach (['external_id', 'sku'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        $maxId = (int) ($filters['snapshot_max_id'] ?? ((clone $query)->max('id') ?? 0));
        $afterId = (int) ($filters['after_id'] ?? 0);
        if (isset($filters['snapshot_max_id']) && $afterId > $maxId) {
            throw ValidationException::withMessages([
                'after_id' => 'after_id не может превышать snapshot_max_id.',
            ]);
        }

        $limit = (int) ($filters['limit'] ?? 50);
        $products = $query->where('id', '>', $afterId)->where('id', '<=', $maxId)
            ->with(['parentProduct:id,is_sellable_bundle,sold_only_in_bundle',
                'warehouseStocks' => fn ($stocks) => $stocks
                    ->whereHas('warehouse', fn ($warehouse) => $warehouse
                        ->where('is_active', true)->where('stock_mode', 'quantity'))
                    ->with('warehouse:id,external_id,name')
                    ->orderBy('warehouse_id')])
            ->orderBy('id')->limit($limit + 1)->get();

        $hasMore = $products->count() > $limit;
        $page = $products->take($limit)->values();

        return response()->json([
            'data' => $export->rows($page),
            'meta' => [
                'limit' => $limit,
                'snapshot_max_id' => $maxId,
                'next_after_id' => $hasMore ? (int) $page->last()->id : null,
                'has_more' => $hasMore,
                'as_of' => now()->toISOString(),
                'mode' => 'list',
                'currency' => 'RUB',
                'price_scope' => 'catalog_base',
                'stock_scope' => 'global',
            ],
        ]);
    }
}
