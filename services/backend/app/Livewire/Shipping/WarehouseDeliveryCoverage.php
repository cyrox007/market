<?php

namespace App\Livewire\Shipping;

use App\Filament\Concerns\InteractsWithDeliveryCoverage;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class WarehouseDeliveryCoverage extends Component
{
    use InteractsWithDeliveryCoverage;

    public function mount(int $warehouseId): void
    {
        $this->setWarehouseContext($warehouseId);
    }

    public function render(): View
    {
        abort_unless(static::canAccess(), 403);

        return view('filament.shipping.delivery-coverage-map');
    }
}
