<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Actions\Product\AttachProductsToVariableProductAction;
use App\Actions\Product\BuildMergedProductDraftAction;
use App\Actions\Product\DetachVariantFromParentAction;
use App\Actions\Product\GetVariationAttributesForProductAction;
use App\Actions\Product\SyncVariantVariationAttributesAction;
use App\Filament\Forms\AttributeValueSelect;
use App\Filament\Forms\ProductAttributeFormLookup;
use App\Filament\Forms\ProductColorRowsField;
use App\Filament\Forms\WarehouseStocksFormComponents;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Support\GuardsProductAggregate;
use App\Models\Product\AttributeValue;
use App\Models\Product\Product;
use App\Models\Settings\ProductStockSettings;
use App\Services\Inventory\WarehouseStockResolver;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use App\Filament\Forms\DecimalProductInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Vanilo\Product\Models\ProductState;

class ProductVariantsRelationManager extends RelationManager
{
    use GuardsProductAggregate;

    private const EXTERNAL_ID_TAKEN = 'Этот код 1С уже закреплён за другим товаром или торговым предложением.';

    protected static string $relationship = 'variants';

    protected static ?string $title = 'Торговые предложения';

    protected static ?string $recordTitleAttribute = 'name';

    // Активна после «Сохранить и остаться»: грузится в том же ответе, высота страницы стабильна
    protected static bool $isLazy = false;

    public static function canViewForRecord($ownerRecord, string $pageClass): bool
    {
        // Запрещаем просмотр торговых предложений для торговых предложений
        if ($ownerRecord->isVariant()) {
            return false;
        }
        // Показываем вкладку только для вариативных товаров (чтобы можно было добавить торговые предложения)
        if (!$ownerRecord->is_variable) {
            return false;
        }
        return parent::canViewForRecord($ownerRecord, $pageClass);
    }


