<?php

namespace App\Filament\Resources\Products\Actions;

use App\Filament\Forms\BundlePriceField;
use App\Filament\Forms\DecimalProductInput;
use App\Models\Product\Product;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** Редактирование цен без доступа к содержимому карточки и составу товара. */
final class EditProductPricesAction
{
    public static function make(): Action
    {
        return Action::make('editCommercialPrices')
            ->label('Цены и скидки')
            ->icon('heroicon-o-currency-ruble')
            ->authorize(fn (Product $record): bool => Gate::allows('updateCommercial', $record))
            ->fillForm(function (Product $record): array {
                $target = $record->isVariable() ? $record->variants()->orderBy('id')->first() : $record;

                return $target ? self::formData($target) : [];
            })
            ->schema(fn (Product $record): array => [
                Select::make('product_id')
                    ->label('Товар или торговое предложение')
                    ->options(fn (): array => $record->isVariable()
                        ? $record->variants()->orderBy('name')->get()->mapWithKeys(fn (Product $offer): array => [$offer->id => $offer->name.' ('.$offer->sku.')'])->all()
                        : [$record->id => $record->name.' ('.$record->sku.')'])
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, Set $set) use ($record): void {
                        $target = self::target($record, $state);
                        $set('price', $target?->price);
                        $set('original_price', $target?->original_price);
                        $set('bundle_price', $target?->bundle_price);
                    }),
                DecimalProductInput::make('price')->label('Цена продажи')->prefix('₽')->minValue(0)
                    ->required(fn (Get $get): bool => ! self::isKit(self::target($record, $get('product_id'))))
                    ->visible(fn (Get $get): bool => ! self::isKit(self::target($record, $get('product_id')))),
                DecimalProductInput::make('original_price')->label('Цена до скидки')->prefix('₽')->minValue(0)
                    ->visible(fn (Get $get): bool => ! self::isKit(self::target($record, $get('product_id')))),
                BundlePriceField::make()
                    ->visible(fn (Get $get): bool => self::isKit(self::target($record, $get('product_id')))),
            ])
            ->action(function (Product $record, array $data): void {
                DB::transaction(function () use ($record, $data): void {
                    $target = self::target($record, $data['product_id'] ?? null, lock: true);
                    abort_unless($target, 422);
                    Gate::authorize('updateCommercial', $target);

                    $rules = self::isKit($target)
                        ? ['bundle_price' => ['nullable', 'numeric', 'min:0.01', 'decimal:0,2']]
                        : ['price' => ['required', 'numeric', 'min:0'], 'original_price' => ['nullable', 'numeric', 'min:0']];
                    $prices = Validator::make($data, $rules)->validate();
                    $target->forceFill($prices)->save();
                    $target->flushCache();
                });
            })
            ->successNotificationTitle('Цены сохранены');
    }

    private static function target(Product $record, mixed $id, bool $lock = false): ?Product
    {
        if (! is_numeric($id)) {
            return null;
        }

        $query = $record->isVariable() ? $record->variants()->getQuery() : Product::query()->whereKey($record->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->whereKey((int) $id)->first();
    }

    private static function isKit(?Product $product): bool
    {
        return (bool) ($product?->is_sellable_bundle || $product?->parentProduct?->is_sellable_bundle);
    }

    private static function formData(Product $product): array
    {
        return ['product_id' => $product->id, 'price' => $product->price, 'original_price' => $product->original_price, 'bundle_price' => $product->bundle_price];
    }
}
