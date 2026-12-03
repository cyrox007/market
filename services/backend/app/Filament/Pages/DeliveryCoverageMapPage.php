<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InteractsWithDeliveryCoverage;
use Filament\Pages\Page;

class DeliveryCoverageMapPage extends Page
{
    use InteractsWithDeliveryCoverage;

    protected static ?string $navigationLabel = 'Карта логистики';
    protected static ?string $title = 'Карта логистики';
    protected static string|\UnitEnum|null $navigationGroup = 'Доставка';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map';
    protected static ?int $navigationSort = 40;
    protected static bool $shouldRegisterNavigation = false;
    protected string $view = 'filament.pages.delivery-coverage-map';

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if (request()->filled('warehouse')) {
            $id = request()->query('warehouse');
            abort_unless(is_string($id) && ctype_digit($id), 404);
            $this->setWarehouseContext((int) $id);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('backToWarehouses')
                ->label($this->warehouseContext === null ? 'К списку складов' : 'К настройкам склада')
                ->color('gray')->icon('heroicon-o-arrow-left')
                ->url(fn () => $this->warehouseContext === null
                    ? \App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('index')
                    : \App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('edit', ['record' => $this->warehouseContext])),
        ];
    }

}
