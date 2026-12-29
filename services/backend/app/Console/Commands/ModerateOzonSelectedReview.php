<?php

namespace App\Console\Commands;

use App\Models\Product\OzonSelectedReview;
use App\Services\Catalog\Transfer\OzonSelectedReviewModeration;
use Illuminate\Console\Command;

final class ModerateOzonSelectedReview extends Command
{
    protected $signature = 'catalog:moderate-ozon-selected-review {id? : Exact review ID} {--approve= : Documented permission and public-review evidence reference} {--withdraw : Remove from public selection}';

    protected $description = 'Inspect pending reviews privately; publish only individual reviewed and rights-cleared records';

    public function handle(OzonSelectedReviewModeration $moderation): int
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

        try {
            if ($withdraw) {
                $moderation->withdraw((int) $id);
            } elseif ($reference !== '') {
                $moderation->approve([(int) $id], $reference);
            } else {
                $record = OzonSelectedReview::findOrFail($id);
                $this->line(json_encode($record->only(['id', 'article', 'ozon_sku', 'source_published_at', 'rating', 'comment', 'approved_at']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }

            return self::SUCCESS;
        } catch (\DomainException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
