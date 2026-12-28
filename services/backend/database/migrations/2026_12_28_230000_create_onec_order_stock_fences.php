<?php

use App\Services\Inventory\OneCOrderStockFence;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('onec_order_stock_fences')) {
            Schema::create('onec_order_stock_fences', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('warehouse_id');
                $table->unsignedBigInteger('product_id');
                $table->string('warehouse_external_id', 255)->nullable();
                $table->string('product_external_id', 255)->nullable();
                $table->string('movement_state', 16);
                $table->dateTime('recorded_at');
                $table->dateTime('confirmed_at')->nullable();
                $table->string('confirmation_reference', 191)->nullable();
                $table->unique(['order_id', 'warehouse_id', 'product_id'], 'onec_fence_order_pair');
                $table->index(['warehouse_id', 'product_id', 'confirmed_at'], 'onec_fence_pending_pair');
                $table->index(['warehouse_external_id', 'product_external_id', 'confirmed_at'], 'onec_fence_external_pair');
            });
        }
        // No API supplies a causal watermark for historical order movements.
        // Include all existing physical fulfillment snapshots, not only active orders.
        DB::table('orders')->select('id', 'fulfillment_snapshot')->whereNotNull('fulfillment_snapshot')
            ->chunkById(200, function ($orders): void {
                foreach ($orders as $order) {
                    $quote = json_decode($order->fulfillment_snapshot, true);
                    if (! is_array($quote) || ! in_array($quote['stock_state'] ?? null, ['reserved', 'consumed', 'released'], true)) {
                        continue;
                    }
                    foreach (app(OneCOrderStockFence::class)->pairs($quote) as [$warehouseId, $productId]) {
                        DB::table('onec_order_stock_fences')->insertOrIgnore([
                            'order_id' => $order->id, 'warehouse_id' => $warehouseId, 'product_id' => $productId,
                            ...app(OneCOrderStockFence::class)->externalPair($warehouseId, $productId),
                            'movement_state' => $quote['stock_state'], 'recorded_at' => now(),
                        ]);
                    }
                }
            });
        logger()->notice('1C order stock fence backfill', [
            'orders' => DB::table('onec_order_stock_fences')->distinct()->count('order_id'),
            'fences' => DB::table('onec_order_stock_fences')->count(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('onec_order_stock_fences');
    }
};
