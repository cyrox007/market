<?php

namespace App\Filament\Support;

use App\Models\Product\Product;
use App\Services\Audit\ActivityAudit;
use App\Services\Product\ProductAggregateVersion;
use App\Services\Product\StaleProductAggregate;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait GuardsProductAggregate
{
    /** Один снимок на вид действия; вложенное создание справочника не заменяет снимок редактора. */
    #[Locked]
    public array $openedAggregateVersions = [];

    #[Locked]
    public array $openedAggregateRecordIds = [];

    /** Только состояние текущего запроса; не передаётся браузеру. */
    protected array $aggregateBefore = [];

    private function aggregateScope(string $action, Product $root, Product $offer): string
    {
        return match ($action) {
            'editKitComposition', 'bundlePrice', 'toggleBundle', 'attachSku', 'editQuantity', 'removeSku', 'addGroup', 'removeGroup' => 'kit',
            default => $root->is($offer) ? 'root' : 'offer',
        };
    }

    protected function rememberAggregate(string $action, ?Product $offer = null): void
    {
        $root = $this->getOwnerRecord();
        $offer ??= $root;
        Gate::authorize('update', $root);
        Gate::authorize('update', $offer);
        try {
            $this->openedAggregateVersions[$action] = app(ProductAggregateVersion::class)->capture($root, $offer, $this->aggregateScope($action, $root, $offer));
            $this->openedAggregateRecordIds[$action] = (int) $offer->getKey();
        } catch (StaleProductAggregate $error) {
            Notification::make()->title('Карточка изменилась после открытия')->warning()->send();
            $this->getMountedAction()?->cancel();
            throw $error;
        }
        Gate::authorize('update', $root);
        Gate::authorize('update', $offer);
    }

    protected function guardAggregate(string $action, string $field, ?Product $offer = null): void
    {
        $root = $this->getOwnerRecord();
        $offer ??= $root;
        Gate::authorize('update', $root);
        Gate::authorize('update', $offer);
        $schema = $this->getMountedActionSchema();
        $ids = [];
        $rawState = $schema?->getRawState() ?? [];
        foreach ($rawState as $key => $value) {
            if (str_starts_with((string) $key, 'sku_') || in_array($key, ['component_product_id', 'component_group_id'], true)) {
                if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0) {
                    $ids[] = (int) $value;
                }
            }
        }
        if ($action === 'attachExisting') {
            foreach (($rawState['items'] ?? []) as $item) {
                $id = $item['product_id'] ?? null;
                if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
        }
        try {
            $this->aggregateBefore[$action] = app(ProductAggregateVersion::class)->assertCurrent($root, $offer, $this->openedAggregateVersions[$action] ?? '', array_values(array_unique($ids)), $this->aggregateScope($action, $root, $offer));
        } catch (StaleProductAggregate $error) {
            Notification::make()->title('Карточка изменилась после открытия')
                ->body('Ваши данные сохранены в форме. Откройте актуальную карточку в другой вкладке и сравните изменения.')
                ->warning()->persistent()->send();
            $path = $schema?->getStatePath();
            if (! filled($path)) {
                $this->getMountedAction()?->halt(shouldRollBackDatabaseTransaction: true);
            }
            throw ValidationException::withMessages([
                filled($path) ? $path.'.'.$field : $field => 'Карточка изменилась. Сравните с актуальной версией перед сохранением.',
            ]);
        }
        Gate::authorize('update', $root);
        Gate::authorize('update', $offer);
    }
    protected function auditAggregate(string $action, ?Product $offer = null): void
    {
        $root = $this->getOwnerRecord();
        $offer ??= $root;
        if (! isset($this->aggregateBefore[$action])) {
            return;
        }
        $audit = app(ActivityAudit::class);
        if (! $audit->enabled()) {
            return;
        }
        $fields = app(ProductAggregateVersion::class)->changes($root, $offer, $this->aggregateBefore[$action], $this->aggregateScope($action, $root, $offer));
        if ($fields !== []) {
            $audit->staffProductAggregateChanged($offer, $fields);
        }
    }
}
