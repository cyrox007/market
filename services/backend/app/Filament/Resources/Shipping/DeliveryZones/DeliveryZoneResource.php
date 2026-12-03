<?php

namespace App\Filament\Resources\Shipping\DeliveryZones;

use App\Filament\Forms\DeliveryTerritoriesField;
use App\Filament\Resources\Shipping\DeliveryZones\Pages\ManageDeliveryZones;
use App\Models\Inventory\Warehouse;
use App\Models\Shipping\DeliveryZone;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class DeliveryZoneResource extends Resource
{
    protected static ?string $model = DeliveryZone::class;

    protected static ?string $navigationLabel = 'Зоны доставки';
    protected static ?string $modelLabel = 'Зона доставки';
    protected static ?string $pluralModelLabel = 'Зоны доставки';
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;
    protected static string|UnitEnum|null $navigationGroup = 'Доставка';
    protected static ?int $navigationSort = 41;
    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(static::zoneFields());
    }

    /** Одна форма для справочника и вложенных действий настройки склада. */
    public static function zoneFields(): array
    {
        return [
            Section::make('География')->schema([
                TextInput::make('name')->label('Название зоны')->required()->maxLength(255),
                Toggle::make('is_active')->label('Активна')->default(false)
                    ->helperText('Черновик не участвует в расчёте. Проверьте направления перед включением.'),
                Toggle::make('blocks_delivery')->label('Запретить доставку из всех складов')->default(false)
                    ->helperText('Активная зона с запретом исключает доставку по всем направлениям. Самовывоз не отключается.'),
                TextInput::make('priority')->label('Приоритет среди зон одного уровня')->integer()->minValue(0)->required()->default(100)
                    ->helperText('Меньшее число важнее. Город всегда конкретнее региона.'),
                DeliveryTerritoriesField::make()->required(),
            ])->columns(2),
            Section::make('Порядок источников')->schema([
                Repeater::make('warehouse_priorities')->label('Склады и источники')
                    ->defaultItems(0)->addActionLabel('Добавить источник')->reorderable()
                    ->helperText('Перетащите строки в порядке предпочтения. Укажите ЦС последним среди физических складов. Источники вне списка проверяются после указанных; товар в наличии предпочтительнее поставки. Пустой список наследует приоритеты более общей зоны.')
                    ->schema([
                        Select::make('warehouse_id')->label('Склад / источник')
                            ->options(fn () => Warehouse::query()->orderBy('name')->pluck('name', 'id'))
                            ->searchable()->required()->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                    ]),
            ]),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Зона')->searchable(),
            TextColumn::make('territories')->label('Территории')
                ->state(fn (DeliveryZone $record) => collect($record->directory_territories)->pluck('label')->implode('; '))->wrap(),
            TextColumn::make('sources_count')->label('Источников')
                ->state(fn (DeliveryZone $record) => count($record->warehouse_priorities ?? [])),
            TextColumn::make('delivery_profiles_count')->counts('deliveryProfiles')->label('Направлений'),
            TextColumn::make('priority')->label('Приоритет')->sortable(),
            IconColumn::make('is_active')->label('Активна')->boolean(),
        ])->defaultSort('priority')->recordActions([
            EditAction::make(),
            DeleteAction::make()->visible(fn (DeliveryZone $record): bool => ! $record->deliveryProfiles()->exists()),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDeliveryZones::route('/')];
    }
}