    /**
     * Filament восстанавливает действие через отфильтрованную связь. При отвязке/удалении
     * у действия больше нет модели: не подменяем её запросом за пределами родителя.
     * Оставляем уже открытый черновик доступным для копирования без кнопки записи.
     */
    protected function resolveTableAction(array $action, array $parentActions): Action
    {
        $name = $action['name'] ?? '';
        $key = $action['context']['recordKey'] ?? null;
        if ($parentActions !== [] || ! in_array($name, ['edit', 'editKitComposition'], true) || ! $key) {
            return parent::resolveTableAction($action, $parentActions);
        }
        $root = $this->getOwnerRecord();
        \Illuminate\Support\Facades\Gate::authorize('view', $root);
        \Illuminate\Support\Facades\Gate::authorize('update', $root);
        // Проверяем саму связь и текущие права на конкретное ТП, в том числе при
        // повторной гидратации: одного дозволения редактировать родителя недостаточно.
        $scoped = $this->getTableRecord((string) $key);
        if ($scoped instanceof Product) {
            \Illuminate\Support\Facades\Gate::authorize('view', $scoped);
            \Illuminate\Support\Facades\Gate::authorize('update', $scoped);
            return parent::resolveTableAction($action, $parentActions);
        }
        if ((string) ($this->openedAggregateRecordIds[$name] ?? '') !== (string) $key) {
            return Action::make($name)->livewire($this)->disabled();
        }
        // Используем запись только для повторной авторизации, не для наполнения
        // редактора. Если она всё ещё в родительской связи, но отфильтрована, либо
        // существует за пределами глобальных scopes, отклоняем раскрытие черновика.
        $current = Product::query()->find($key);
        if ($current) {
            \Illuminate\Support\Facades\Gate::authorize('view', $current);
            \Illuminate\Support\Facades\Gate::authorize('update', $current);
            abort_if((int) $current->parent_product_id === (int) $root->getKey(), 403);
        } else {
            abort_if(\Illuminate\Support\Facades\DB::table('products')->where('id', $key)->exists(), 403);
        }

        return Action::make($name)
            ->livewire($this)
            ->modal(true)
            ->modalHeading('Предложение больше недоступно')
            ->modalDescription('Предложение удалено, отвязано или больше не доступно. Черновик сохранён для копирования. Скопируйте нужные данные и закройте окно.')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Закрыть')
            ->beforeFormValidated(fn (Action $action) => $action->halt(shouldRollBackDatabaseTransaction: true))
            ->before(fn (Action $action) => $action->halt(shouldRollBackDatabaseTransaction: true))
            ->schema([
                Placeholder::make('retainedDraft')->hiddenLabel()->content(function (): HtmlString {
                    $draft = $this->mountedActions[0]['data'] ?? [];
                    // Не выводим временные пути загруженных файлов и не запрашиваем удалённую запись.
                    unset($draft['images'], $draft['gallery']);
                    $json = json_encode($draft, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
                    return new HtmlString('<pre style="white-space:pre-wrap;overflow-wrap:anywhere;user-select:text">'.e($json).'</pre>');
                }),
            ])
            ->action(fn (Action $action) => $action->halt(shouldRollBackDatabaseTransaction: true));
    }

    public function form(Schema $schema): Schema
    {
        return self::offerForm($schema, $this->getOwnerRecord());
    }

    public static function offerForm(Schema $schema, Product $parentProduct, bool $transferCode = false): Schema
    {
        // Основные поля вариации (идентичность и базовые данные)
        $components = [
            Section::make('Основные данные вариации')
                ->description('Название, SKU, цена и статус торгового предложения')
                ->schema([
                    TextInput::make('name')
                        ->label('Название вариации')
                        ->required()
                        ->maxLength(255)
                        ->default(fn() => $parentProduct->name)
                        ->helperText('Название вариации товара'),

                    TextInput::make('sku')
                        ->label('Артикул (SKU)')
                        ->required()
                        ->unique(ignorable: $transferCode ? $parentProduct : null, ignoreRecord: true)
                        ->default($transferCode ? ($parentProduct->sku ?: $parentProduct->external_id) : null)
                        ->maxLength(255)
                        ->helperText('Уникальный артикул вариации'),

                    DecimalProductInput::make('price')
                        ->label('Цена')
                        ->prefix('₽')
                        ->required()
                        ->disabled(fn (): bool => (bool) $parentProduct->is_sellable_bundle)
                        ->default(fn() => $parentProduct->is_sellable_bundle ? 0 : $parentProduct->price)
                        ->helperText($parentProduct->is_sellable_bundle
                            ? 'Цена комплекта формируется суммой цен конкретных SKU в модальном редакторе «Состав комплекта».'
                            : 'Цена вариации. Ручное изменение цены с кодом 1С сохраняется до возврата к автоматической цене.'),

                    DecimalProductInput::make('original_price')
                        ->label('Старая цена')
                        ->default($transferCode ? $parentProduct->original_price : null)
                        ->prefix('₽')
                        ->visible(fn (): bool => ! $parentProduct->is_sellable_bundle)
                        ->helperText('Цена до скидки'),

                    TextInput::make('stock')
                        ->label('Остаток (общий)')
                        ->numeric()
                        ->default($transferCode ? $parentProduct->stock : 0)
                        ->required()
                        ->visible(fn (): bool => ! $parentProduct->is_sellable_bundle
                            && ! app(ProductStockSettings::class)->usesWarehouseAccounting())
                        ->dehydrated(fn (): bool => ! $parentProduct->is_sellable_bundle
                            && ! app(ProductStockSettings::class)->usesWarehouseAccounting())
                        ->helperText('Используется, если складской учёт выключен в настройках остатков.'),

                    Toggle::make('backorder')
                        ->label('Разрешить предзаказ')
                        ->visible(fn (): bool => ! $parentProduct->is_sellable_bundle)
                        ->default($transferCode && $parentProduct->backorder),

                    Select::make('state')
                        ->label('Статус')
                        ->options([
                            ProductState::ACTIVE => 'Активен',
                            ProductState::DRAFT => 'Черновик',
                            ProductState::INACTIVE => 'Неактивен',
                        ])
                        ->default(ProductState::ACTIVE)
                        ->required(),
                ])
                ->columns(1),
        ];

        // Параметры вариации, которые определяют её название/уникальность в системе
        $variantAttributeFields = [];
        $otherVariationAttributesSectionFields = [];
        $variationAttributes = app(GetVariationAttributesForProductAction::class)->execute($parentProduct, loadValues: false);
        foreach ($variationAttributes as $attr) {
            $isVariantAttribute = $attr->slug === \App\Models\Product\Attribute::SLUG_VARIANT;
            // Строковые типы + числовой ввод (number_input) рендерим как поля ввода,
            // а select/number/color — как выбор из списка значений
            $isInputType = in_array($attr->type, ['string', 'text', 'number_input']);
            $hasOptions = (bool) $attr->values_exists;

            // Если allow_custom_value включен И есть предопределенные значения —
            // для НЕ-списочных типов (не select) показываем Select + поле для ручного ввода.
            // Для чистых списков (type=select) даём только готовые значения без своего текста.
            if ($attr->allow_custom_value && $hasOptions && $attr->type !== 'select') {
                $selectField = AttributeValueSelect::make('variation_attr_' . $attr->id)
                    ->label($attr->name . ' (из списка)')
                    ->multiple(fn () => $attr->is_multiple)
                    ->withLazyValues((int) $attr->id)
                    ->searchable()
                    ->helperText('Выберите значение из списка или введите своё ниже')
                    ->live()
                    ->afterStateUpdated(function ($state, $set, $get) use ($attr) {
                        // При выборе значения из списка очищаем кастомное поле
                        if (!empty($state)) {
                            $set('variation_custom_' . $attr->id, null);
                        }
                    })
                    ->createOptionForm(function () use ($attr) {
                        $fields = [
                            TextInput::make('value')
                                ->label('Название значения')
                                ->required()
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn ($state, callable $set) => $set('slug', Str::slug($state))),
                            TextInput::make('slug')
                                ->label('Слаг')
                                ->helperText('Оставьте пустым для автоматической генерации'),
                        ];
                        $fields[] = TextInput::make('sort_order')
                            ->label('Порядок')
                            ->numeric()
                            ->default(0);
                        return $fields;
                    })
                    ->createOptionUsing(function (array $data, $get) use ($attr): int {
                        $data['attribute_id'] = $attr->id;
                        $value = AttributeValue::create($data);
                        return $value->id;
                    });

                $textField = TextInput::make('variation_custom_' . $attr->id)
                    ->label($attr->name . ' (ручной ввод)')
                    ->maxLength(500)
                    ->numeric($attr->type === 'number_input')
                    ->helperText('Или введите произвольное значение (например, для комплекта у каждого товара свой набор)')
                    ->visible(fn ($get) => empty($get('variation_attr_' . $attr->id)))
                    ->required(function ($get) use ($attr, $isVariantAttribute) {
                        // Если атрибут обязательный (или это Вариант) и не выбрано значение из списка — требуем ручной ввод
                        return ($isVariantAttribute || $attr->is_required) && empty($get('variation_attr_' . $attr->id));
                    })
                    ->live()
                    ->afterStateUpdated(function ($state, $set, $get) use ($attr) {
                        // При вводе кастомного значения очищаем Select
                        if (!empty($state)) {
                            $set('variation_attr_' . $attr->id, null);
                        }
                    });

                if ($isVariantAttribute) {
                    $variantAttributeFields[] = $selectField;
                    $variantAttributeFields[] = $textField;
                } else {
                    $otherVariationAttributesSectionFields[] = $selectField;
                    $otherVariationAttributesSectionFields[] = $textField;
                }
            }
            // Для input-типов (string/text/number_input) без списков или без allow_custom_value — только поле ввода
            elseif ($isInputType) {
                $field = TextInput::make('variation_custom_' . $attr->id)
                    ->label($isVariantAttribute ? 'Вариант (название вариации)' : $attr->name)
                    ->maxLength(500)
                    ->numeric($attr->type === 'number_input')
                    ->required($isVariantAttribute || $attr->is_required);
                if ($isVariantAttribute) {
                    $variantAttributeFields[] = $field;
                } else {
                    $otherVariationAttributesSectionFields[] = $field;
                }
            }
            // Если allow_custom_value включен, но нет предопределенных значений - только текстовое поле
            elseif ($attr->allow_custom_value && !$hasOptions) {
                $field = TextInput::make('variation_custom_' . $attr->id)
                    ->label($attr->name)
                    ->maxLength(500)
                    ->required($isVariantAttribute || $attr->is_required)
                    ->helperText('Ручной ввод значения (например, для комплекта)');
                if ($isVariantAttribute) {
                    $variantAttributeFields[] = $field;
                } else {
                    $otherVariationAttributesSectionFields[] = $field;
                }
            }
            // Иначе - только Select с предопределенными значениями
            else {
                $field = AttributeValueSelect::make('variation_attr_' . $attr->id)
                    ->multiple(fn () => $attr->is_multiple)
                    ->label($attr->name)
                    ->withLazyValues((int) $attr->id)
                    ->required(($isVariantAttribute || $attr->is_required) && $hasOptions)
                    ->helperText($isVariantAttribute
                        ? 'Основной параметр, который определяет название и уникальность вариации.'
                        : 'Параметр торгового предложения'
                    )
                    ->createOptionForm(function () use ($attr) {
                        $fields = [
                            TextInput::make('value')
                                ->label('Название значения')
                                ->required()
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn ($state, callable $set) => $set('slug', Str::slug($state))),
                            TextInput::make('slug')
                                ->label('Слаг')
                                ->helperText('Оставьте пустым для автоматической генерации'),
                        ];
                        $fields[] = TextInput::make('sort_order')
                            ->label('Порядок')
                            ->numeric()
                            ->default(0);
                        return $fields;
                    })
                    ->createOptionUsing(function (array $data, $get) use ($attr): int {
                        $data['attribute_id'] = $attr->id;
                        $value = AttributeValue::create($data);
                        return $value->id;
                    });
                if ($isVariantAttribute) {
                    $variantAttributeFields[] = $field;
                } else {
                    $otherVariationAttributesSectionFields[] = $field;
                }
            }
        }

