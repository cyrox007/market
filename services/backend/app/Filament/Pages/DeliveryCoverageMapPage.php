<?php

namespace App\Filament\Pages;

use App\Models\Inventory\Warehouse;
use App\Services\Address\WarehouseAddressOptions;
use App\Services\Shipping\DeliveryCoverageMap;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Validator;

class DeliveryCoverageMapPage extends Page
{
    protected static ?string $navigationLabel = 'Карта логистики';
    protected static ?string $title = 'Карта логистики';
    protected static string|\UnitEnum|null $navigationGroup = 'Доставка';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map';
    protected static ?int $navigationSort = 40;
    protected string $view = 'filament.pages.delivery-coverage-map';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasAnyRole(['admin', 'super_admin']);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function regions(): array
    {
        abort_unless(static::canAccess(), 403);

        return app(WarehouseAddressOptions::class)->initial('regions', null);
    }

    public function warehouses(): array
    {
        abort_unless(static::canAccess(), 403);

        return Warehouse::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    public function coverage(string $regionId, ?int $warehouseId = null): array
    {
        abort_unless(static::canAccess(), 403);
        Validator::make(['region' => $regionId, 'warehouse' => $warehouseId], [
            'region' => 'required|string|max:128', 'warehouse' => 'nullable|integer|exists:warehouses,id',
        ])->validate();

        return app(DeliveryCoverageMap::class)->region($regionId, $warehouseId);
    }
}
