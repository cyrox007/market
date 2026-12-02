<?php

namespace App\Filament\Resources\Shipping\DeliveryServiceProfiles\Pages;

use App\Filament\Resources\Shipping\DeliveryServiceProfiles\DeliveryServiceProfileResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageDeliveryServiceProfiles extends ManageRecords
{
    protected static string $resource = DeliveryServiceProfileResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Создать профиль услуг')];
    }
}
