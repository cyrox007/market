<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_service_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('service_tariffs');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::table('warehouse_delivery_profiles', function (Blueprint $table) {
            $table->foreignId('delivery_service_profile_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_delivery_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_service_profile_id');
        });
        Schema::dropIfExists('delivery_service_profiles');
    }
};
