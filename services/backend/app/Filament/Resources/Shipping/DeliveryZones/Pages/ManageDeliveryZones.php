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
        return [CreateAction::make()->label('Создать зону')];
    }
}
