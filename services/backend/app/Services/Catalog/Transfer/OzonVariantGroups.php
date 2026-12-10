<?php

namespace App\Services\Catalog\Transfer;

use App\Actions\Product\Data\MergeProductsIntoVariableProductData;
use App\Actions\Product\MergeProductsIntoVariableProductAction;
use App\Models\Product\Product;
use Illuminate\Support\Facades\DB;

final class OzonVariantGroups
{
    public function step(int $runId): bool
    {
        $pending = DB::table('catalog_transfer_rows')->where('run_id', $runId)
            ->where('status', 'applied')->whereNotNull('source->ozon_model_id')
            ->whereNull('result->ozon_group_status');
        $first = (clone $pending)->orderBy('id')->first();
        if ($first === null) {
            return false;
        }
        $model = json_decode($first->source, true)['ozon_model_id'];
        $rows = $pending->where('source->ozon_model_id', $model)->orderBy('id')->get();

        try {
            $parent = DB::transaction(function () use ($rows): Product {
                $expected = $rows->map(fn ($row) => json_decode($row->source, true)['ozon_model_count'])->unique();
                $categories = $rows->map(fn ($row) => json_decode($row->result, true)['ozon_category'] ?? '')->unique();
                $ids = $rows->pluck('applied_product_id')->unique()->values();
                $products = Product::whereKey($ids->all())->orderBy('id')->lockForUpdate()->get();
                if ($expected->count() !== 1 || $rows->count() !== (int) $expected->first()
                    || $products->count() !== $rows->count() || $rows->count() < 2
                    || $rows->count() > MergeProductsIntoVariableProductAction::MAX_PRODUCTS
                    || $categories->count() !== 1 || $categories->first() === ''
                    || $products->contains(fn (Product $product) => $product->isVariant() || $product->isVariable()
                        || $product->is_sellable_bundle || (string) $product->state === Product::ACTIVE)) {
                    throw new \DomainException('Группа неполная или пересекается с существующей структурой каталога.');
                }

                $labels = $products->mapWithKeys(fn (Product $product) => [
                    $product->id => mb_substr($product->name, 0, max(0, 250 - mb_strlen((string) $product->external_id)))
                        .' — '.$product->external_id,
                ])->all();
                $parent = app(MergeProductsIntoVariableProductAction::class)->execute(
                    new MergeProductsIntoVariableProductData($ids->map(fn ($id) => (int) $id)->all(), $labels),
                    copyMainImage: false,
                );
                foreach ($parent->variants as $variant) {
                    $variant->state = Product::ACTIVE;
                    $variant->save();
                }
                Product::syncParentPriceFromVariants($parent->fresh());
                $parent->flushCache();
                foreach ($rows as $row) {
                    $this->record($row, 'grouped', (int) $parent->id);
                }

                return $parent;
            }, 3);
        } catch (\DomainException|\InvalidArgumentException $exception) {
            DB::transaction(function () use ($rows): void {
                foreach ($rows as $row) {
                    $product = Product::whereKey($row->applied_product_id)->lockForUpdate()->first();
                    if ($product && ! app(OzonTransfer::class)->protected($product, lock: true)) {
                        $product->state = Product::ACTIVE;
                        $product->save();
                        $product->flushCache();
                    }
                    $this->record($row, 'manual_review');
                }
            }, 3);

            return true;
        }

        try {
            foreach ($parent->variants as $variant) {
                $image = $variant->getFirstMedia('images');
                if ($image !== null) {
                    $image->copy($parent, 'images');
                    $parent->flushCache();
                    break;
                }
            }
        } catch (\Exception $exception) {
            report($exception);
            app(CatalogTransfer::class)->log($runId, 'Модель Ozon '.$model.': не удалось скопировать главное фото общей карточки.', level: 'warning');
        }

        return true;
    }

    private function record(object $row, string $status, ?int $parentId = null): void
    {
        $result = json_decode($row->result, true);
        $result['ozon_group_status'] = $status;
        if ($parentId !== null) {
            $result['ozon_parent_id'] = $parentId;
        } else {
            $result['issues'][] = 'Группа вариантов Ozon неполная или пересекается с существующей структурой. Требуется проверка.';
        }
        DB::table('catalog_transfer_rows')->where('id', $row->id)->update([
            'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }
}
