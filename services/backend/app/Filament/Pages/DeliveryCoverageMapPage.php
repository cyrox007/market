<?php

namespace App\Filament\Pages;

use App\Models\Inventory\Warehouse;
use App\Services\Address\WarehouseAddressOptions;
use App\Services\Shipping\DeliveryCoverageMap;
use App\Services\Shipping\DeliveryMapBulkEditor;
use Illuminate\Validation\ValidationException;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Validator;

class DeliveryCoverageMapPage extends Page
{
    protected static ?string $navigationLabel = 'Карта логистики';
    protected static ?string $title = 'Карта логистики';
    protected static string|\UnitEnum|null $navigationGroup = 'Доставка';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map';
    protected static ?int $navigationSort = 40;
    protected static bool $shouldRegisterNavigation = false;
    protected string $view = 'filament.pages.delivery-coverage-map';

    #[\Livewire\Attributes\Locked]
    public ?int $warehouseContext = null;

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if (request()->filled('warehouse')) {
            $id = request()->query('warehouse');
            abort_unless(is_string($id) && ctype_digit($id), 404);
            $this->warehouseContext = Warehouse::whereKey((int) $id)->where('is_active', true)->firstOrFail()->id;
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

        // Импортированные идентификаторы могут отличаться от legacy-кодов списка регионов.
        $imported = \App\Models\Shipping\DeliveryTerritoryBoundary::query()
            ->whereIn('id', \App\Models\Shipping\DeliveryTerritoryBoundary::query()->selectRaw('MIN(id)')->groupBy('region_external_id'))
            ->get(['region_external_id', 'hierarchy'])->groupBy('region_external_id')
            ->map(fn ($rows) => collect($rows->first()->hierarchy['path'])->firstWhere('kind', 'region')['label']
                ?? collect($rows->first()->hierarchy['path'])->firstWhere('kind', 'region')['name'] ?? $rows->first()->region_external_id)->all();

        return $imported + app(WarehouseAddressOptions::class)->initial('regions', null);
    }

    public function warehouses(): array
    {
        abort_unless(static::canAccess(), 403);

        return Warehouse::where('is_active', true)->when($this->warehouseContext !== null, fn ($query) => $query->whereKey($this->warehouseContext))->orderBy('name')->pluck('name', 'id')->all();
    }

    public function profiles(int $warehouseId): array
    {
        abort_unless(static::canAccess(), 403);

        abort_unless($this->warehouseContext === null || $warehouseId === $this->warehouseContext, 403);

        return Warehouse::whereKey($warehouseId)->where('is_active', true)->firstOrFail()
            ->deliveryProfiles()->active()->whereIn('coverage_type', ['locations', 'hybrid'])
            ->orderBy('name')->get(['id', 'name'])->map(fn ($profile) => ['id' => $profile->id, 'name' => $profile->name])->all();
    }

    public function previewBulk(array $input): array
    {
        abort_unless(static::canAccess(), 403);
        abort_unless($this->warehouseContext === null || (string) ($input['warehouse'] ?? '') === (string) $this->warehouseContext, 403);

        try {
            return ['ok' => true, ...app(DeliveryMapBulkEditor::class)->preview($input)];
        } catch (ValidationException $error) {
            return ['ok' => false, 'error' => $error->validator->errors()->first()];
        } catch (\RuntimeException $error) {
            report($error);

            return ['ok' => false, 'error' => 'Не удалось проверить настройки. Проверьте доступность справочника.'];
        }
    }

    public function applyBulk(array $input, string $token): array
    {
        abort_unless(static::canAccess(), 403);
        abort_unless($this->warehouseContext === null || (string) ($input['warehouse'] ?? '') === (string) $this->warehouseContext, 403);

        try {
            return ['ok' => true, ...app(DeliveryMapBulkEditor::class)->apply($input, $token)];
        } catch (ValidationException $error) {
            return ['ok' => false, 'error' => $error->validator->errors()->first()];
        } catch (\RuntimeException $error) {
            report($error);

            return ['ok' => false, 'error' => 'Настройки не сохранены. Повторите проверку.'];
        }
    }

    public function coverage(string $regionId, ?int $warehouseId = null): array
    {
        abort_unless(static::canAccess(), 403);
        abort_unless($this->warehouseContext === null || $warehouseId === $this->warehouseContext, 403);
        Validator::make(['region' => $regionId, 'warehouse' => $warehouseId], [
            'region' => 'required|string|max:128', 'warehouse' => 'nullable|integer|exists:warehouses,id',
        ])->validate();

        return app(DeliveryCoverageMap::class)->region($regionId, $warehouseId);
    }
}
