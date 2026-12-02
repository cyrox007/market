<?php

namespace App\Filament\Resources\Shipping\DeliveryZones\Pages;

use App\Filament\Resources\Shipping\DeliveryZones\DeliveryZoneResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageDeliveryZones extends ManageRecords
{
    protected static string $resource = DeliveryZoneResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('backToWarehouses')->label('К списку складов')->icon('heroicon-o-arrow-left')->color('gray')
                ->url(fn () => \App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('index')),
            CreateAction::make()->label('Создать зону'),
        ];
    }
}
