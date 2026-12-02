<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('directory_territories');
            $table->json('warehouse_priorities');
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::table('warehouse_delivery_profiles', function (Blueprint $table) {
            $table->foreignId('delivery_zone_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_delivery_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_zone_id');
        });
        Schema::dropIfExists('delivery_zones');
    }
};
