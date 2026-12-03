<?php

namespace App\Filament\Concerns;

use App\Models\Inventory\Warehouse;
use App\Services\Shipping\RegionalDeliveryPolicy;
use App\Services\Shipping\WarehouseCoverage;
use App\Services\Shipping\WarehouseDeliveryQuote;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait InteractsWithDeliveryDiagnostics
{
    #[Locked]
    public ?int $warehouseContext = null;

    public string $productId = '';
    public string $destinationId = '';
    public int $quantity = 1;

    #[Locked]
    public array $result = [];

    public function warehouseName(): ?string
    {
        abort_unless(static::canAccess(), 403);

        return $this->warehouseContext === null ? null : Warehouse::findOrFail($this->warehouseContext)->name;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['productId', 'destinationId', 'quantity'], true)) {
            $this->result = [];
            $this->resetErrorBag();
        }
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasAnyRole(['admin', 'super_admin']);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function calculate(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->result = [];
        $this->resetErrorBag();
        $this->validate([
            'productId' => 'required|integer|exists:products,id',
            'destinationId' => 'required|string|max:128',
            'quantity' => 'required|integer|min:1|max:100',
        ]);

        try {
            $quote = app(WarehouseDeliveryQuote::class)->calculate(
                trim($this->destinationId),
                [['product_id' => (int) $this->productId, 'quantity' => $this->quantity]],
                selection: ['preview' => true, 'allow_multi_warehouse' => $this->warehouseContext === null],
                diagnosticWarehouseId: $this->warehouseContext,
            );
            $destination = app(WarehouseCoverage::class)->destination(null, $quote['address']['address_snapshot'] ?? null);
            $policy = app(RegionalDeliveryPolicy::class);
            $priorities = $policy->priorities($destination);
            $this->result = [
                'zones' => $policy->matchingZones($destination)->pluck('name')->all(),
                'priorities' => collect($priorities)->map(fn ($id) => Warehouse::find($id)?->name ?? "Удалённый источник #{$id}")->all(),
                'selected' => $quote['selected']['warehouse_name'] ?? null,
                'estimate' => $quote['estimate'],
                'options' => collect($quote['options'])->map(fn ($row) => [
                    'warehouse' => $row['warehouse_name'],
                    'direction' => $row['profile_name'] ?? 'Индивидуальное согласование',
                    'price' => $row['total_fulfillment_cost'],
                    'min' => $row['delivery_days_min'],
                    'max' => $row['delivery_days_max'],
                    'requires_confirmation' => ($row['mode'] ?? null) === 'other_region' || ! empty($row['has_preorders']),
                ])->all(),
                'reason' => $quote['reason'] ?? null,
            ];
        } catch (ValidationException $error) {
            $this->addError('destinationId', $error->validator->errors()->first());
        } catch (\RuntimeException $error) {
            report($error);
            $this->addError('destinationId', 'Не удалось рассчитать доставку. Проверьте адресный справочник и журнал.');
        }
    }
}
