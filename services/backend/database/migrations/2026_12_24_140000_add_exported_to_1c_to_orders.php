<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            // Исторические записи не подтверждаем догадками по статусам или отправке.
            $table->boolean('exported_to_1c')->default(false);
            $table->index(['exported_to_1c', 'id'], 'orders_onec_exported_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_onec_exported_id_index');
            $table->dropColumn('exported_to_1c');
        });
    }
};
