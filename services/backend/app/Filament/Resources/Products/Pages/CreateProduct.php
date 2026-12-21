<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Pages\CreateRecord;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product\Product;
use App\Services\Catalog\OneCProductSyncService;
use App\Services\Product\ProductAttributeSyncService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;

    protected array $productAttributesData = [];
    protected ?string $manufacturerName = null;

    /**
     * Перед созданием товара гарантируем, что поля,
     * которые не могут быть NULL в БД, не уйдут как null.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (auth()->check() && ! auth()->user()->can('update product_commercial')) {
            $data['price'] = 0;
            unset($data['original_price'], $data['bundle_price']);
        }

        $this->manufacturerName = $data['manufacturer_name'] ?? null;
        unset($data['manufacturer_name']);
        $this->productAttributesData = $data['product_attributes'] ?? [];
        unset($data['product_attributes']);

        if (! array_key_exists('sku', $data) || $data['sku'] === null) {
            $data['sku'] = '';
        }

        return $data;
    }

    protected function handleRecordCreation(array $data): Product
    {
        try {
            return parent::handleRecordCreation($data);
        } catch (ValidationException $e) {
            Notification::make()
                ->title('Ошибка валидации')
                ->danger()
                ->body('Пожалуйста, исправьте ошибки в форме.')
                ->send();

            throw $e;
        }
    }

    protected function afterCreate(): void
    {
        app(ProductAttributeSyncService::class)->sync($this->record, $this->productAttributesData);
        app(\App\Services\Product\ProductManufacturer::class)->save($this->record, $this->manufacturerName);

        $this->record->flushCache();

    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncFrom1C')
                ->authorize(fn (): bool => auth()->user()?->can('update product_commercial') ?? false)
                ->label('Загрузить из 1С')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('primary')
                ->form([
                    TextInput::make('external_id')
                        ->label('Код товара в 1С')
                        ->required()
                        ->helperText('Введите external_id товара из системы 1С'),
                ])
                ->action(function (array $data, $livewire) {
                    $externalId = $data['external_id'];
                    $service = app(OneCProductSyncService::class);
                    $product = $service->syncProductByExternalId($externalId);
                    if (! $product) {
                        Notification::make()
                            ->title('Товар не найден в 1С')
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Товар успешно загружен из 1С')
                        ->success()
                        ->send();

                    $livewire->redirect(route('filament.admin_sv.resources.products.edit', ['record' => $product->id]));
                }),
        ];
    }
}
