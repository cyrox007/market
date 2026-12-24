<?php

namespace App\Actions\Product;

use App\Models\Product\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Vanilo\Product\Models\ProductState;

/**
 * Отвязывает торговое предложение от общей карточки: товар снова становится самостоятельным.
 */
class DetachVariantFromParentAction
{
    /**
     * Причина, по которой отвязка недоступна, или null.
     */
    public static function blockReason(Product $variant): ?string
    {
        if (! $variant->isVariant()) {
            return 'Товар не является торговым предложением.';
        }

        $parentExternalId = trim((string) ($variant->parentProduct?->external_id ?? ''));
        if ($parentExternalId !== '') {
            return 'Группа загружена из 1С (у общей карточки есть ID 1С): при следующей синхронизации отвязанный товар будет создан заново.';
        }

        return null;
    }

    public function execute(Product $variant): Product
    {
        $parent = DB::transaction(function () use ($variant): Product {
            $parentId = $variant->parent_product_id;
            if (! $parentId) {
                throw new InvalidArgumentException('Товар не является торговым предложением.');
            }
            $parent = Product::query()->lockForUpdate()->find($parentId);
            $fresh = Product::query()->lockForUpdate()->find($variant->id);
            if (! $parent || ! $fresh || (int) $fresh->parent_product_id !== (int) $parentId) {
                throw new InvalidArgumentException('Торговое предложение уже отвязано или изменено.');
            }
            $variant->setRawAttributes($fresh->getRawOriginal(), true)->setRelations(['parentProduct' => $parent]);
            $reason = self::blockReason($variant);
            if ($reason !== null) {
                throw new InvalidArgumentException($reason);
            }
            // Materialize inherited shared attributes before removing the parent link.
            $ownIds = $variant->attributes()->lockForUpdate()->pluck('product_attributes.id')->all();
            foreach ($parent->attributes()->whereNotIn('product_attributes.id', $ownIds)
                ->where('is_use_in_variations', false)->lockForUpdate()->get() as $attribute) {
                $variant->attributes()->attach($attribute->id, [
                    'attribute_value_id' => $attribute->pivot->attribute_value_id,
                    'custom_value' => $attribute->pivot->custom_value,
                ]);
            }
            if ($variant->taxons()->doesntExist()) {
                $variant->taxons()->sync($parent->taxons()->pluck('taxons.id')->all());
            }
            $variant->description = $variant->getEffectiveDescription();
            foreach (['length', 'width', 'height', 'weight'] as $field) {
                if ($variant->{$field} === null) {
                    $variant->{$field} = $parent->{$field};
                }
            }

            $variant->updateQuietly([
                'parent_product_id' => null,
                'is_variable' => false,
            ]);

            // Пустая карточка остаётся вариативной для повторной привязки и скрывается с витрины
            if (! $parent->variants()->exists()) {
                $parent->updateQuietly(['state' => ProductState::INACTIVE]);
            } else {
                Product::syncParentPriceFromVariants($parent);
            }
            return $parent;
        });

        $parent->fresh()->flushCache();
        $variant->fresh()->flushCache();
        Product::flushAllProductCaches();

        Log::info('[DetachVariantFromParent] detached', [
            'variant_id' => $variant->id,
            'parent_id' => $parent->id,
            'parent_emptied' => ! $parent->variants()->exists(),
        ]);

        return $variant->fresh();
    }
}
