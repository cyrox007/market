<?php

namespace App\Filament\Resources\PrivatePriceLinks;

use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Services\Pricing\PricingEngine;
use App\Services\Pricing\PrivateOfferAccess;
use App\Services\Product\SellableBundle;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class PrivatePriceLinkResource extends Resource
{
    protected static ?string $model = PrivatePriceLink::class;
    protected static ?string $navigationLabel = 'Цены по закрытым ссылкам';
    protected static ?string $modelLabel = 'закрытая цена';
    protected static ?string $pluralModelLabel = 'Цены по закрытым ссылкам';
    protected static string|\UnitEnum|null $navigationGroup = 'Продажи';

    protected static ?int $navigationSort = 20;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('update private_price_links');
    }
    public static function canCreate(): bool { return static::canViewAny(); }
    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool { return static::canViewAny(); }
    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasRole('super_admin')
            || ($user->hasRole('manager') && $user->can('update private_price_links')));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.forms.private-price-share-link')
                ->visible(fn (?PrivatePriceLink $record): bool => $record !== null)
                ->viewData(fn (?PrivatePriceLink $record): array => ['shareUrl' => $record?->shareUrl()])
                ->columnSpanFull(),
            TextInput::make('name')->label('Название объявления')->required()->maxLength(255),
            Select::make('is_prepared')->label('Тип ссылки')->options([0=>'Один товар — карточка товара',1=>'Готовое предложение — оформление заказа'])
                ->default(0)->required()->live()->disabled(fn(string $operation):bool=>$operation==='edit')
                ->dehydrated(fn(string $operation):bool=>$operation==='create'),
            Select::make('product_id')->label('Товар / торговое предложение')->relationship('product', 'name',
                modifyQueryUsing: fn (\Illuminate\Database\Eloquent\Builder $query) => $query->where('state', 'active')
                    ->where(fn ($query) => $query->whereNull('is_variable')->orWhere('is_variable', false))
                    ->with(['media', 'parentProduct']))
                ->searchable(['name', 'sku', 'external_id'])
                ->searchPrompt('Введите название, SKU или код 1С')
                ->searchingMessage('Ищем товары…')
                ->allowHtml()
                ->getOptionLabelFromRecordUsing(fn (Product $record): string => view(
                    'filament.forms.private-price-product-option',
                    ['product' => $record],
                )->render())
                ->belowContent(fn () => view('filament.forms.private-price-product-loading'))
                ->live()
                ->afterStateUpdated(function ($state, Set $set, string $operation): void {
                    if ($operation !== 'create') {
                        return;
                    }

                    $preview = static::pricePreview($state);
                    $set('price', $preview['default']);
                })
                ->required()->visible(fn(Get $get):bool=>!$get('is_prepared')),
            TextInput::make('price')->label('Цена товара по ссылке, ₽')->numeric()->minValue(0.01)->required()->prefix('₽')
                ->helperText('Укажите стоимость товара или всего комплекта без учёта доставки, подъёма и сборки. Дополнительные услуги рассчитываются отдельно при оформлении заказа. При действующей ссылке указанная цена окончательная, даже если обычная цена ниже.')
                ->live(debounce: 400)->visible(fn(Get $get):bool=>!$get('is_prepared')),
            View::make('filament.forms.private-price-preview')
                ->visible(fn (Get $get): bool => !$get('is_prepared') && filled($get('product_id')))
                ->viewData(fn (Get $get): array => static::priceSummary($get('product_id'), $get('price')))
                ->columnSpanFull(),
            \Filament\Forms\Components\Repeater::make('offer_items')->label('Состав персонального предложения')
                ->schema([
                    Select::make('product_id')->label('Товар / торговое предложение')->searchable()->allowHtml()->required()->live()
                        ->searchPrompt('Введите название, SKU или код 1С')->searchingMessage('Ищем товары…')
                        ->getSearchResultsUsing(fn(string $search):array=>Product::query()->where('state','active')
                            ->where(fn($q)=>$q->whereNull('is_variable')->orWhere('is_variable',false))->search($search)
                            ->with(['media','parentProduct'])->limit(50)->get()->mapWithKeys(fn(Product $product)=>[$product->id=>static::productOption($product)])->all())
                        ->getOptionLabelUsing(fn($value):?string=>($product=Product::with(['media','parentProduct'])->find($value))?static::productOption($product):null)
                        ->options(fn(Get $get):array=>($product=Product::with(['media','parentProduct'])->find($get('product_id')))?[$product->id=>static::productOption($product)]:[])
                        ->afterStateUpdated(fn($state,Set $set)=>$set('price',static::pricePreview($state)['default']))
                        ->distinct()->columnSpanFull(),
                    TextInput::make('price')->label('Цена за единицу, ₽')->numeric()->minValue(0.01)->required()->prefix('₽')->live(debounce:400),
                    TextInput::make('quantity')->label('Количество')->integer()->minValue(1)->maxValue(1000)->default(1)->required()->live(debounce:400),
                    View::make('filament.forms.private-price-preview')->visible(fn(Get $get):bool=>filled($get('product_id')))
                        ->viewData(fn(Get $get):array=>static::priceSummary($get('product_id'),$get('price')))->columnSpanFull(),
                ])->columns(2)->defaultItems(1)->minItems(1)->maxItems(30)->addActionLabel('Добавить товар')->columnSpanFull()->collapsible()
                ->itemLabel(fn(array $state):?string=>($product=Product::find($state['product_id']??null))?$product->name.' · SKU '.$product->sku:null)
                ->visible(fn(Get $get):bool=>(bool)$get('is_prepared'))
                ->helperText('Цена за единицу товара или всего комплекта. Покупатель не может изменить состав, количество или персональную цену. Доставка и услуги отдельно.'),
            View::make('filament.forms.prepared-offer-total')->visible(fn(Get $get):bool=>(bool)$get('is_prepared'))
                ->viewData(fn(Get $get):array=>['rows'=>$get('offer_items')??[]])->columnSpanFull(),
            Toggle::make('is_active')->label(fn (Get $get): string => $get('is_active') ? 'Ссылка активна' : 'Ссылка отключена')
                ->default(true)->live(),
            DateTimePicker::make('starts_at')->label('Начало действия')->default(fn () => now()),
            DateTimePicker::make('expires_at')->label('Окончание действия')->default(now()->addDays(7))->required()->after('starts_at'),
        ])->columns(2);
    }

    private static function productOption(Product $product): string
    {
        return view('filament.forms.private-price-product-option',['product'=>$product])->render();
    }

    /** A read-only guest quote with no region or closed-price grant. Never use a manager's own price. */
    private static function pricePreview(mixed $productId): array
    {
        $preview = ['isBundle' => false, 'ordinary' => null, 'components' => [], 'default' => null];
        $id = filter_var($productId, FILTER_VALIDATE_INT);
        $product = $id > 0 ? Product::query()->with('parentProduct')->find($id) : null;
        if (! $product || $product->isVariable()) {
            return $preview;
        }
        $root = $product->parentProduct ?? $product;
        $preview['isBundle'] = (bool) $root->is_sellable_bundle;
        if ($product->getRawOriginal('state') !== Product::ACTIVE || $root->getRawOriginal('state') !== Product::ACTIVE) {
            return $preview;
        }

        $attributes = request()->attributes;
        $hadCustomer = $attributes->has('pricing_customer');
        $customer = $attributes->get('pricing_customer');
        $attributes->set('pricing_customer', null);
        try {
            return app(PrivateOfferAccess::class)->withoutGrants(function () use ($product, $root, $preview): array {
                if ($preview['isBundle']) {
                    $quote = app(SellableBundle::class)->quote((int) $root->id, (int) $product->id);

                    return [...$preview, 'ordinary' => $quote['subtotal'], 'components' => $quote['components'],
                        'default' => $quote['subtotal']];
                }
                $quote = app(PricingEngine::class)->explain($product, null, null, true);

                // Keep the existing catalogue-price autofill for single SKU creation.
                return [...$preview, 'ordinary' => $quote['price'], 'default' => $product->getRawOriginal('price')];
            });
        } catch (ValidationException | ModelNotFoundException) {
            // An incomplete/inactive kit has no trustworthy aggregate price to display or prefill.
            return $preview;
        } finally {
            if ($hadCustomer) {
                $attributes->set('pricing_customer', $customer);
            } else {
                $attributes->remove('pricing_customer');
            }
        }
    }

    private static function priceSummary(mixed $productId, mixed $price): array
    {
        $preview = static::pricePreview($productId);
        $ordinary = static::kopecks($preview['ordinary']);
        $entered = static::kopecks($price);
        if ($entered === 0) {
            $entered = null; // A closed-link price must be positive.
        }
        $difference = $ordinary !== null && $entered !== null ? $entered - $ordinary : null;

        return [...$preview, 'ordinary' => $ordinary, 'entered' => $entered, 'difference' => $difference,
            'aboveOrdinary' => $difference !== null && $difference > 0];
    }

    private static function kopecks(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }
        $value = (float) $value;

        return is_finite($value) && $value >= 0 && $value <= 999999999999.99
            ? (int) round($value * 100) : null;
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()->with(['product','items']);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            \Filament\Tables\Columns\TextColumn::make('name')->label('Объявление')->searchable(),
            \Filament\Tables\Columns\TextColumn::make('product.sku')->label('Состав')->getStateUsing(fn(PrivatePriceLink $record)=>$record->is_prepared?$record->items->count().' поз.':$record->product?->sku),
            \Filament\Tables\Columns\TextColumn::make('price')->label('Цена')->getStateUsing(fn(PrivatePriceLink $record)=>$record->is_prepared?$record->items->sum(fn($line)=>(float)$line->price*$line->quantity):$record->price)->money('RUB'),
            \Filament\Tables\Columns\IconColumn::make('is_active')->label('Активна')->boolean(),
            \Filament\Tables\Columns\TextColumn::make('expires_at')->label('До')->dateTime(),
        ])->recordActions([
            EditAction::make(),
            DeleteAction::make()
                ->authorize(fn (PrivatePriceLink $record): bool => static::canDelete($record))
                ->modalDescription('Предложение будет удалено. Доступ по ссылке прекратится.'),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListPrivatePriceLinks::route('/'), 'create' => Pages\CreatePrivatePriceLink::route('/create'),
            'edit' => Pages\EditPrivatePriceLink::route('/{record}/edit')];
    }
}
