<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->boolean('payment_exported_to_1c')->nullable()->default(false);
            $table->index(['payment_exported_to_1c', 'id'], 'orders_onec_payment_exported_id_index');
        });
        // Existing accepted orders cannot be marked payment-accepted by inference.
        // Preserve them as unknown, outside the new pending stream until reconciled.
        DB::table('orders')->where('exported_to_1c', true)->update(['payment_exported_to_1c' => null]);
    }

    public function down(): void
    {
        if (DB::table('orders')->where('payment_exported_to_1c', true)->exists()) {
            throw new RuntimeException('Payment acknowledgements exist; reconcile before rollback.');
        }
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_onec_payment_exported_id_index');
            $table->dropColumn('payment_exported_to_1c');
        });
    }
};
