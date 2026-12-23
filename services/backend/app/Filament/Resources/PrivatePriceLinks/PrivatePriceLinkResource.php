<?php

namespace App\Filament\Resources\PrivatePriceLinks;

use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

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
    public static function canView(\Illuminate\Database\Eloquent\Model $record): bool { return static::canViewAny(); }
    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasRole('super_admin')
            || ($user->hasRole('manager') && $user->can('update private_price_links')));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            \Filament\Infolists\Components\TextEntry::make('share_url')->label('Ссылка для объявления')
                ->state(fn (?PrivatePriceLink $record) => $record?->shareUrl() ?? 'После создания ссылка появится здесь. Для старой записи нажмите «Выпустить новую ссылку».')
                ->copyable(fn (?PrivatePriceLink $record) => filled($record?->shareUrl()))->columnSpanFull(),
            TextInput::make('name')->label('Название объявления')->required()->maxLength(255),
            Select::make('product_id')->label('Товар / торговое предложение')->relationship('product', 'name',
                modifyQueryUsing: fn (\Illuminate\Database\Eloquent\Builder $query) => $query->where('state', 'active')
                    ->where(fn ($query) => $query->whereNull('is_variable')->orWhere('is_variable', false))
                    ->with('media'))
                ->searchable(['name', 'sku', 'external_id'])
                ->searchPrompt('Введите название, SKU или код 1С')
                ->searchingMessage('Ищем товары…')
                ->allowHtml()
                ->getOptionLabelFromRecordUsing(fn (Product $record): string => view(
                    'filament.forms.private-price-product-option',
                    ['product' => $record],
                )->render())
                ->belowContent(fn () => view('filament.forms.private-price-product-loading'))
                ->required(),
            TextInput::make('price')->label('Цена по ссылке')->numeric()->minValue(0.01)->required()->prefix('₽'),
            Toggle::make('is_active')->label('Ссылка активна')->default(true),
            DateTimePicker::make('starts_at')->label('Начало действия'),
            DateTimePicker::make('expires_at')->label('Окончание действия')->default(now()->addDays(7))->required()->after('starts_at'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            \Filament\Tables\Columns\TextColumn::make('name')->label('Объявление')->searchable(),
            \Filament\Tables\Columns\TextColumn::make('product.sku')->label('SKU'),
            \Filament\Tables\Columns\TextColumn::make('price')->label('Цена')->money('RUB'),
            \Filament\Tables\Columns\IconColumn::make('is_active')->label('Активна')->boolean(),
            \Filament\Tables\Columns\TextColumn::make('expires_at')->label('До')->dateTime(),
        ])->recordActions([
            ViewAction::make(),
            EditAction::make(),
            DeleteAction::make()
                ->authorize(fn (PrivatePriceLink $record): bool => static::canDelete($record))
                ->modalDescription('Предложение будет удалено. Доступ по ссылке прекратится.'),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name')->label('Объявление'),
            TextEntry::make('product.sku')->label('SKU'),
            TextEntry::make('price')->label('Цена по ссылке')->money('RUB'),
            TextEntry::make('expires_at')->label('Окончание действия')->dateTime(),
            TextEntry::make('share_url')->label('Ссылка для объявления')
                ->state(fn (PrivatePriceLink $record): ?string => $record->shareUrl())
                ->placeholder('Ссылка недоступна. Выпустите новую в окне редактирования.')
                ->copyable(fn (PrivatePriceLink $record): bool => filled($record->shareUrl()))
                ->columnSpanFull(),
        ])->columns(2);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListPrivatePriceLinks::route('/'), 'create' => Pages\CreatePrivatePriceLink::route('/create'),
            'edit' => Pages\EditPrivatePriceLink::route('/{record}/edit')];
    }
}
