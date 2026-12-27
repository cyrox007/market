<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', fn (Blueprint $table) => $table->json('pickup_opening_exceptions')->nullable());
        Schema::table('stores', fn (Blueprint $table) => $table->json('opening_exceptions')->nullable());
    }

    public function down(): void
    {
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('opening_exceptions'));
        Schema::table('warehouses', fn (Blueprint $table) => $table->dropColumn('pickup_opening_exceptions'));
    }
};