        // Отдельный блок для ключевого атрибута "Вариант"
        if (!empty($variantAttributeFields)) {
            $components[] = Section::make('Вариант')
                ->description('Основной параметр, который определяет название вариации в системе и на сайте.')
                ->schema($variantAttributeFields)
                ->columns(2)
                ->collapsible()
                ->collapsed();
        }

        // Остальные параметры вариации
        if (!empty($otherVariationAttributesSectionFields)) {
            $components[] = Section::make('Параметры вариации')
                ->description('Атрибуты, которые отличают вариации друг от друга (размер, комплект и т.п.).')
                ->schema($otherVariationAttributesSectionFields)
                ->columns(2)
                ->collapsible()
                ->collapsed();
        }

        $components[] = ProductColorRowsField::section('Цвета этой вариации; палитра товара собирается из вариаций.');

        $components[] = Section::make('Склад (1С)')
            ->description('Идентификатор в 1С и остатки по складам. Данные обновляются через очередь integration-1c.')
            ->schema([
                TextInput::make('external_id')
                    ->label('Внешний ID 1С (external_id)')
                    ->unique(table: Product::class, ignorable: $transferCode ? $parentProduct : null, ignoreRecord: true)
                    ->default($transferCode ? $parentProduct->external_id : null)
                    ->readOnly($transferCode)
                    ->validationMessages(['unique' => self::EXTERNAL_ID_TAKEN])
                    ->mutateStateForValidationUsing(self::normalizeExternalId(...))
                    ->dehydrateStateUsing(self::normalizeExternalId(...))
                    ->maxLength(255)
                    ->helperText('UUID торгового предложения в кэше 1С. Обязателен для автоматической загрузки остатков по складам.')
                    ->columnSpanFull(),

                WarehouseStocksFormComponents::warehouseStocksRepeater(saveRelationship: ! $transferCode)
                    ->default(fn () => $transferCode ? $parentProduct->warehouseStocks()->get(['warehouse_id', 'quantity'])->toArray() : [])
                    ->visible(fn (): bool => $transferCode || app(ProductStockSettings::class)->usesWarehouseAccounting())
                    ->helperText('Остатки по складам. Склады подтягиваются из 1С при синхронизации (stockId).'),
            ])
            ->collapsible()
            ->collapsed(! $transferCode)
            ->visible(fn (): bool => ! $parentProduct->is_sellable_bundle);

        $components[] = Section::make('Изображения торгового предложения')
            ->description('Загрузка главного изображения и галереи для этого торгового предложения')
            ->schema([
                SpatieMediaLibraryFileUpload::make('images')
                    ->collection('images')
                    ->label('Главное изображение')
                    ->helperText('Основное изображение торгового предложения. Будет автоматически создана миниатюра 300x300px')
                    ->image()
                    ->imageEditor()
                    ->imagePreviewHeight('180')
                    ->conversion('thumb')
                    ->maxSize(10240)
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->columnSpanFull(),

                SpatieMediaLibraryFileUpload::make('gallery')
                    ->collection('gallery')
                    ->label('Галерея изображений')
                    ->helperText('Меняйте порядок уже загруженных фото перетаскиванием. Главное изображение показывается первым, затем галерея. До 20 изображений в галерее.')
                    ->multiple()
                    ->reorderable()
                    ->appendFiles()
                    ->panelLayout('grid')
                    ->imagePreviewHeight('140')
                    ->image()
                    ->imageEditor()
                    ->conversion('thumb')
                    ->maxFiles(20)
                    ->maxSize(10240)
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->columnSpanFull(),
            ])
            ->collapsible();

