<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_delivery_profiles', function (Blueprint $table) {
            $table->json('territory_overrides')->nullable();
        });
        Schema::table('delivery_zones', function (Blueprint $table) {
            $table->boolean('blocks_delivery')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_delivery_profiles', fn (Blueprint $table) => $table->dropColumn('territory_overrides'));
        Schema::table('delivery_zones', fn (Blueprint $table) => $table->dropColumn('blocks_delivery'));
    }
};
