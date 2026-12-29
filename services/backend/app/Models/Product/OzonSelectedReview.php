<?php

namespace App\Models\Product;

use Illuminate\Database\Eloquent\Model;

/** Explicitly selected, external reviews. Never join these to native rating aggregates. */
final class OzonSelectedReview extends Model
{
    protected $fillable = [
        'product_id', 'article', 'article_key', 'ozon_sku', 'source_published_at',
        'rating', 'comment', 'has_text', 'fingerprint',
    ];

    public function product(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    protected $casts = ['rating' => 'integer', 'has_text' => 'boolean', 'approved_at' => 'datetime'];
}
