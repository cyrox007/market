<?php

namespace App\Services\Catalog\Transfer;

use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use Illuminate\Support\Facades\DB;

final class OzonSelectedReviewModeration
{
    public function __construct(private OzonTransfer $catalog) {}

    /** A shared rights basis is permitted only for an explicitly selected, revalidated batch. */
    public function approve(array $ids, string $reference): int
    {
        $reference = trim($reference);
        $ids = array_unique($ids);
        if (! $ids || $reference === '' || mb_strlen($reference) > 2000) {
            throw new \DomainException('Выберите записи и укажите основание права публикации.');
        }

        return DB::transaction(function () use ($ids, $reference): int {
            $records = OzonSelectedReview::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            if ($records->count() !== count($ids)) {
                throw new \DomainException('Выбранные записи изменились, обновите список.');
            }
            foreach ($records as $record) {
                try {
                    $product = $this->catalog->match($record->article, lock: true);
                } catch (\DomainException) {
                    $product = null;
                }
                if ($record->approved_at !== null || $record->rights_reference !== null || $record->rating !== 5
                    || ! $product || (int) $product->id !== (int) $record->product_id
                    || ! OzonSelectedReviewImport::matchesExactly($product, $record->article)
                    || ! Product::catalogItems()->soldSeparately()->whereKey($product->id)->exists()) {
                    throw new \DomainException('Запись №'.$record->id.' уже одобрена или точное действующее соответствие товару не подтверждено. Ничего не опубликовано.');
                }
            }
            foreach ($records as $record) {
                $record->forceFill(['approved_at' => now(), 'rights_reference' => $reference])->save();
            }

            return $records->count();
        }, 3);
    }

    public function withdraw(int $id): void
    {
        DB::transaction(function () use ($id): void {
            OzonSelectedReview::lockForUpdate()->findOrFail($id)
                ->forceFill(['approved_at' => null, 'rights_reference' => null])->save();
        }, 3);
    }
}
