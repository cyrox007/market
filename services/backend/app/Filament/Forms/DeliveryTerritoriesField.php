<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;

/** Общий выбор региона и населённого пункта для зон и профилей доставки. */
class DeliveryTerritoriesField
{
    public static function make(string $name = 'directory_territories'): Repeater
    {
        return Repeater::make($name)->label('Покрытие по ГАР / КЛАДР')
                    
                    ->minItems(1)
                    ->helperText('Обязательно для территорий и совместного режима. Добавьте хотя бы одну территорию. Регион включает его дочерние адреса; населённый пункт сужает покрытие.')
                    ->schema([
                        \App\Filament\Forms\DirectorySelectLoading::apply(Select::make('region_id'), 'регионы')->label('1. Регион')->searchable()->live()->required()
                            ->helperText('Обязательно для этой территории. Выберите субъект страны из ГАР.')
                            ->options(fn (): array => app(\App\Services\Address\WarehouseAddressOptions::class)->initial('regions', null))
                            ->getSearchResultsUsing(fn (string $search): array => app(\App\Services\Address\WarehouseAddressOptions::class)->search('regions', null, $search))
                            ->getOptionLabelUsing(fn ($value) => $value ? (app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy($value)['label'] ?? $value) : null)
                            ->afterStateUpdated(function ($set): void {
                                $set('municipality_id', null);
                                $set('locality_id', null);
                            }),
                        Select::make('municipality_id')
                            ->label('2. Район / муниципальное образование')
                            ->searchable()->live()->disabled(fn ($get) => blank($get('region_id')))
                            ->options(fn ($get): array => app(\App\Services\Shipping\DeliveryBoundaryDirectory::class)->options($get('region_id')))
                            ->getSearchResultsUsing(fn (string $search, $get): array => app(\App\Services\Shipping\DeliveryBoundaryDirectory::class)->search($get('region_id'), $search))
                            ->getOptionLabelUsing(fn ($value) => $value ? (app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy($value)['label'] ?? $value) : null)
                            ->helperText('Поиск по названию после импорта границ региона. Можно также ввести точный UUID ГАР. Пусто — весь регион; принадлежность проверяется справочником.')
                            ->afterStateUpdated(fn ($set) => $set('locality_id', null)),
                        \App\Filament\Forms\DirectorySelectLoading::apply(Select::make('locality_id'), 'населённые пункты', ['region_id'])->label('3. Населённый пункт (необязательно)')->searchable()
                            ->options(fn ($get): array => filled($get('region_id'))
                                ? app(\App\Services\Address\WarehouseAddressOptions::class)->search('localities', $get('region_id'), '') : [])
                            ->helperText('Необязательно: пусто означает выбранный район или весь регион. Для конкретного города или села введите начало названия; первоначально показаны первые 50 вариантов.')
                            ->placeholder('Весь выбранный регион')->disabled(fn ($get) => blank($get('region_id')))
                            ->getSearchResultsUsing(fn (string $search, $get): array => app(\App\Services\Address\WarehouseAddressOptions::class)->search('localities', $get('region_id'), $search))
                            ->getOptionLabelUsing(fn ($value) => $value ? (app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy($value)['label'] ?? $value) : null),
                    ])->columns(3)->defaultItems(0)->addActionLabel('Добавить территорию')
                    ->columnSpanFull();
    }
}
