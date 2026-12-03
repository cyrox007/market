<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InteractsWithDeliveryDiagnostics;
use Filament\Pages\Page;

class DeliveryDiagnosticsPage extends Page
{
    use InteractsWithDeliveryDiagnostics;

    protected static ?string $navigationLabel = 'Проверка доставки';
    protected static ?string $title = 'Диагностика доставки';
    protected static string|\UnitEnum|null $navigationGroup = 'Доставка';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calculator';
    protected static ?int $navigationSort = 43;
    protected static bool $shouldRegisterNavigation = false;
    protected string $view = 'filament.pages.delivery-diagnostics';

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\Action::make('backToWarehouses')->label('К списку складов')
            ->icon('heroicon-o-arrow-left')->color('gray')
            ->url(fn () => \App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('index'))];
    }

}
