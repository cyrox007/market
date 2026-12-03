<?php

namespace App\Livewire\Shipping;

use App\Filament\Concerns\InteractsWithDeliveryDiagnostics;
use App\Models\Inventory\Warehouse;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class WarehouseDeliveryDiagnostics extends Component
{
    use InteractsWithDeliveryDiagnostics;

    public function mount(int $warehouseId): void
    {
        abort_unless(static::canAccess(), 403);
        $this->warehouseContext = Warehouse::whereKey($warehouseId)->where('is_active', true)->firstOrFail()->id;
    }

    public function render(): View
    {
        abort_unless(static::canAccess(), 403);

        return view('filament.shipping.delivery-diagnostics');
    }
}