        $components[] = Section::make('Собственные данные предложения (необязательно)')
            ->description('Пустое описание наследуется от товара. Здесь задавайте только отличающиеся характеристики; удаление строки возвращает наследование.')
            ->schema([
                \Filament\Forms\Components\RichEditor::make('description')->label('Своё описание'),
                DecimalProductInput::make('length')->label('Длина (см)'),
                DecimalProductInput::make('width')->label('Ширина (см)'),
                DecimalProductInput::make('height')->label('Высота (см)'),
                DecimalProductInput::make('weight')->label('Вес (кг)'),
                Repeater::make('offer_attributes')->label('Свои характеристики')->defaultItems(0)->schema([
                    Select::make('attribute_id')->label('Характеристика')->required()->searchable()->live()
                        ->options(fn () => ProductAttributeFormLookup::current()->options(
                            'offer:'.$parentProduct->getKey(),
                            fn () => \App\Models\Product\Attribute::whereIn('id', app(\App\Services\Product\OfferAttributeOverrides::class)->ids($parentProduct))
                                ->orderBy('sort_order')->pluck('name', 'id'),
                        ))
                        ->afterStateUpdated(function (Select $component, Set $set): void {
                            $set('attribute_value_id', null);
                            $set('custom_value', null);
                            $component->getContainer()->getParentComponent()?->partiallyRender();
                        }),
                    AttributeValueSelect::make('attribute_value_id')->label('Значение')
                        ->withLazyValues()
                        ->multiple(fn (Field $component, Get $get) => (bool) ProductAttributeFormLookup::current()
                            ->attribute($component, $get->integer('attribute_id', isNullable: true))?->is_multiple)
                        ->searchable()->live()
                        ->withQuickCreate()
                        ->afterStateUpdated(function (Select $component, $state, Set $set): void {
                            if (filled($state)) {
                                $set('custom_value', null);
                            }

                            $component->getContainer()->getParentComponent()?->partiallyRender();
                        }),
                    TextInput::make('custom_value')->label('Своё значение')->maxLength(1000)
                        ->visible(fn (Field $component, Get $get) => (bool) ProductAttributeFormLookup::current()
                            ->attribute($component, $get->integer('attribute_id', isNullable: true))?->allow_custom_value)
                        ->live()
                        ->partiallyRenderComponentsAfterStateUpdated(['attribute_value_id'])
                        ->afterStateUpdated(function ($state, Set $set): void {
                            if (filled($state)) {
                                $set('attribute_value_id', null);
                            }
                        }),
                ])->columns(3)->addActionLabel('Добавить отличие'),
            ])->collapsible()->collapsed();

