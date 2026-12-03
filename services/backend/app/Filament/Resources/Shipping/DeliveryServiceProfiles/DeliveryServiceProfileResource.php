<?php

namespace App\Filament\Resources\Shipping\DeliveryServiceProfiles;

use App\Filament\Forms\DeliveryServiceTariffsField;
use App\Filament\Resources\Shipping\DeliveryServiceProfiles\Pages\ManageDeliveryServiceProfiles;
use App\Models\Shipping\DeliveryServiceProfile;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class DeliveryServiceProfileResource extends Resource
{
    protected static ?string $model = DeliveryServiceProfile::class;
    protected static ?string $navigationLabel = 'Профили услуг';
    protected static ?string $modelLabel = 'Профиль услуг';
    protected static ?string $pluralModelLabel = 'Профили услуг';
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;
    protected static string|UnitEnum|null $navigationGroup = 'Доставка';
    protected static ?int $navigationSort = 42;
    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(static::serviceFields());
    }

    /** Одна схема для общего справочника и вложенных действий склада. */
    public static function serviceFields(): array
    {
        return [
            TextInput::make('name')->label('Название')->required()->maxLength(255),
            Toggle::make('is_active')->label('Активен')->default(false)
                ->helperText('Неактивный профиль исключает все связанные направления из автоматического расчёта.'),
            DeliveryServiceTariffsField::make(),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Название')->searchable(),
            TextColumn::make('delivery_profiles_count')->counts('deliveryProfiles')->label('Направлений'),
            IconColumn::make('is_active')->label('Активен')->boolean(),
        ])->defaultSort('name')->recordActions([
            EditAction::make(),
            DeleteAction::make()->visible(fn (DeliveryServiceProfile $record): bool => ! $record->deliveryProfiles()->exists()),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDeliveryServiceProfiles::route('/')];
    }
}
