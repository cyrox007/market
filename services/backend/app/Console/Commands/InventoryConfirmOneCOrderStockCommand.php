<?php

namespace App\Console\Commands;

use App\Models\Inventory\ProductWarehouseStock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class InventoryConfirmOneCOrderStockCommand extends Command
{
    protected $signature = 'inventory:confirm-1c-order-stock {warehouse : Actual source warehouse ID} {product : SKU ID} {--quantity= : Independently confirmed current 1C quantity} {--reference= : Reconciliation evidence reference}';

    protected $description = 'Clear terminal order stock fences after verified 1C inventory reconciliation; never changes quantities';

    public function handle(): int
    {
        $prefix = 'catalog_import.config.svetofor_1c.';
        if (config($prefix.'stock_auto_enabled') || config($prefix.'legacy_catalog_sync_enabled')) {
            $this->error('Disable stock writers and drain in-flight tasks before reconciliation.');
            return self::FAILURE;
        }
        $warehouse = filter_var($this->argument('warehouse'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $product = filter_var($this->argument('product'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $rawQuantity = $this->option('quantity');
        $reference = trim((string) $this->option('reference'));
        if (!$warehouse || !$product || !is_string($rawQuantity) || !preg_match('/^\d{1,9}$/D', $rawQuantity) || $reference === '' || mb_strlen($reference) > 191) {
            $this->error('Specify a verified whole quantity and evidence reference.');
            return self::FAILURE;
        }
        if (!$this->confirm('Confirm all local terminal movements for this exact source and SKU are included in the observed 1C stock, and all prior stock requests are drained?')) {
            return self::FAILURE;
        }
        $lock = Cache::lock('onec-stock-product:'.$product, 900);
        if (!$lock->get()) {
            $this->error('Stock refresh is in progress.');
            return self::FAILURE;
        }
        try {
            $confirmed = DB::transaction(function () use ($warehouse, $product, $rawQuantity, $reference): int {
                $stock = ProductWarehouseStock::where('warehouse_id', $warehouse)->where('product_id', $product)->lockForUpdate()->firstOrFail();
                if ((float) $stock->quantity !== (float) $rawQuantity) {
                    throw new \RuntimeException('Verified 1C and local quantities differ; reconcile first without clearing fences.');
                }
                $pending = DB::table('onec_order_stock_fences')->where('warehouse_id', $warehouse)
                    ->where('product_id', $product)->whereNull('confirmed_at')->lockForUpdate()->get(['id', 'order_id', 'movement_state', 'warehouse_external_id', 'product_external_id']);
                $pair = app(\App\Services\Inventory\OneCOrderStockFence::class)->externalPair($warehouse, $product);
                if ($pending->contains(fn ($row) => $row->warehouse_external_id !== $pair['warehouse_external_id'] || $row->product_external_id !== $pair['product_external_id'])) {
                    throw new \RuntimeException('External source or SKU identity changed; reconcile the original mapping before confirming.');
                }
                $terminalOrders = DB::table('orders')->whereIn('id', $pending->pluck('order_id'))
                    ->whereIn('status', ['delivered', 'cancelled'])->pluck('status', 'id');
                $ids = $pending->filter(fn ($row) => isset($terminalOrders[$row->order_id]))->pluck('id');
                return DB::table('onec_order_stock_fences')->whereIn('id', $ids)->update([
                    'confirmed_at' => now(), 'confirmation_reference' => $reference,
                ]);
            }, 3);
            $this->info("Confirmed terminal movement fences: $confirmed. Active fences remain unchanged.");
            return self::SUCCESS;
        } catch (\RuntimeException|\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
