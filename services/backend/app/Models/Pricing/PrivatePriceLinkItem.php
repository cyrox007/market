<?php

namespace App\Models\Pricing;

use App\Models\Product\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrivatePriceLinkItem extends Model
{
    public $timestamps = false;
    protected $fillable = ['product_id', 'price', 'quantity', 'position'];
    protected $casts = ['price' => 'decimal:2', 'quantity' => 'integer', 'position' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
