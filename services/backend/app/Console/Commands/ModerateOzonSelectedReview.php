<?php

namespace App\Console\Commands;

use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use App\Services\Catalog\Transfer\OzonSelectedReviewImport;
use App\Services\Catalog\Transfer\OzonTransfer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ModerateOzonSelectedReview extends Command
{
    protected $signature = 'catalog:moderate-ozon-selected-review {id? : Exact review ID} {--approve= : Documented permission and public-review evidence reference} {--withdraw : Remove from public selection}';

    protected $description = 'Inspect pending reviews privately; publish only individual reviewed and rights-cleared records';

    public function handle(OzonTransfer $catalog): int
    {
        $id = $this->argument('id');
        $reference = trim((string) $this->option('approve'));
        $withdraw = (bool) $this->option('withdraw');
        if ($id === null && $reference === '' && ! $withdraw) {
            $this->table(['ID', 'Артикул', 'SKU Ozon', 'Дата'], OzonSelectedReview::whereNull('approved_at')->orderBy('id')->get(['id', 'article', 'ozon_sku', 'source_published_at'])->toArray());

            return self::SUCCESS;
        }
        if (! ctype_digit((string) $id) || ($withdraw && $reference !== '') || strlen($reference) > 2000) {
            return self::FAILURE;
        }

        return DB::transaction(function () use ($catalog, $id, $reference, $withdraw): int {
            $record = OzonSelectedReview::lockForUpdate()->findOrFail($id);
            if ($withdraw) {
                $record->forceFill(['approved_at' => null, 'rights_reference' => null])->save();

                return self::SUCCESS;
            }
            if ($reference === '') {
                $this->line(json_encode($record->only(['id', 'article', 'ozon_sku', 'source_published_at', 'rating', 'comment', 'approved_at']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            try {
                $product = $catalog->match($record->article, lock: true);
            } catch (\DomainException) {
                $product = null;
            }
            if (! $product || (int) $product->id !== (int) $record->product_id
                || ! OzonSelectedReviewImport::matchesExactly($product, $record->article)
                || ! Product::catalogItems()->soldSeparately()->whereKey($product->id)->exists()) {
                $this->error('Точное действующее соответствие товару не подтверждено.');

                return self::FAILURE;
            }
            $record->forceFill(['approved_at' => now(), 'rights_reference' => $reference])->save();

            return self::SUCCESS;
        }, 3);
    }
}
