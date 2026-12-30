<?php

namespace App\Filament\Resources\Reviews\Tables;

use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use App\Models\Product\Review;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Read-only, admin-only list rows. All mutations resolve the original record. */
final class ReviewListEntry extends Model
{
    protected $table = 'admin_review_rows';
    public $timestamps = false;

    protected $casts = ['is_approved' => 'boolean', 'rating' => 'integer', 'review_date' => 'datetime'];

    public static function listing(?Product $product = null): Builder
    {
        // A legacy reviews table may have a different collation from the new
        // import table. Normalize the UNION text on MySQL/MariaDB, not storage.
        $comment = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? 'CONVERT(comment USING utf8mb4) COLLATE utf8mb4_unicode_ci AS comment'
            : 'comment';
        // Filament sends row keys and filter values as strings. Give both UNION
        // arms numeric affinity explicitly (SQLite otherwise compares an
        // untyped computed integer ID with a bound string without coercion).
        $native = DB::table('reviews')->selectRaw(
            "CAST(id * 2 AS DECIMAL(20, 0)) as id, id as original_id, 'site' as source, product_id, name, email, rating, {$comment}, created_at as review_date, CAST(is_approved AS DECIMAL(1, 0)) as is_approved, NULL as article, NULL as ozon_sku, NULL as rights_reference, CAST(CASE WHEN TRIM(comment) = '' THEN 0 ELSE 1 END AS DECIMAL(1, 0)) as has_text"
        );
        // Site reviews retain the existing parent-wide contract for offers.
        // Imported ratings are never inherited from the parent or siblings.
        if ($product !== null) {
            $native->where('product_id', $product->isVariant() ? $product->parent_product_id : $product->id);
        }
        if (Gate::allows('viewAny', OzonSelectedReview::class)) {
            $imported = DB::table('ozon_selected_reviews')->selectRaw(
                "CAST(id * 2 + 1 AS DECIMAL(20, 0)) as id, id as original_id, 'ozon' as source, product_id, NULL as name, NULL as email, rating, {$comment}, REPLACE(REPLACE(source_published_at, 'T', ' '), 'Z', '') as review_date, CAST(CASE WHEN approved_at IS NULL THEN 0 ELSE 1 END AS DECIMAL(1, 0)) as is_approved, article, ozon_sku, rights_reference, CAST(has_text AS DECIMAL(1, 0)) as has_text"
            );
            if ($product !== null) {
                $imported->where('product_id', $product->id);
            }
            $native->unionAll($imported);
        }

        return static::query()->fromSub($native, (new static)->getTable())->with('product');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function native(): Review
    {
        abort_unless($this->source === 'site', 403);

        return Review::whereKey($this->original_id)->where('product_id', $this->product_id)->firstOrFail();
    }

    public function imported(): OzonSelectedReview
    {
        abort_unless($this->source === 'ozon', 403);

        return OzonSelectedReview::whereKey($this->original_id)->where('product_id', $this->product_id)->firstOrFail();
    }

    public function save(array $options = [])
    {
        throw new \LogicException('Read-only review listing.');
    }

    public function delete()
    {
        throw new \LogicException('Read-only review listing.');
    }
}
