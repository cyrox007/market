<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewProduct extends ViewRecord
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            \App\Filament\Resources\Products\Actions\EditProductPricesAction::make(),
        ];
    }
    public function getTitle(): string
    {
        return __('filament/admin_sv/view_product.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('filament/admin_sv/view_product.title');
    }

}
