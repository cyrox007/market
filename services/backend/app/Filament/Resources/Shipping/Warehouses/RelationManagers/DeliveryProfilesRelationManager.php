<?php

namespace App\Filament\Resources\Shipping\Warehouses\RelationManagers;

use App\Filament\Resources\Shipping\DeliveryServiceProfiles\DeliveryServiceProfileResource;
use App\Filament\Resources\Shipping\DeliveryZones\DeliveryZoneResource;
use App\Models\Shipping\DeliveryServiceProfile;
use App\Models\Shipping\DeliveryZone;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Illuminate\Support\Facades\Gate;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DeliveryProfilesRelationManager extends RelationManager
{
    protected static string $relationship = 'deliveryProfiles';

    protected static ?string $title = 'Зоны, цены и сроки';

    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Основные условия')->description('Один профиль описывает, куда склад доставляет и на каких условиях.')->schema([
                TextInput::make('name')->label('Название направления')->placeholder('Например, Липецкое направление')->required()->maxLength(255)->columnSpanFull()
                    ->helperText('Обязательно. Короткое название условий доставки; помогает отличать профили одного склада.'),
                Select::make('coverage_type')->label('Как определить зону')->options([
                    'locations' => 'Выбранные регионы и населённые пункты',
                    'radius' => 'Радиус от склада',
                    'hybrid' => 'Территории и радиус одновременно',
                ])->default('locations')->live()->required()->columnSpanFull()
                    ->afterStateUpdated(fn ($state, $set) => $state === 'radius' ? $set('delivery_zone_id', null) : null)
                    ->helperText('Обязательно. Территории — по справочнику; радиус — по координатам; совместный режим требует выполнения обоих условий.'),
                TextInput::make('radius_km')->label('Радиус по прямой')->numeric()->minValue(0.01)->suffix('км')
                    ->helperText('Обязательно для радиуса и совместного режима. Максимальное расстояние по прямой от склада; без координат склада и покупателя такой профиль не применяется.')
                    ->required(fn ($get) => in_array($get('coverage_type'), ['radius', 'hybrid'], true))
                    ->visible(fn ($get) => in_array($get('coverage_type'), ['radius', 'hybrid'], true)),
                Select::make('delivery_zone_id')->label('Общая зона доставки')
                    ->options(fn () => \App\Models\Shipping\DeliveryZone::query()->orderBy('name')->pluck('name', 'id'))
                    ->searchable()->live()
                    ->visible(fn ($get) => in_array($get('coverage_type'), ['locations', 'hybrid'], true))
                    ->getSelectedRecordUsing(fn (Select $component): ?DeliveryZone => DeliveryZone::find($component->getState()))
                    ->createOptionForm(fn (): array => DeliveryZoneResource::zoneFields())
                    ->createOptionAction(fn (Action $action): Action => $action
                        ->label('Создать общую зону')->modalHeading('Новая общая зона доставки')
                        ->visible(fn (): bool => Gate::allows('create', DeliveryZone::class)))
                    ->createOptionUsing(function (array $data): int {
                        Gate::authorize('create', DeliveryZone::class);
                        $zone = DeliveryZone::create($data);
                        $this->notifyCoverageChanged();

                        return $zone->getKey();
                    })
                    ->editOptionForm(fn (): array => DeliveryZoneResource::zoneFields())
                    ->fillEditOptionActionFormUsing(function (Select $component): array {
                        $zone = DeliveryZone::findOrFail($component->getState());
                        Gate::authorize('update', $zone);

                        return $zone->attributesToArray();
                    })
                    ->editOptionAction(fn (Action $action, Select $component): Action => $action
                        ->label('Редактировать общую зону')->modalHeading('Редактирование общей зоны')
                        ->modalDescription('Изменения вступают в силу сразу для всех связанных направлений и складов, даже если закрыть форму направления без сохранения.')
                        ->visible(fn (): bool => filled($component->getState())
                            && ($zone = DeliveryZone::find($component->getState())) !== null
                            && Gate::allows('update', $zone)))
                    ->updateOptionUsing(function (array $data, Select $component): void {
                        $zone = DeliveryZone::findOrFail($component->getState());
                        Gate::authorize('update', $zone);
                        $zone->update($data);
                        $this->notifyCoverageChanged();
                    })
                    ->helperText('Выберите, создайте или отредактируйте общую зону прямо здесь. Общая зона используется всеми связанными складами. Новая зона сохраняется отдельно, по умолчанию как черновик.'),
                \App\Filament\Forms\DeliveryTerritoriesField::make()
                    ->required(fn ($get) => blank($get('delivery_zone_id')) && in_array($get('coverage_type'), ['locations', 'hybrid'], true))
                    ->visible(fn ($get) => blank($get('delivery_zone_id')) && in_array($get('coverage_type'), ['locations', 'hybrid'], true)),
                \Filament\Schemas\Components\Grid::make(['default' => 1, 'md' => 3])->schema([
                    TextInput::make('base_price')->label('Стоимость доставки')->numeric()->minValue(0)->default(0)->prefix('₽')->required()
                        ->helperText('Обязательно. Базовая цена перевозки за заказ, без подъёма и сборки. 0 — без базовой платы; доплата за километры считается отдельно.'),
                    TextInput::make('delivery_days_min')->label('Перевозка от')->numeric()->minValue(0)->default(0)->suffix('дн.')->required()
                        ->helperText('Обязательно. Минимальная длительность перевозки после поступления товара в источник отправки. 0 — без дополнительного дня перевозки.'),
                    TextInput::make('delivery_days_max')->label('Перевозка до')->numeric()->minValue(0)->gte('delivery_days_min')->default(0)->suffix('дн.')->required()
                        ->helperText('Обязательно. Максимальная длительность перевозки; не меньше значения «от». Срок поставки от производителя учитывается отдельно.'),
                ])->columnSpanFull(),
                Toggle::make('is_active')->label('Профиль активен')->default(true)->columnSpanFull()
                    ->helperText('Выключенный профиль не участвует в новых расчётах. Сохранённые условия прежних заказов не переписываются.'),
            ])->columns(2)->columnSpanFull(),
            Section::make('Исключения и индивидуальные условия')->description('Дочерние территории наследуют параметры. Пустое поле оставляет наследование, 0 — явное значение. Запрет не допускает резервную доставку с этого склада.')->schema([
                \Filament\Forms\Components\Repeater::make('territory_overrides')
                    ->label('Правила внутри покрытия')->defaultItems(0)->addActionLabel('Добавить исключение')
                    ->schema([
                        Select::make('mode')->label('Действие')->options([
                            'override' => 'Индивидуальные условия',
                            'disabled' => 'Запретить доставку с этого склада',
                        ])->required()->default('override')->live(),
                        \App\Filament\Forms\DeliveryTerritoriesField::make('territories')->required(),
                        TextInput::make('base_price')->label('Базовый тариф, ₽')->numeric()->minValue(0)
                            ->visible(fn ($get) => $get('mode') === 'override'),
                        TextInput::make('price_per_km')->label('Доплата за км, ₽')->numeric()->minValue(0)
                            ->visible(fn ($get) => $get('mode') === 'override'),
                        TextInput::make('delivery_days_min')->label('Срок от, дней')->integer()->minValue(0)
                            ->visible(fn ($get) => $get('mode') === 'override'),
                        TextInput::make('delivery_days_max')->label('Срок до, дней')->integer()->minValue(0)
                            ->visible(fn ($get) => $get('mode') === 'override'),
                    ])->columns(2),
            ])->visible(fn ($get) => in_array($get('coverage_type'), ['locations', 'hybrid'], true))->columnSpanFull(),
            Section::make('Дополнительный расчёт')->collapsed()->schema([
                TextInput::make('price_per_km')->label('Доплата за километр по прямой')->numeric()->minValue(0)->default(0)->prefix('₽')
                    ->helperText('Необязательно: 0 отключает доплату. Прибавляется к базовой цене за каждый километр по прямой. Нужны координаты склада и покупателя.'),
                TextInput::make('free_delivery_threshold')->label('Бесплатно от суммы')->numeric()->minValue(0)->prefix('₽')
                    ->helperText('Необязательно. Пусто — без порога. При достижении суммы товаров обнуляется перевозка, но не подъём, сборка и другие услуги.'),
                TextInput::make('priority')->label('Приоритет')->numeric()->minValue(0)->default(100)->required()
                    ->helperText('Обязательно, по умолчанию 100. Меньшее число проверяется первым: у одного склада выбирается первый подходящий профиль.'),
            ])->columns(['default' => 1, 'md' => 3])->columnSpanFull(),
            Select::make('delivery_service_profile_id')->label('Общий профиль услуг')
                ->options(fn () => \App\Models\Shipping\DeliveryServiceProfile::query()->orderBy('name')->pluck('name', 'id'))
                ->searchable()->live()
                ->getSelectedRecordUsing(fn (Select $component): ?DeliveryServiceProfile => DeliveryServiceProfile::find($component->getState()))
                ->createOptionForm(fn (): array => DeliveryServiceProfileResource::serviceFields())
                ->createOptionAction(fn (Action $action): Action => $action
                    ->label('Создать общий профиль услуг')->modalHeading('Новый общий профиль услуг')
                    ->visible(fn (): bool => Gate::allows('create', DeliveryServiceProfile::class)))
                ->createOptionUsing(function (array $data): int {
                    Gate::authorize('create', DeliveryServiceProfile::class);
                    $profile = DeliveryServiceProfile::create($data);
                    $this->notifyCoverageChanged();

                    return $profile->getKey();
                })
                ->editOptionForm(fn (): array => DeliveryServiceProfileResource::serviceFields())
                ->fillEditOptionActionFormUsing(function (Select $component): array {
                    $profile = DeliveryServiceProfile::findOrFail($component->getState());
                    Gate::authorize('update', $profile);

                    return $profile->attributesToArray();
                })
                ->editOptionAction(fn (Action $action, Select $component): Action => $action
                    ->label('Редактировать общий профиль услуг')->modalHeading('Редактирование общего профиля услуг')
                    ->modalDescription('Изменения вступают в силу сразу для всех связанных направлений и складов, даже если закрыть форму направления без сохранения. Неактивный профиль отключает связанные направления.')
                    ->visible(fn (): bool => filled($component->getState())
                        && ($profile = DeliveryServiceProfile::find($component->getState())) !== null
                        && Gate::allows('update', $profile)))
                ->updateOptionUsing(function (array $data, Select $component): void {
                    $profile = DeliveryServiceProfile::findOrFail($component->getState());
                    Gate::authorize('update', $profile);
                    $profile->update($data);
                    $this->notifyCoverageChanged();
                })
                ->helperText('Выберите, создайте или отредактируйте общий набор тарифов. Он заменяет индивидуальные настройки, не складывается с ними. Новый профиль по умолчанию неактивен.'),
            \App\Filament\Forms\DeliveryServiceTariffsField::make()
                ->visible(fn ($get) => blank($get('delivery_service_profile_id'))),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with('deliveryZone'))->columns([
            TextColumn::make('name')->label('Направление')->searchable(),
            TextColumn::make('coverage_summary')->label('Территории ГАР / КЛАДР')
                ->state(fn ($record): string => $record->coverage_type === 'radius' ? "Радиус {$record->radius_km} км" : ($record->deliveryZone?->name ?? collect($record->directory_territories ?? [])->pluck('label')->implode('; '))),
            TextColumn::make('base_price')->label('Цена')->money('RUB'),
            TextColumn::make('delivery_days_min')->label('Срок')->formatStateUsing(fn ($state, $record) => "{$state}–{$record->delivery_days_max} дн."),
            IconColumn::make('is_active')->label('Активен')->boolean(),
        ])->emptyStateHeading('Условия доставки пока не настроены')
            ->emptyStateDescription('Добавьте направление, стоимость и срок доставки.')
            ->headerActions([
                CreateAction::make()->label('Добавить профиль доставки')
                    ->modalHeading('Новый профиль доставки')->modalWidth(\Filament\Support\Enums\Width::FourExtraLarge)
                    ->createAnother(false)->mutateDataUsing(fn (array $data): array => $this->tariffData($data))
                    ->after(fn () => $this->notifyCoverageChanged()),
            ])->recordActions([
                EditAction::make()->modalHeading('Редактирование профиля доставки')->modalWidth(\Filament\Support\Enums\Width::FourExtraLarge)
                    ->mutateDataUsing(fn (array $data): array => $this->tariffData($data))
                    ->after(fn () => $this->notifyCoverageChanged()),
                DeleteAction::make()->after(fn () => $this->notifyCoverageChanged()),
            ])->defaultSort('priority');
    }

    protected function notifyCoverageChanged(): void
    {
        $this->dispatch('warehouse-delivery-profiles-changed', warehouseId: (int) $this->getOwnerRecord()->getKey());
    }

    #[\Livewire\Attributes\On('warehouse-delivery-overrides-saved')]
    public function refreshDeliveryProfiles(int $warehouseId): void
    {
        if ((int) $this->getOwnerRecord()->getKey() === $warehouseId) {
            $this->resetTable();
        }
    }

    public function tariffData(array $data): array
    {
        unset($data['use_profile_tariffs']);
        if (($data['coverage_type'] ?? null) === 'radius') {
            $data['territory_overrides'] = [];
        }
        if (empty($data['delivery_service_profile_id'])) {
            $data['service_tariffs'] = $data['service_tariffs'] ?? [];
        }

        return $data;
    }
}
