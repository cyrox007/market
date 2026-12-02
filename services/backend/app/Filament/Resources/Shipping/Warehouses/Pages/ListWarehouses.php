<?php

namespace App\Filament\Resources\Shipping\Warehouses\Pages;

use App\Filament\Resources\Shipping\Warehouses\WarehouseResource;
use App\Filament\Pages\DeliveryCoverageMapPage;
use App\Filament\Pages\DeliveryDiagnosticsPage;
use App\Filament\Resources\Shipping\DeliveryZones\DeliveryZoneResource;
use App\Filament\Resources\Shipping\DeliveryServiceProfiles\DeliveryServiceProfileResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListWarehouses extends ListRecords
{
    protected static string $resource = WarehouseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('deliveryZones')->label('Общие зоны и приоритеты')->icon('heroicon-o-map-pin')
                    ->visible(fn (): bool => DeliveryZoneResource::canViewAny())->url(fn () => DeliveryZoneResource::getUrl()),
                Action::make('deliveryServiceProfiles')->label('Общие тарифы услуг')->icon('heroicon-o-truck')
                    ->visible(fn (): bool => DeliveryServiceProfileResource::canViewAny())->url(fn () => DeliveryServiceProfileResource::getUrl()),
                Action::make('deliveryCoverage')->label('Общее покрытие складов')->icon('heroicon-o-map')
                    ->visible(fn (): bool => DeliveryCoverageMapPage::canAccess())->url(fn () => DeliveryCoverageMapPage::getUrl()),
                Action::make('deliveryDiagnostics')->label('Проверить доставку')->icon('heroicon-o-calculator')
                    ->visible(fn (): bool => DeliveryDiagnosticsPage::canAccess())->url(fn () => DeliveryDiagnosticsPage::getUrl()),
            ])->label('Настройки доставки')->icon('heroicon-o-cog-6-tooth')->button()->color('gray'),
            CreateAction::make(),
        ];
    }
}
