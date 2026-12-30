<?php

namespace App\Filament\Resources\Products\Pages;

use App\Actions\Inventory\Sync\RefreshProductStocksFrom1CAction;
use App\Actions\Product\ConvertProductWithOneCCode;
use App\Filament\Resources\Pages\EditRecord;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\RelationManagers\ProductVariantsRelationManager;
use App\Models\Product\Product;
use App\Services\Catalog\OneCProductSyncService;
use App\Services\Product\ProductAttributeSyncService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected array $productAttributesData = [];
    protected ?string $manufacturerName = null;

    #[\Livewire\Attributes\Locked]
    public string $openedProductVersion = '';

    #[\Livewire\Attributes\Locked]
    public array $openedBasePrice = [];

    public function hasDatabaseTransactions(): bool
    {
        return true;
    }

    private function productVersion(Product $product): string
    {
        // The separate immutable 1C-code guard remains authoritative for that field.
        $attributes = \Illuminate\Support\Arr::except($product->getRawOriginal(), ['external_id', 'updated_at', 'price', 'onec_price_locked']);
        ksort($attributes);

        return hash('sha256', serialize($attributes));
    }

    protected function beforeValidate(): void
    {
        $fresh = Product::lockForUpdate()->findOrFail($this->record->getKey());
        if (! hash_equals($this->openedProductVersion, $this->productVersion($fresh))) {
            Notification::make()->title('Карточка изменилась после открытия')
                ->body('Ваши данные сохранены в форме. Откройте актуальную карточку в другой вкладке и сравните изменения.')
                ->warning()->persistent()->send();
            throw ValidationException::withMessages(['data.name' => 'Карточка изменилась. Сравните с актуальной версией перед сохранением.']);
        }
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->openedProductVersion = $this->productVersion($this->getRecord());
        $this->openedBasePrice = \App\Services\Product\ManualBasePrice::snapshot($this->getRecord());
        if ($this->getRecord()->isVariant() && $this->getRecord()->parentProduct !== null) {
            $this->redirect(ProductResource::getUrl('edit', ['record' => $this->getRecord()->parentProduct]));
            return;
        }
        app(\App\Services\Audit\ActivityAudit::class)->staffRecordOpened($this->getRecord(), true);
    }

    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction()
                ->label('Сохранить')
                ->icon('heroicon-m-check'),
            Action::make('saveAndStay')
                ->label('Сохранить и остаться')
                ->icon('heroicon-m-pencil-square')
                ->color('gray')
                ->action('saveAndStay')
                ->keyBindings(['mod+shift+s']),
            $this->getCancelFormAction(),
        ];
    }

    public function saveAndStay(): void
    {
        $this->stayAfterSave = true;
        $wasVariable = (bool) $this->getRecord()->is_variable;

        $this->save();

        // Схема вкладок закэширована по товару до сохранения — пересобираем её
        if ($wasVariable !== (bool) $this->getRecord()->is_variable) {
            unset($this->cachedSchemas['content']);
            $this->activeRelationManager = $this->getRecord()->is_variable
                ? (string) array_key_first($this->getRelationManagers())
                : null;
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('useOneCPrice')
                ->label('Брать цену из 1С')
                ->visible(fn (): bool => $this->getRecord()->onec_price_locked && \App\Services\Product\ManualBasePrice::linked($this->getRecord()))
                ->authorize(fn (): bool => ProductResource::canEdit($this->getRecord()))
                ->requiresConfirmation()
                ->modalDescription('Снять ручную защиту? Текущая цена не меняется сейчас; она будет обновляться при следующей синхронизации 1С.')
                ->action(function (): void {
                    $fresh = \App\Services\Product\ManualBasePrice::release($this->getRecord(), $this->openedBasePrice);
                    $this->getRecord()->refresh();
                    $this->openedBasePrice = \App\Services\Product\ManualBasePrice::snapshot($fresh);
                    $this->data['price'] = $fresh->price;
                    Notification::make()->title('Автоматическое обновление цены разрешено')->success()->send();
                }),

            Action::make('openParentProduct')
                ->label('Корневой товар')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('info')
                ->tooltip(fn (): ?string => $this->record?->parentProduct
                    ? 'Открыть: '.(string) $this->record->parentProduct->name
                    : null)
                ->url(fn (): ?string => $this->record?->parent_product_id
                    ? ProductResource::getUrl('edit', ['record' => $this->record->parent_product_id])
                    : null)
                ->visible(fn (): bool => $this->record?->parentProduct !== null),

            ActionGroup::make([
                Action::make('viewOnSite')
                    ->label('Просмотр на сайте')
                    ->icon('heroicon-o-eye')
                    ->visible(fn (): bool => ! $this->record->isVariable() || $this->record->isVariant())
                    ->url(fn () => $this->record->siteUrl())
                    ->openUrlInNewTab(),

                Action::make('refreshStocksFrom1C')
                    ->label('Обновить остатки из 1С')
                    ->icon('heroicon-o-arrow-path')
                    ->color('primary')
                    ->action(function (): void {
                        $result = app(RefreshProductStocksFrom1CAction::class)
                            ->execute($this->record);

                        $this->record->refresh();

                        if ($result['errors'] > 0) {
                            Notification::make()
                                ->title('Остатки обновлены частично')
                                ->body(
                                    "Обновлено: {$result['synced']}; "
                                    ."пропущено: {$result['skipped']}; "
                                    ."ошибок: {$result['errors']}."
                                    .(($result['blocked_stock_rows'] ?? 0) > 0 ? " Некоторые склады требуют сверки движений заказов." : "")
                                )
                                ->warning()
                                ->send();

                            return;
                        }

                        if ($result['synced'] === 0) {
                            Notification::make()
                                ->title('Нечего обновлять')
                                ->body('У товара или его торговых предложений не указан код 1С.')
                                ->warning()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title('Остатки обновлены из 1С')
                            ->body(
                                "Позиций: {$result['synced']}; "
                                ."получено складских строк: {$result['warehouse_rows']}."
                            )
                            ->success()
                            ->send();
                    }),

                Action::make('legacySyncFrom1C')
                    ->label('Legacy: полная загрузка из 1С')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Полная загрузка товара из 1С')
                    ->modalDescription('Это старый механизм. Он может изменить цену, контент, характеристики и структуру товара. Для обычной работы используйте «Обновить остатки из 1С».')
                    ->form([
                        TextInput::make('external_id')
                            ->label('Код товара в 1С')
                            ->default(fn (): ?string => $this->record?->external_id)
                            ->required(),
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

                        $livewire->form->fill($product->toArray());
                        $livewire->save();

                        Notification::make()
                            ->title('Legacy-синхронизация выполнена')
                            ->warning()
                            ->send();
                    }),

                DeleteAction::make()
                    ->label('Удалить')
                    ->before(function (DeleteAction $action, Product $record): void {
                        if ($record->variants()->exists()) {
                            Notification::make()->danger()->title('У товара есть торговые предложения')
                                ->body('Перенесите или удалите их, затем удалите общую карточку.')->send();
                            $action->halt();
                        }
                    }),
            ])
                ->label('Действия')
                ->icon('heroicon-o-ellipsis-horizontal')
                ->color('gray')
                ->button(),
        ];
    }

    /**
     * На странице редактирования товара хлебные крошки дублируют название товара
     * и занимают заметную высоту. Возврат к списку остаётся через навигацию/Cancel.
     */
    public static function clearOneCCodeAction(): Action
    {
        return Action::make('clearOneCCode')
            ->label('Стереть код 1С')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Стереть код 1С и сделать товар вариативным?')
            ->modalDescription(fn (EditProduct $livewire): string => 'Код '.$livewire->getRecord()->external_id.' будет удалён с общей карточки. Складские остатки останутся на ней.')
            ->modalSubmitActionLabel('Стереть код')
            ->authorize(fn (EditProduct $livewire): bool => ProductResource::canEdit($livewire->getRecord()))
            ->schema([Hidden::make('expected_code')->required()])
            ->fillForm(fn (EditProduct $livewire): array => ['expected_code' => $livewire->getRecord()->external_id])
            ->action(function (EditProduct $livewire, array $data): void {
                try {
                    app(ConvertProductWithOneCCode::class)->execute($livewire->getRecord(), $data['expected_code']);
                } catch (ValidationException $exception) {
                    Notification::make()->title($exception->validator->errors()->first())->danger()->send();
                    return;
                }

                $livewire->refreshAfterOneCConversion();
                Notification::make()->title('Код 1С стёрт.')->success()->send();
            });
    }

    public static function createOfferWithOneCCodeAction(): Action
    {
        // CreateAction автоматически получает URL страницы создания товара от Filament.
        // Здесь нужен только модальный сценарий на текущей странице редактирования.
        return Action::make('createOfferWithOneCCode')
            ->label('Создать торговое предложение')
            ->modalHeading('Добавить торговое предложение')
            ->modalDescription(fn (EditProduct $livewire): string => 'При создании предложения код '.$livewire->getRecord()->external_id.' будет снят с общей карточки. Проверьте склады и остатки в форме.')
            ->model(Product::class)
            ->modal()
            ->modalSubmitActionLabel('Создать торговое предложение')
            ->successNotificationTitle('Торговое предложение создано.')
            ->databaseTransaction()
            ->authorize(fn (EditProduct $livewire): bool => ProductResource::canEdit($livewire->getRecord()) && ProductResource::canCreate())
            // В Filament 4.3 действие внутри формы может унаследовать запись родителя.
            // Модалка создаёт новое ТП и не должна сохранять связи общей карточки.
            ->schema(fn (Schema $schema, EditProduct $livewire): Schema => ProductVariantsRelationManager::offerForm(
                $schema->model(Product::class)->operation('create'),
                $livewire->getRecord(),
                transferCode: true,
            ))
            ->action(function (array $data, EditProduct $livewire, Schema $schema, Action $action): void {
                $stocks = array_values($data['warehouseStocks'] ?? []);
                unset($data['warehouseStocks']);
                $data['stock'] = $stocks === [] ? ($data['stock'] ?? 0) : array_sum(array_column($stocks, 'quantity'));
                $path = $schema->getStatePath();

                try {
                    $offer = app(ConvertProductWithOneCCode::class)->execute(
                        $livewire->getRecord(),
                        (string) $data['external_id'],
                        function (Product $parent) use ($data, $stocks, $path, $livewire): Product {
                            if (\App\Services\Product\ManualBasePrice::snapshot($parent) !== $livewire->openedBasePrice) {
                                throw ValidationException::withMessages([
                                    filled($path) ? $path.'.price' : 'price' => 'Цена исходной карточки изменилась. Обновите форму перед переносом.',
                                ]);
                            }
                            $offer = ProductVariantsRelationManager::createOffer($parent, $data, $path, [...$livewire->openedBasePrice, 'preserve_lock'=>(bool)$parent->onec_price_locked]);
                            $offer->warehouseStocks()->createMany($stocks);

                            return $offer;
                        },
                    );
                } catch (ValidationException $exception) {
                    if (! $exception->validator->errors()->has('operation')) {
                        throw $exception;
                    }

                    throw ValidationException::withMessages([
                        filled($path) ? $path.'.external_id' : 'external_id' => $exception->validator->errors()->first(),
                    ]);
                }

                // Сохраняем связи (цвета, изображения) только у созданного ТП.
                $schema->model($offer)->saveRelationships();
                $livewire->refreshAfterOneCConversion(movedStocks: true);
                $action->success();
            });
    }

    private function refreshAfterOneCConversion(bool $movedStocks = false): void
    {
        $this->getRecord()->refresh();
        $this->openedProductVersion = $this->productVersion($this->getRecord());
        $this->openedBasePrice = \App\Services\Product\ManualBasePrice::snapshot($this->getRecord());
        $this->data['price'] = $this->getRecord()->price;
        $this->data['external_id'] = null;
        $this->data['is_variable'] = true;

        if ($movedStocks) {
            $this->data['warehouseStocks'] = [];
            $this->data['sku'] = null;
            $this->data['stock'] = 0;
            $this->data['backorder'] = false;
        }

        unset($this->cachedSchemas['content']);
        $this->activeRelationManager = (string) array_key_first($this->getRelationManagers());
    }

    public function hasResourceBreadcrumbs(): bool
    {
        return false;
    }

    /**
     * Одна колонка в корне — двухколоночная раскладка задаётся в ProductClassicForm через Grid.
     */
    public function defaultForm(\Filament\Schemas\Schema $schema): \Filament\Schemas\Schema
    {
        return $schema
            ->columns(1)
            ->inlineLabel($this->hasInlineLabels())
            ->model($this->getRecord())
            ->operation('edit')
            ->statePath('data');
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $product = $this->record;
        if ($product?->isVariant()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'data.name' => 'Предложение редактируется через «Изменить» в родительской карточке. Откройте её заново.',
            ]);
        }
        if ($product && $product->variants()->count() > 0) {
            $data['is_variable'] = true;
        }

        $this->manufacturerName = $data['manufacturer_name'] ?? null;
        unset($data['manufacturer_name']);
        $this->productAttributesData = $data['product_attributes'] ?? [];
        unset($data['product_attributes']);

        return $data;
    }

    protected function handleRecordUpdate(\Illuminate\Database\Eloquent\Model $record, array $data): \Illuminate\Database\Eloquent\Model
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($record, $data) {
            $current = Product::lockForUpdate()->findOrFail($record->getKey());
            if (! empty($data['is_variable']) && ! $current->isVariable() && ! $current->is_sellable_bundle
                && (filled($current->external_id) || filled($data['external_id'] ?? null))) {
                throw ValidationException::withMessages([
                    'data.is_variable' => filled($current->external_id)
                        ? 'Сотрите код 1С или создайте с ним торговое предложение.'
                        : 'Сначала сохраните код 1С без переключения товара на вариативный.',
                ]);
            }

            // Проверяем актуальное состояние под блокировкой, а не снимок открытой формы.
            if ($current->variants()->exists()) {
                $data['is_variable'] = true;
            }

            if (array_key_exists('external_id', $data)) {
                $value = trim((string) $data['external_id']);
                if (filled($current->external_id) && $value !== (string) $current->external_id) {
                    throw ValidationException::withMessages([
                        'data.external_id' => 'Код 1С уже заполнен. Обновите страницу: менять сохранённый код нельзя.',
                    ]);
                }

                if ($value !== '' && ! $current->isVariant() && ! $current->is_sellable_bundle
                    && ($current->isVariable() || ! empty($data['is_variable']))) {
                    throw ValidationException::withMessages([
                        'data.is_variable' => 'Код 1С вариативного товара должен находиться в торговом предложении. Обновите страницу и проверьте данные.',
                    ]);
                }

                $data['external_id'] = $value === '' ? null : $value;
            }
            $data = \App\Services\Product\ManualBasePrice::updateData($current, $data, $this->openedBasePrice, 'data.price');
            // Filament keeps the original record instance for afterSave/form state.
            $record->setRawAttributes($current->getAttributes(), true);
            try {
                parent::handleRecordUpdate($record, $data);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $exception) {
                $message = $exception->getPrevious()?->getMessage() ?? '';
                if (! str_contains($message, 'products_external_id_unique')
                    && ! str_contains($message, 'UNIQUE constraint failed: products.external_id')) {
                    throw $exception;
                }

                throw ValidationException::withMessages([
                    'data.external_id' => 'Этот код 1С уже используется другим товаром или торговым предложением. Обновите страницу и проверьте код.',
                ]);
            }

            return $record;
        });
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $product = $this->record;

        $data['excerpt'] = is_string($data['excerpt'] ?? null) ? $data['excerpt'] : '';
        // Convert plain-text breaks before RichEditor casts HTML into its document.
        $data['description'] = app(\App\Services\Product\ProductDescriptionHtml::class)->forEditor(
            is_string($data['description'] ?? null) ? $data['description'] : '',
        );

        if ($product) {
            $attributes = $product->attributes()->withPivot('attribute_value_id', 'custom_value')->get();
            $data['manufacturer_name'] = app(\App\Services\Product\ProductManufacturer::class)->value($product);
            $data['product_attributes'] = $attributes->where('slug', '!=', \App\Models\Product\Attribute::SLUG_MANUFACTURER)->groupBy('id')->map(function ($items) {
                $attribute = $items->first();
                $valueIds = $items->pluck('pivot.attribute_value_id')->filter()->unique()->values()->all();
                return [
                    'attribute_id' => $attribute->id,
                    'attribute_value_id' => $attribute->is_multiple ? $valueIds : ($valueIds[0] ?? null),
                    'custom_value' => $attribute->pivot->custom_value,
                ];
            })->values()->toArray();
        } else {
            $data['product_attributes'] = [];
        }

        return $data;
    }

    protected function afterSave(): void
    {
        $product = $this->record;
        if ($product) {
            app(ProductAttributeSyncService::class)->sync($product, $this->productAttributesData);
            app(\App\Services\Product\ProductManufacturer::class)->save($product, $this->manufacturerName);
        }

        if ($product) {
            $variantsCount = $product->variants()->count();
            if ($variantsCount > 0 && ! $product->is_variable) {
                $product->update(['is_variable' => true]);
            }

            $product->flushCache();
            $fresh = $product->fresh();
            $this->openedProductVersion = $this->productVersion($fresh);
            $this->openedBasePrice = \App\Services\Product\ManualBasePrice::snapshot($fresh);
            $this->data['price'] = $fresh->price;

        }
    }

    public function getTitle(): string
    {
        if ($this->record?->isVariant()) {
            return 'ТП: '.Str::limit((string) $this->record->name, 52);
        }

        return 'Товар: '.Str::limit((string) $this->record?->name, 58);
    }

    public static function getNavigationLabel(): string
    {
        return __('filament/admin_sv/edit_product.title');
    }
}
