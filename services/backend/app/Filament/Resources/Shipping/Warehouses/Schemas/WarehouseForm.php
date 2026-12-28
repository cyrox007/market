<?php

namespace App\Filament\Resources\Shipping\Warehouses\Schemas;

use App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse;
use App\Filament\Resources\Shipping\Warehouses\RelationManagers\DeliveryProfilesRelationManager;
use App\Models\Inventory\Warehouse;
use App\Services\Address\AddressDirectoryClient;
use App\Services\Address\WarehouseAddressOptions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class WarehouseForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('warehouse')->columnSpanFull()->tabs([
                    Tab::make('Основное')
                        ->schema([
                            TextInput::make('name')
                                ->label('Название склада')
                                ->required()
                                ->maxLength(255),

                            TextInput::make('external_id')
                                ->label('Внешний ID склада (1С, stockId)')
                                ->maxLength(36)
                                ->unique(ignoreRecord: true)
                                ->helperText('Для склада из 1С. Для ручного источника будет создан автоматически.'),

                            Select::make('source_type')
                                ->label('Тип источника')
                                ->options([
                                    'physical' => 'Собственный склад',
                                    'manufacturer' => 'Фабрика',
                                    'supplier' => 'Поставщик',
                                ])
                                ->default('physical')
                                ->live()
                                ->required(),

                            Select::make('manufacturer_id')
                                ->label('Производитель')
                                ->relationship('manufacturer', 'name')
                                ->searchable()
                                ->preload()
                                ->visible(fn ($get) => $get('source_type') === 'manufacturer'),

                            Select::make('stock_mode')
                                ->label('Как учитывать товары')
                                ->options([
                                    'quantity' => 'По фактическим остаткам',
                                    'availability' => 'Доступность под заказ',
                                ])
                                ->default('quantity')
                                ->required(),

                            Toggle::make('is_active')
                                ->label('Активен')
                                ->default(true),
                            Checkbox::make('address_pending')->label('Пока без адреса (только остатки)')->live()
                                ->helperText('Самовывоз и доставка недоступны до заполнения адреса. Можно добавить адрес позже.')
                                ->visible(fn (Get $get, ?Warehouse $record): bool => $get('source_type') === 'physical'
                                    && (! $record?->exists || $record->addressPending()))->columnSpanFull(),
                            Toggle::make('pickup_enabled')->label('Разрешить самовывоз со склада')->default(false)
                                ->helperText('Для физического склада с фактическими остатками. Связанный магазин настраивает выдачу отдельно.'),
                            \App\Filament\Forms\PickupOpeningHoursFields::timezone('pickup_timezone', 'Часовой пояс самовывоза', 'pickup_opening_hours', 'pickup_opening_exceptions')
                                ->visible(fn (Get $get) => $get('source_type') === 'physical'),
                            \App\Filament\Forms\PickupOpeningHoursFields::schedule('pickup_opening_hours', 'График самовывоза склада')
                                ->visible(fn (Get $get) => $get('source_type') === 'physical'),
                            \App\Filament\Forms\PickupOpeningHoursFields::exceptions('pickup_opening_exceptions')
                                ->visible(fn (Get $get) => $get('source_type') === 'physical'),

                        ])
                        ->columns(2),

                    Tab::make('Адрес')
                        ->columnSpanFull()
                        ->schema([
                            Section::make('Использовать адрес существующего магазина или склада')
                                ->collapsed()->schema([
                                    \App\Filament\Forms\PhysicalSiteSelect::make()->columnSpanFull()
                                        ->afterStateUpdated(function ($state, $old, Set $set): void {
                                            if ((string) $state === (string) $old) { return; }
                                            $set('latitude', null);
                                            $set('longitude', null);
                                            $set('map_centre', null);
                                            $set('manual_address', []);
                                        }),
                                ])->columnSpanFull(),
                            \App\Filament\Forms\DirectorySelectLoading::apply(Select::make('directory_region'), 'регионы')
                                ->label('1. Регион')->searchable()->live()->dehydrated()
                                ->visible(fn (Get $get): bool => blank($get('physical_site_id')))
                                ->options(fn (): array => app(WarehouseAddressOptions::class)->initial('regions', null))
                                ->getSearchResultsUsing(fn (string $search): array => app(WarehouseAddressOptions::class)->search('regions', null, $search))
                                ->getOptionLabelUsing(fn ($value): ?string => $value ? app(AddressDirectoryClient::class)->cachedLabel($value) ?? $value : null)
                                ->afterStateUpdated(function ($state, $old, Set $set): void {
                                    if ((string) $state === (string) $old) { return; }
                                    $set('manual_address.confirmed', false);
                                    foreach (['directory_locality', 'directory_street', 'address_external_id', 'address', 'gar_guid', 'kladr_code', 'latitude', 'longitude', 'map_centre'] as $field) {
                                        $set($field, null);
                                    }
                                    $set('map_centre', app(\App\Services\Address\WarehouseMapContext::class)->focus('region', $state));
                                }),
                            \App\Filament\Forms\DirectorySelectLoading::apply(Select::make('directory_locality'), 'населённые пункты', ['directory_region'])
                                ->options(fn (Get $get): array => $get('directory_region') ? app(WarehouseAddressOptions::class)->initial('localities', $get('directory_region')) : [])
                                ->disabled(fn (Get $get): bool => blank($get('directory_region')))
                                ->visible(fn (Get $get): bool => blank($get('physical_site_id')))
                                ->label('2. Населённый пункт')->searchable()->live()->dehydrated()
                                ->searchPrompt('Введите минимум две буквы города, посёлка или села')
                                ->getSearchResultsUsing(fn (string $search, Get $get): array => $get('directory_region') ? app(WarehouseAddressOptions::class)->search('localities', $get('directory_region'), $search) : [])
                                ->getOptionLabelUsing(fn ($value): ?string => $value ? app(WarehouseAddressOptions::class)->localityLabel((string) $value) ?? $value : null)
                                ->afterStateUpdated(function ($state, $old, Set $set, Get $get): void {
                                    if ((string) $state === (string) $old) { return; }
                                    $set('manual_address.confirmed', false);
                                    foreach (['directory_street', 'address_external_id', 'address', 'gar_guid', 'kladr_code', 'latitude', 'longitude', 'map_centre'] as $field) {
                                        $set($field, null);
                                    }
                                    $set('map_centre', app(\App\Services\Address\WarehouseMapContext::class)->focus($state ? 'locality' : 'region', $state ?: $get('directory_region')));
                                })->helperText('Населённые пункты выбранного региона.'),
                            \App\Filament\Forms\DirectorySelectLoading::apply(Select::make('directory_street'), 'улицы', ['directory_locality'])
                                ->options(fn (Get $get): array => app(WarehouseAddressOptions::class)->initial('streets', $get('directory_locality'), compact: true))
                                ->visible(fn (Get $get): bool => blank($get('physical_site_id')))
                                ->label('3. Улица')->searchable()->live()->dehydrated()
                                ->disabled(fn (Get $get): bool => blank($get('directory_locality')))
                                ->getSearchResultsUsing(fn (string $search, Get $get): array => app(WarehouseAddressOptions::class)->search('streets', $get('directory_locality'), $search, compact: true))
                                ->getOptionLabelUsing(function ($value, ?Warehouse $record): ?string {
                                    if (! $value) {
                                        return null;
                                    }
                                    $short = \Illuminate\Support\Facades\Cache::get('address-directory:short-label:'.sha1((string) $value));
                                    if ($short) {
                                        return $short;
                                    }
                                    $street = collect($record?->address_snapshot['path'] ?? [])->last(fn (array $item): bool => ($item['kind'] ?? null) === 'street' && ($item['externalId'] ?? null) === (string) $value);
                                    return filled($street['name'] ?? null) ? trim(($street['type'] ?? 'ул.').' '.$street['name']) : (string) $value;
                                })
                                ->afterStateUpdated(function ($state, $old, Set $set, Get $get): void {
                                    if ((string) $state === (string) $old) { return; }
                                    $set('manual_address.confirmed', false);
                                    foreach (['address_external_id', 'address', 'gar_guid', 'kladr_code', 'latitude', 'longitude'] as $field) {
                                        $set($field, null);
                                    }
                                    $set('map_centre', app(\App\Services\Address\WarehouseMapContext::class)->focus($state ? 'street' : 'locality', $state ?: $get('directory_locality')));
                                })->helperText('Нет улицы — ищите здание без неё.'),
                            \App\Filament\Forms\DirectorySelectLoading::apply(Select::make('address_external_id'), 'здания', ['directory_locality', 'directory_street'])
                                ->options(fn (Get $get): array => app(WarehouseAddressOptions::class)->initial('buildings', $get('directory_street') ?: $get('directory_locality'), compact: true))
                                ->visible(fn (Get $get): bool => blank($get('physical_site_id')))
                                ->label('4. Дом / корпус / строение')
                                ->required(fn ($get) => $get('source_type') === 'physical' && blank($get('physical_site_id')) && ! $get('address_pending') && blank($get('manual_address.number')))
                                ->searchable()
                                ->live()
                                ->searchPrompt('Введите номер дома')
                                ->disabled(fn (Get $get): bool => blank($get('directory_locality')))
                                ->noSearchResultsMessage('Здания не найдены. Проверьте адрес или откройте ручной ввод ниже.')
                                ->getSearchResultsUsing(fn (string $search, Get $get): array => app(WarehouseAddressOptions::class)->search(
                                    'buildings', $get('directory_street') ?: $get('directory_locality'), $search, compact: true))
                                ->getOptionLabelUsing(function ($value, ?Warehouse $record): ?string {
                                    if (blank($value)) {
                                        return null;
                                    }

                                    $short = \Illuminate\Support\Facades\Cache::get('address-directory:short-label:'.sha1((string) $value));
                                    if ($short) {
                                        return $short;
                                    }
                                    if (($record?->address_snapshot['selectionId'] ?? $record?->address_external_id) === (string) $value) {
                                        $number = $record?->address_snapshot['selectedBuildingNumber']
                                            ?? (str_contains((string) $value, '::') ? rawurldecode(explode('::', (string) $value, 2)[1]) : null)
                                            ?? $record?->address_snapshot['target']['name'] ?? null;

                                        return $number ? 'д. '.$number : (string) $value;
                                    }

                                    return (string) $value;
                                })
                                ->afterStateUpdated(function ($state, $old, Set $set, Get $get, \Livewire\Component $livewire, Select $component): void {
                                    if ((string) $state === (string) $old) {
                                        if (filled($state)) { $livewire->resetValidation($component->getStatePath()); }
                                        return;
                                    }
                                    if (filled($state)) {
                                        $livewire->resetValidation($component->getStatePath());
                                        $set('manual_address', []);
                                    }
                                    $set('latitude', null);
                                    $set('longitude', null);
                                    $set('gar_guid', $state && preg_match('/^[0-9a-f-]{36}$/i', $state) ? $state : null);
                                    $set('kladr_code', null);
                                    if (blank($state)) {
                                        $set('map_centre', app(\App\Services\Address\WarehouseMapContext::class)->focus($get('directory_street') ? 'street' : 'locality', $get('directory_street') ?: $get('directory_locality')));
                                        $set('address', null);
                                        $set('gar_guid', null);
                                        $set('kladr_code', null);

                                        return;
                                    }

                                    $label = app(AddressDirectoryClient::class)->cachedLabel((string) $state);

                                    if ($label !== null) {
                                        $set('address', $label);
                                    }
                                    try {
                                        $resolved = app(\App\Services\Address\WarehouseAddressResolver::class)->resolve((string) $state);
                                        $point = app(\App\Services\Address\BuildingCoordinates::class)->find($resolved['address_snapshot']);
                                        $set('map_centre', app(\App\Services\Address\WarehouseMapContext::class)->focus('building', (string) $state, $get('map_centre')));
                                        $set('address', $resolved['address']);
                                        $set('latitude', $point['latitude'] ?? null);
                                        $set('longitude', $point['longitude'] ?? null);
                                    } catch (\Illuminate\Validation\ValidationException $error) {
                                        \Filament\Notifications\Notification::make()->title('Не удалось проверить здание. Повторите выбор.')->danger()->send();
                                    }
                                }),

                            Text::make(fn (Get $get): string => $get('address') ?: 'Выберите здание из справочника или укажите отсутствующее здание ниже.')
                                ->columnSpanFull(),
                            Section::make('Здания нет в справочнике')->statePath('manual_address')
                                ->description('Если адрес отсутствует, оставьте выбор дома пустым, введите номер здания, проверьте точку и подтвердите.')
                                ->collapsed(fn (?Warehouse $record): bool => ($record?->address_snapshot['source'] ?? null) !== 'manual_building')
                                ->schema([
                                    TextInput::make('number')->label('Номер дома / корпуса / строения')
                                        ->visible(fn (Get $get): bool => $get('../source_type') === 'physical' && blank($get('../physical_site_id')))
                                        ->maxLength(80)->live(onBlur: true)
                                        ->extraInputAttributes(['wire:loading.attr' => 'disabled', 'wire:target' => 'data.directory_region,data.directory_locality,data.directory_street,data.address_external_id,data.physical_site_id']),
                                    Checkbox::make('no_street')->label('В этом адресе нет улицы')->live()
                                        ->visible(fn (Get $get): bool => $get('../source_type') === 'physical' && blank($get('../physical_site_id')) && blank($get('../directory_street'))),
                                    TextInput::make('latitude')->label('Широта')->numeric()->live(onBlur: true)
                                        ->extraInputAttributes(['wire:loading.attr' => 'disabled', 'wire:target' => 'data.directory_region,data.directory_locality,data.directory_street,data.address_external_id,data.physical_site_id']),
                                    TextInput::make('longitude')->label('Долгота')->numeric()->live(onBlur: true)
                                        ->extraInputAttributes(['wire:loading.attr' => 'disabled', 'wire:target' => 'data.directory_region,data.directory_locality,data.directory_street,data.address_external_id,data.physical_site_id']),
                                    Checkbox::make('confirmed')->label('Подтверждаю номер здания и точку на карте')->live()
                                        ->extraInputAttributes(['wire:loading.attr' => 'disabled', 'wire:target' => 'data.directory_region,data.directory_locality,data.directory_street,data.address_external_id,data.physical_site_id'])
                                        ->helperText('Подтвердите при создании или изменении ручного адреса.')
                                        ->visible(fn (Get $get): bool => $get('../source_type') === 'physical' && blank($get('../physical_site_id')))->columnSpanFull(),
                                ])->columns(2)->columnSpanFull(),
                            \Filament\Forms\Components\Hidden::make('latitude'),
                            \Filament\Forms\Components\Hidden::make('longitude'),
                            \Filament\Forms\Components\Hidden::make('map_centre')->dehydrated(false),
                            \Filament\Forms\Components\ViewField::make('_warehouse_map')->view('filament.forms.warehouse-map')->viewData(['manualAddress' => true])->dehydrated(false)->columnSpanFull(),
                        ])->columns(2),
                    Tab::make('Доставка')->schema([
                        Text::make('Сначала сохраните склад — затем здесь можно будет настроить территории, цены и сроки.')
                            ->visible(fn (?Warehouse $record): bool => ! $record?->exists),
                        Text::make('Заполните проверенный адрес склада, чтобы настроить условия доставки.')
                            ->visible(fn (?Warehouse $record): bool => $record?->addressPending() ?? false),
                        Livewire::make(DeliveryProfilesRelationManager::class, fn (?Warehouse $record): array => [
                            'ownerRecord' => $record, 'pageClass' => EditWarehouse::class,
                        ])->key('warehouse-delivery-profiles')->visible(fn (?Warehouse $record): bool => (bool) $record?->exists && ! $record->addressPending()),
                    ]),
                ]),

                Section::make('Дополнительные данные')
                    ->hidden()
                    ->schema([
                        Textarea::make('meta')
                            ->dehydrated(false)
                            ->label('Meta (JSON)')
                            ->rows(5)
                            ->helperText('Опционально: JSON с произвольными данными склада.')
                            ->formatStateUsing(fn ($state) => is_array($state) ? json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : $state)
                            ->dehydrateStateUsing(function ($state) {
                                if ($state === null || $state === '') {
                                    return null;
                                }
                                if (is_array($state)) {
                                    return $state;
                                }
                                $decoded = json_decode((string) $state, true);

                                return is_array($decoded) ? $decoded : null;
                            }),
                    ]),
            ]);
    }
}
