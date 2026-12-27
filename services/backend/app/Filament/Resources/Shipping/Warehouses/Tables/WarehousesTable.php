<?php

namespace App\Filament\Resources\Shipping\Warehouses\Tables;

use App\Filament\Resources\Shipping\Warehouses\ClosePickupPeriod;
use App\Filament\Resources\Shipping\Warehouses\Pages\ListWarehouses;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class WarehousesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Название')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('external_id')
                    ->label('Внешний ID')
                    ->searchable()
                    ->copyable()
                    ->sortable(),

                TextColumn::make('address')->label('Адрес')->wrap()->limit(100),
                TextColumn::make('physicalSite.name')->label('Площадка')->placeholder('Отдельный адрес'),
                TextColumn::make('stores.name')->label('Магазины с этими остатками')->listWithLineBreaks()->placeholder('Только склад / источник'),
                IconColumn::make('has_coordinates')->label('Точка склада')
                    ->state(fn ($record): bool => $record->dispatchCoordinates() !== null)
                    ->boolean()->tooltip('Обе координаты заданы — можно рассчитывать расстояние'),

                TextColumn::make('source_type')
                    ->label('Тип')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'manufacturer' => 'Фабрика',
                        'supplier' => 'Поставщик',
                        default => 'Склад',
                    })
                    ->badge(),

                TextColumn::make('delivery_profiles_count')
                    ->label('Профилей доставки')
                    ->counts('deliveryProfiles')
                    ->sortable(),

                IconColumn::make('is_active')
                    ->label('Активен')
                    ->boolean(),

                TextColumn::make('updated_at')
                    ->label('Обновлен')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkAction::make('closePickupPeriod')
                    ->label('Закрыть выбранные склады на период')
                    ->icon('heroicon-o-calendar-days')
                    ->visible(fn (): bool => ClosePickupPeriod::allowed())
                    ->requiresConfirmation()
                    ->modalHeading('Закрыть выбранные склады на период')
                    ->modalDescription(fn (ListWarehouses $livewire): string => 'Выбрано складов: '.count($livewire->pickupPeriodSelection).'. Даты включительно. Изменения будут сохранены сразу только для выбранных физических складов с фактическими остатками. Уже заданные даты и особые часы не изменятся. Если часовой пояс склада не задан, будет установлено московское время. Графики магазинов не изменяются.')
                    ->modalSubmitActionLabel('Закрыть выбранные склады')
                    ->schema([
                        DatePicker::make('from')->label('С даты')->format('Y-m-d')->displayFormat('d.m.Y')->required(),
                        DatePicker::make('until')->label('По дату (включительно)')->format('Y-m-d')->displayFormat('d.m.Y')->required(),
                    ])
                    ->mountUsing(function (Schema $schema, Collection $records, ListWarehouses $livewire): void {
                        $livewire->pickupPeriodSelection = $records->modelKeys();
                        $schema->fill();
                    })
                    ->action(function (Collection $records, array $data, BulkAction $action, ListWarehouses $livewire): void {
                        try {
                            $ids = $records->modelKeys();
                            $confirmedIds = $livewire->pickupPeriodSelection;
                            sort($ids);
                            sort($confirmedIds);
                            if ($ids !== $confirmedIds || (! $livewire->isTrackingDeselectedTableRecords
                                && count(array_unique($livewire->selectedTableRecords)) !== count($ids))) {
                                throw new \InvalidArgumentException('Состав выбранных складов изменился. Выберите склады заново.');
                            }
                            $result = app(ClosePickupPeriod::class)->apply($ids, $data['from'], $data['until']);
                        } catch (\InvalidArgumentException $exception) {
                            Notification::make()->title('Склады не изменены')->body($exception->getMessage())->danger()->persistent()->send();
                            $action->halt();
                            return;
                        }
                        Notification::make()->title('Период обработан')
                            ->body("Изменено складов: {$result['updated']}; без изменений: {$result['unchanged']}. Добавлено дат: {$result['added']}; уже заданных дат сохранено: {$result['skipped']}. Московское время установлено для складов без часового пояса: {$result['defaulted_timezone']}.")
                            ->success()->send();
                    }),
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
