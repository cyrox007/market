<?php

namespace App\Filament\Pages;

use App\Models\Inventory\Warehouse;
use App\Services\Shipping\RegionalDeliveryPolicy;
use App\Services\Shipping\WarehouseCoverage;
use App\Services\Shipping\WarehouseDeliveryQuote;
use Filament\Pages\Page;
use Illuminate\Validation\ValidationException;

class DeliveryDiagnosticsPage extends Page
{
    protected static ?string $navigationLabel = 'Проверка доставки';
    protected static ?string $title = 'Диагностика доставки';
    protected static string|\UnitEnum|null $navigationGroup = 'Доставка';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calculator';
    protected static ?int $navigationSort = 43;
    protected static bool $shouldRegisterNavigation = false;
    protected string $view = 'filament.pages.delivery-diagnostics';

    public string $productId = '';
    public string $destinationId = '';
    public int $quantity = 1;
    public array $result = [];

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\Action::make('backToWarehouses')->label('К списку складов')
            ->icon('heroicon-o-arrow-left')->color('gray')
            ->url(fn () => \App\Filament\Resources\Shipping\Warehouses\WarehouseResource::getUrl('index'))];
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
        $this->validate([
            'productId' => 'required|integer|exists:products,id',
            'destinationId' => 'required|string|max:128',
            'quantity' => 'required|integer|min:1|max:100',
        ]);

        try {
            $quote = app(WarehouseDeliveryQuote::class)->calculate(
                trim($this->destinationId),
                [['product_id' => (int) $this->productId, 'quantity' => $this->quantity]],
                selection: ['preview' => true, 'allow_multi_warehouse' => true],
            );
            $destination = app(WarehouseCoverage::class)->destination(null, $quote['address']['address_snapshot'] ?? null);
            $policy = app(RegionalDeliveryPolicy::class);
            $priorities = $policy->priorities($destination);
            $this->result = [
                'zones' => $policy->matchingZones($destination)->pluck('name')->all(),
                'priorities' => collect($priorities)->map(fn ($id) => Warehouse::find($id)?->name ?? "Удалённый источник #{$id}")->all(),
                'selected' => $quote['selected']['warehouse_name'] ?? null,
                'options' => collect($quote['options'])->map(fn ($row) => [
                    'warehouse' => $row['warehouse_name'],
                    'direction' => $row['profile_name'] ?? 'Индивидуальное согласование',
                    'price' => $row['total_fulfillment_cost'],
                    'min' => $row['delivery_days_min'],
                    'max' => $row['delivery_days_max'],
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
