<?php

namespace App\Models\Inventory;

use App\Models\Product\Product;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductWarehouseStock extends Model
{
    use HasFactory;

    protected array $cacheInvalidationOriginal = [];

    public function rememberCacheInvalidationOriginal(): void
    {
        $this->cacheInvalidationOriginal = [
            'product_id' => (int) $this->product_id,
            'warehouse_id' => (int) $this->warehouse_id,
        ];
    }

    /** @return array{product_id?:int,warehouse_id?:int} */
    public function cacheInvalidationOriginal(): array
    {
        return $this->cacheInvalidationOriginal;
    }

    protected $fillable = [
        'product_id',
        'warehouse_id',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'float',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