        return $schema
            ->components($components)
            ->columns(1);
    }

    private static function normalizeExternalId(?string $state): ?string
    {
        $code = trim((string) $state);

        return $code === '' ? null : $code;
    }

    public static function createOffer(Product $parentProduct, array $data, ?string $formPath, ?array $defaultPrice = null): Product
    {
        $data['is_variable'] = false;
        $data['parent_product_id'] = $parentProduct->id;
        $data = \App\Services\Product\ManualBasePrice::createData($data, $parentProduct, $defaultPrice);

        $formDataForSync = $data;
        $overrides = $data['offer_attributes'] ?? [];
        unset($data['offer_attributes']);
        SyncVariantVariationAttributesAction::stripVariationFormKeys($data);

        $variant = self::saveWithExternalIdValidation(fn (): Product => Product::create($data), $formPath);

        app(SyncVariantVariationAttributesAction::class)->execute($variant, $formDataForSync, $parentProduct);
        app(\App\Services\Product\OfferAttributeOverrides::class)->save($variant, $parentProduct, $overrides);

        if (!$parentProduct->is_variable) {
            $parentProduct->update(['is_variable' => true]);
        }

        $parentProduct->flushCache();

        return $variant;
    }

    private static function saveWithExternalIdValidation(\Closure $save, ?string $path): Product
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException $exception) {
            $message = $exception->getPrevious()?->getMessage() ?? '';
            if (! str_contains($message, 'products_external_id_unique')
                && ! str_contains($message, 'UNIQUE constraint failed: products.external_id')) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                filled($path) ? $path.'.external_id' : 'external_id' => self::EXTERNAL_ID_TAKEN,
            ]);
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['colorRows.element', 'colorRows.solution']))
            ->columns([
                ImageColumn::make('admin_image')
                    ->label('Фото')
                    ->state(fn (Product $record): ?string => $record->main_image_url)
                    ->square()
                    ->size(52),

                TextColumn::make('name')
                    ->label('Название торгового предложения')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->width('32rem')
                    ->wrap()
                    ->lineClamp(2)
                    ->description(fn(Product $record): string => 'Торговое предложение')
                    ->action(fn (Product $record, RelationManager $livewire) => $livewire->mountTableAction('edit', $record->getKey()))
                    ->tooltip(fn (Product $record): string => $record->name),

                TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable(['sku', 'external_id'])
                    ->sortable(),

                TextColumn::make('variation_params')
                    ->label('Параметры')
                    ->html()
                    ->state(function (Product $record) {
                        $record->load('variantAttributes');
                        $valueIds = $record->variantAttributes->pluck('pivot.attribute_value_id')->filter()->unique()->values();
                        $attributeValues = $valueIds->isNotEmpty()
                            ? \App\Models\Product\AttributeValue::whereIn('id', $valueIds)->get()->keyBy('id')
                            : collect();
                        $parts = $record->variantAttributes->map(function ($attr) use ($attributeValues) {
                            $pivot = $attr->pivot;
                            $val = $pivot->custom_value !== null && $pivot->custom_value !== ''
                                ? $pivot->custom_value
                                : ($attributeValues->get($pivot->attribute_value_id)?->value ?? '—');
                            return e($attr->name) . ': ' . e($val);
                        });
                        return $parts->implode('<br>') ?: '—';
                    }),

                TextColumn::make('colors_display')
                    ->label('Цвета')
                    ->state(fn (Product $record): array => $record->colorRows->map(
                        fn ($row) => ($row->element?->name ?? 'Цвет') . ': ' . $row->solution->name
                    )->all())
                    ->listWithLineBreaks()
                    ->placeholder('—'),

                TextColumn::make('price')
                    ->label('Цена')
                    ->money('RUB')
                    ->sortable(),

                TextColumn::make('stock')
                    ->label(fn (): string => ProductStockSettings::getInstance()->warehouse_accounting_enabled
                        ? 'Остаток (склады)'
                        : 'Остаток')
                    ->numeric()
                    ->sortable(fn (): bool => ! $this->getOwnerRecord()->is_sellable_bundle)
                    ->state(function (Product $record, RelationManager $livewire): int {
                        $bundle = self::bundleStockProjection($record, $livewire);
                        if ($bundle !== null) { return $bundle['total']; }
                        if (! ProductStockSettings::getInstance()->warehouse_accounting_enabled) {
                            return (int) ($record->getAttributes()['stock'] ?? 0);
                        }

                        $resolved = app(WarehouseStockResolver::class)->resolveForProduct($record, null);

                        return (int) round($resolved ?? 0);
                    }),

                TextColumn::make('warehouse_kit_stock')
                    ->label('Остатки по складам')->html()
                    ->visible(fn (): bool => (bool) $this->getOwnerRecord()->is_sellable_bundle)
                    ->state(fn (Product $record, RelationManager $livewire): string => app(\App\Services\Product\AdminBundleStockDisplay::class)->warehouseHtml(self::bundleStockProjection($record, $livewire) ?? ['configured' => false, 'warehouses' => []]))
                    ->tooltip('Свободные комплекты из физических составляющих'),

                TextColumn::make('state')
                    ->label('Статус')
                    ->badge()
                    ->color(fn(string $state): string => match ($state) {
                        ProductState::ACTIVE => 'success',
                        ProductState::DRAFT => 'gray',
                        ProductState::INACTIVE => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn(string $state): string => match ($state) {
                        ProductState::ACTIVE => 'Активен',
                        ProductState::DRAFT => 'Черновик',
                        ProductState::INACTIVE => 'Неактивен',
                        default => $state,
                    }),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Action::make('attachExisting')
                    ->label('Привязать товар')
                    ->authorize(fn (): bool => ProductResource::canEdit($this->getOwnerRecord()))
                    ->databaseTransaction()
                    ->beforeFormFilled(fn () => $this->rememberAggregate('attachExisting'))
                    ->beforeFormValidated(fn () => $this->guardAggregate('attachExisting', 'items'))
                    ->icon('heroicon-o-link')
                    ->color('gray')
                    ->visible(fn(): bool => $this->getOwnerRecord()->isVariable())
                    ->modalHeading('Привязать существующие товары')
                    ->modalDescription('Товары станут торговыми предложениями этой карточки, к ней добавятся их категории.')
                    ->modalSubmitActionLabel('Привязать')
                    ->form([
                        Repeater::make('items')
                            ->label('Товары')
                            ->schema([
                                Select::make('product_id')
                                    ->label('Товар')
                                    ->searchable()
                                    ->required()
                                    ->live()
                                    ->getSearchResultsUsing(fn(string $search): array => Product::query()
                                        ->whereNull('parent_product_id')
                                        ->whereDoesntHave('variants')
                                        ->where('id', '!=', $this->getOwnerRecord()->getKey())
                                        ->where(fn($query) => $query->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"))
                                        ->limit(50)
                                        ->get()
                                        ->mapWithKeys(fn(Product $product) => [$product->id => $product->name . ' (SKU: ' . $product->sku . ')'])
                                        ->all())
                                    ->getOptionLabelUsing(fn($value): ?string => ($product = Product::find($value)) ? $product->name . ' (SKU: ' . $product->sku . ')' : null)
                                    ->afterStateUpdated(function ($state, Set $set): void {
                                        $product = $state ? Product::find($state) : null;
                                        $set('variant_label', $product
                                            ? app(BuildMergedProductDraftAction::class)->suggestLabelForParent($this->getOwnerRecord(), $product)
                                            : null);
                                    }),
                                TextInput::make('variant_label')
                                    ->label('Название вариации')
                                    ->required()
                                    ->maxLength(255),
                            ])
                            ->columns(2)
                            ->minItems(1)
                            ->defaultItems(1)
                            ->addActionLabel('Ещё товар')
                            ->reorderable(false)
                            ->live(),
                        Placeholder::make('new_categories')
                            ->hiddenLabel()
                            ->visible(fn(Get $get): bool => self::newCategoryNamesForItems($this->getOwnerRecord(), $get('items')) !== [])
                            ->content(fn(Get $get): HtmlString => new HtmlString(
                                '<div style="border:1px solid var(--warning-300);background:var(--warning-50);color:var(--warning-800);border-radius:.5rem;padding:.75rem;font-size:.875rem">'
                                . 'К карточке будут добавлены категории: ' . e(implode(', ', self::newCategoryNamesForItems($this->getOwnerRecord(), $get('items')))) . '.</div>'
                            )),
                    ])
                    ->action(function (array $data): void {
                        $labels = collect($data['items'] ?? [])
                            ->filter(fn(array $item) => ! empty($item['product_id']))
                            ->mapWithKeys(fn(array $item) => [(int) $item['product_id'] => (string) ($item['variant_label'] ?? '')])
                            ->all();

                        try {
                            $result = app(AttachProductsToVariableProductAction::class)->execute($this->getOwnerRecord(), $labels);
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Не удалось привязать')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        $this->auditAggregate('attachExisting');
                        $body = 'Привязано товаров: ' . count($labels) . '.';
                        if ($result['added_category_names'] !== []) {
                            $body .= ' К карточке добавлены категории: ' . implode(', ', $result['added_category_names']) . '.';
                        }

                        $notification = Notification::make()->title('Товары привязаны')->body($body);
                        $result['added_category_names'] !== [] ? $notification->warning() : $notification->success();
                        $notification->send();

                        // Категории и цена карточки изменились — перезагружаем форму
                        $this->redirect(ProductResource::getUrl('edit', ['record' => $this->getOwnerRecord()]));
                    }),
                CreateAction::make()
                    ->label('Добавить торговое предложение')
                    ->databaseTransaction()
                    ->beforeFormFilled(fn () => $this->rememberAggregate('create'))
                    ->beforeFormValidated(fn () => $this->guardAggregate('create', 'name'))
                    ->after(function (): void {
                        $this->auditAggregate('create');
                        $this->rememberAggregate('create');
                    })
                    ->modalHeading('Добавить торговое предложение')
                    ->icon('heroicon-o-plus')
                    ->mutateFormDataUsing(function (array $data): array {
                        $parentProduct = $this->getOwnerRecord();

                        // ВАЖНО: Проверяем, что родительский товар не является вариацией
                        if ($parentProduct->isVariant()) {
                            Notification::make()
                                ->title('Ошибка')
                                ->body('Нельзя создавать торговые предложения для торговых предложений. Торговые предложения могут быть только у основного товара.')
                                ->danger()
                                ->send();
                            throw new \Exception('Нельзя создавать торговые предложения для торговых предложений');
                        }

                        $data['parent_product_id'] = $parentProduct->id;
                        $data['is_variable'] = false; // Торговые предложения не вариативные
                        if ($parentProduct->is_sellable_bundle) {
                            $data['price'] = 0;
                            $data['stock'] = 0;
                            $data['backorder'] = false;
                            $data['external_id'] = null;
                        }

                        // Shared data is inherited at read time, not snapshotted into the offer.

                        return $data;
                    })
                    ->using(function (array $data, RelationManager $livewire): Product {
                        return \Illuminate\Support\Facades\DB::transaction(function () use ($data, $livewire): Product {
                            $parentProduct = $livewire->getOwnerRecord();

                            if ($parentProduct->isVariant()) {
                                throw new \Exception('Нельзя создавать торговые предложения для торговых предложений');
                            }

                            return self::createOffer($parentProduct, $data, $this->getMountedActionSchema()?->getStatePath(), $this->openedAggregatePrices['create'] ?? null);
                        });
                    }),
            ])
            ->actions([
                Action::make('viewOnSite')
                    ->label('Просмотр на сайте')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Product $record): string => $record->siteUrl())
                    ->openUrlInNewTab(),
                Action::make('editKitComposition')
                    ->label('Состав комплекта')
                    ->authorize(fn (Product $record): bool => ProductResource::canEdit($this->getOwnerRecord()) && ProductResource::canEdit($record))
                    ->databaseTransaction()
                    ->beforeFormFilled(fn (Product $record) => $this->rememberAggregate('editKitComposition', $record))
                    ->beforeFormValidated(fn (Product $record) => $this->guardAggregate('editKitComposition', 'bundle_price', $record))
                    ->afterFormFilled(fn (Product $record) => app(\App\Services\Audit\ActivityAudit::class)->staffRecordOpened($record, true))
                    ->after(fn (Product $record) => $this->auditAggregate('editKitComposition', $record))
                    ->icon('heroicon-o-cube')
                    ->color('info')
                    ->visible(fn (): bool => $this->getOwnerRecord()->sellableBundleGroups()->exists())
                    ->modalHeading(fn (Product $record): string => 'Комплект: '.$record->name)
                    ->modalDescription('Каждая группа — ровно один конкретный SKU. Это предложение комплекта не резервируется и не уходит в 1С как отдельная номенклатура.')
                    ->form(function (Product $record): array {
                        $root = $this->getOwnerRecord();
                        $controls = [\App\Filament\Forms\BundlePriceField::make()];
                        foreach ($root->sellableBundleGroups as $group) {
                            $controls[] = Section::make($group->name)
                                ->schema([
                                    Select::make('sku_'.$group->id)
                                        ->label('Торговое предложение / SKU')
                                        ->searchable()
                                        ->required()
                                        ->options(fn (): array => self::kitSkuOptions($group, $root))
                                        ->preload()
                                        ->getSearchResultsUsing(fn (string $search): array => self::kitSkuOptions($group, $root, $search))
                                        ->getOptionLabelUsing(fn ($value): ?string => ($sku = Product::find($value))
                                            ? $sku->name.' ('.$sku->sku.')' : null),
                                    TextInput::make('qty_'.$group->id)
                                        ->label('Количество')
                                        ->integer()->minValue(1)->maxValue(1000)->required(),
                                ])->columns(2);
                        }
                        return $controls;
                    })
                    ->fillForm(function (Product $record): array {
                        $values = ['bundle_price' => $record->bundle_price];
                        $components = $record->sellableBundleComponents()->get();
                        foreach ($this->getOwnerRecord()->sellableBundleGroups as $group) {
                            $component = $components->first(fn (Product $sku): bool => (int) ($sku->parent_product_id ?: $sku->id) === (int) $group->id);
                            $values['sku_'.$group->id] = $component?->id;
                            $values['qty_'.$group->id] = (int) ($component?->pivot?->quantity ?? 1);
                        }
                        return $values;
                    })
                    ->action(function (Product $record, array $data): void {
                        $rows = [];
                        foreach ($this->getOwnerRecord()->sellableBundleGroups as $group) {
                            $rows[] = [
                                'group_id' => (int) $group->id,
                                'product_id' => $data['sku_'.$group->id] ?? null,
                                'quantity' => $data['qty_'.$group->id] ?? null,
                            ];
                        }
                        \Illuminate\Support\Facades\DB::transaction(function () use ($record, $rows, $data): void {
                            $record->forceFill(['bundle_price' => $data['bundle_price'] ?? null])->save();
                            app(\App\Services\Product\SellableBundle::class)->saveOfferComposition($record, $rows);
                        });
                        Notification::make()->title('Состав предложения сохранён')->success()->send();
                    }),
                EditAction::make()
                    ->label('Изменить')
                    ->databaseTransaction()
                    ->beforeFormFilled(fn (Product $record) => $this->rememberAggregate('edit', $record))
                    ->beforeFormValidated(fn (Product $record) => $this->guardAggregate('edit', 'name', $record))
                    ->after(fn (Product $record) => $this->auditAggregate('edit', $record))
                    ->afterFormFilled(fn (Product $record) => app(\App\Services\Audit\ActivityAudit::class)->staffRecordOpened($record, true))
                    ->modalHeading('Редактирование торгового предложения')
                    ->modalDescription('Здесь задаются цена, фото и параметры конкретного предложения. Общие характеристики для всех предложений задавайте в родительской карточке товара.')
                    ->fillForm(function (Product $record): array {
                        $data = $record->toArray();
                        $data['description'] = app(\App\Services\Product\ProductDescriptionHtml::class)->forEditor((string) $record->description);
                        $parent = $record->parentProduct;
                        if (!$parent) {
                            return $data;
                        }
                        $record->load('variantAttributes');

                        // Группируем атрибуты по ID (один атрибут — несколько значений)
                        $data['offer_attributes'] = app(\App\Services\Product\OfferAttributeOverrides::class)->formData($record, $parent);
                        $grouped = $record->variantAttributes->groupBy('id');
                        $formAttrs = app(GetVariationAttributesForProductAction::class)->execute($parent, loadValues: false);

                        foreach ($formAttrs as $attr) {
                            $items = $grouped->get($attr->id);
                            if (!$items || $items->isEmpty()) {
                                continue;
                            }

                            // Проверяем кастомные значения
                            $customValues = $items->filter(function ($item) {
                                return $item->pivot->custom_value !== null && $item->pivot->custom_value !== '';
                            });

                            if ($customValues->isNotEmpty()) {
                                $data['variation_custom_' . $attr->id] = $customValues->first()->pivot->custom_value;
                            }
                            if ($items->isNotEmpty()) {
                                // Собираем все ID значений в массив
                                $valueIds = $items
                                    ->pluck('pivot.attribute_value_id')
                                    ->filter()
                                    ->values()
                                    ->toArray();

                                if (!empty($valueIds)) {
                                    $data['variation_attr_' . $attr->id] = $attr->is_multiple
                                        ? $valueIds
                                        : $valueIds[0];
                                }
                            }
                        }

                        return $data;
                    })
                    ->using(function (array $data, Product $record): Product {
                        return \Illuminate\Support\Facades\DB::transaction(function () use ($data, $record): Product {
                            $parent = $record->parentProduct;
                            if ($parent) {
                                if (array_key_exists('offer_attributes', $data)) {
                                    app(\App\Services\Product\OfferAttributeOverrides::class)->save($record, $parent, $data['offer_attributes']);
                                }
                                app(SyncVariantVariationAttributesAction::class)->execute($record, $data, $parent);
                            }
                            unset($data['offer_attributes']);
                            SyncVariantVariationAttributesAction::stripVariationFormKeys($data);
                            $fresh = Product::lockForUpdate()->findOrFail($record->id);
                            $path = $this->getMountedActionSchema()?->getStatePath();
                            $data = \App\Services\Product\ManualBasePrice::updateData($fresh, $data,
                                $this->openedAggregatePrices['edit'] ?? [], filled($path) ? $path.'.price' : 'price');
                            $record->setRawAttributes($fresh->getRawOriginal(), true);
                            self::saveWithExternalIdValidation(function () use ($record, $data): Product {
                                $record->update($data);

                                return $record;
                            }, $this->getMountedActionSchema()?->getStatePath());
                            if ($parent) {
                                $parent->flushCache();
                            }
                            return $record;
                        });
                    }),
                Action::make('useOneCPrice')
                    ->label('Брать цену из 1С')
                    ->visible(fn (Product $record): bool => $record->onec_price_locked && \App\Services\Product\ManualBasePrice::linked($record))
                    ->authorize(fn (Product $record): bool => ProductResource::canEdit($this->getOwnerRecord()) && ProductResource::canEdit($record))
                    ->requiresConfirmation()
                    ->modalDescription('Снять ручную защиту? Текущая цена не меняется сейчас; она будет обновляться при следующей синхронизации 1С.')
                    ->mountUsing(fn (Product $record) => $this->rememberAggregate('useOneCPrice', $record))
                    ->action(function (Product $record): void {
                        \App\Services\Product\ManualBasePrice::release($record, $this->openedAggregatePrices['useOneCPrice'] ?? []);
                        Notification::make()->title('Автоматическое обновление цены разрешено')->success()->send();
                    }),
                Action::make('detach')
                    ->label('Отвязать')
                    ->authorize(fn (Product $record): bool => ProductResource::canEdit($this->getOwnerRecord()) && ProductResource::canEdit($record))
                    ->databaseTransaction()
                    ->mountUsing(fn (Product $record) => $this->rememberAggregate('detach', $record))
                    ->before(fn (Product $record) => $this->guardAggregate('detach', 'record', $record))
                    ->icon('heroicon-o-link-slash')
                    ->color(fn(Product $record): string => DetachVariantFromParentAction::blockReason($record) !== null ? 'gray' : 'warning')
                    ->disabled(fn(Product $record): bool => DetachVariantFromParentAction::blockReason($record) !== null)
                    ->tooltip(fn(Product $record): ?string => DetachVariantFromParentAction::blockReason($record))
                    ->requiresConfirmation()
                    ->modalHeading('Отвязать торговое предложение?')
                    ->modalDescription(fn(Product $record): string => $this->getOwnerRecord()->variants()->count() > 1
                        ? 'Товар снова станет самостоятельным и появится в каталоге.'
                        : 'Это последнее торговое предложение: товар станет самостоятельным, а общая карточка — неактивной. В неё можно снова привязать товары.')
                    ->modalSubmitActionLabel('Отвязать')
                    ->action(function (Product $record): void {
                        try {
                            app(DetachVariantFromParentAction::class)->execute($record);
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Не удалось отвязать')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        $owner = $this->getOwnerRecord()->refresh();
                        $audit = app(\App\Services\Audit\ActivityAudit::class);
                        $audit->staffProductAggregateChanged($owner, ['variants']);
                        $audit->staffProductAggregateChanged($record, ['variants']);
                        Notification::make()
                            ->title('Торговое предложение отвязано')
                            ->body($owner->variants()->exists()
                                ? "«{$record->name}» теперь самостоятельный товар."
                                : "«{$record->name}» теперь самостоятельный товар. Вариантов не осталось — общая карточка переведена в «Неактивен».")
                            ->success()
                            ->send();

                        // Форма держит статус и цену до отвязки — перезагружаем, чтобы «Сохранить» записал актуальные
                        $this->redirect(ProductResource::getUrl('edit', ['record' => $owner]));
                    }),
                DeleteAction::make()
                    ->databaseTransaction()
                    ->mountUsing(fn (Product $record) => $this->rememberAggregate('delete', $record))
                    ->before(fn (Product $record) => $this->guardAggregate('delete', 'record', $record))
                    ->after(function (Product $record) {
                        $parentProduct = $record->parentProduct;
                        if ($parentProduct) {
                            // Если это была последняя вариация, отключаем is_variable
                            $variantsCount = $parentProduct->variants()->count();
                            if ($variantsCount === 0) {
                                $parentProduct->update(['is_variable' => false]);
                            }
                            // Сбрасываем кэш родителя после удаления вариации
                            $parentProduct->flushCache();
                        }
                    }),
            ])
            ->bulkActions([
                \Filament\Actions\BulkActionGroup::make([
                    \Filament\Actions\DeleteBulkAction::make()
                        ->databaseTransaction()
                        ->before(function ($records, \Filament\Actions\DeleteBulkAction $action): void {
                            $root = Product::query()->lockForUpdate()->findOrFail($this->getOwnerRecord()->id);
                            \Illuminate\Support\Facades\Gate::authorize('update', $root);
                            $current = Product::query()->whereIn('id', $records->modelKeys())->where('parent_product_id', $root->id)
                                ->orderBy('id')->lockForUpdate()->get(['id']);
                            if ($current->count() !== $records->count()) {
                                Notification::make()->title('Состав предложений изменился. Обновите список.')->warning()->send();
                                $action->halt(shouldRollBackDatabaseTransaction: true);
                            }
                        })
                        ->after(function ($records) {
                            // Проверяем родительские товары после массового удаления и сбрасываем их кэш
                            $parentIds = $records->pluck('parent_product_id')->unique()->filter();
                            foreach ($parentIds as $parentId) {
                                $parent = Product::find($parentId);
                                if ($parent) {
                                    $variantsCount = $parent->variants()->count();
                                    if ($variantsCount === 0 && $parent->is_variable) {
                                        $parent->update(['is_variable' => false]);
                                    }
                                    $parent->flushCache();
                                }
                            }
                        }),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * @param  array<int|string, array<string, mixed>>|null  $items
     * @return list<string>
     */
    protected static function newCategoryNamesForItems(Product $owner, ?array $items): array
    {
        $ids = collect($items ?? [])->pluck('product_id')->filter()->map(fn($id) => (int) $id)->unique()->all();
        if ($ids === []) {
            return [];
        }

        $products = Product::query()->whereIn('id', $ids)->with('taxons')->get();

        return app(AttachProductsToVariableProductAction::class)->newCategoryNames($owner, $products);
    }
    private static function bundleStockProjection(Product $record, RelationManager $livewire): ?array
    {
        $records = $livewire->getTableRecords();
        $page = method_exists($records, 'getCollection') ? $records->getCollection() : $records;
        return app(\App\Services\Product\AdminBundleStockDisplay::class)->forRecord($record, $page)['bundle'];
    }

    private static function kitSkuOptions(Product $group, Product $root, string $search = ''): array
    {
        return Product::active()->with('parentProduct')->withExists('sellableBundleComponents')
            ->where(fn ($query) => $query->where('parent_product_id', $group->id)->orWhere('id', $group->id))
            ->when($search !== '', fn ($query) => $query->where(fn ($filter) =>
                $filter->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%')))
            ->orderBy('name')->orderBy('id')->limit(50)->get()
            ->filter(fn (Product $sku) => app(\App\Services\Product\SellableBundle::class)->componentIsSellable($sku, $root, (bool) $sku->sellable_bundle_components_exists))
            ->mapWithKeys(fn (Product $sku): array => [$sku->id => $sku->name.' ('.$sku->sku.')'])->all();
    }
}
