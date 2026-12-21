<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_transfer_rows', fn (Blueprint $table) => $table->index('applied_product_id', 'catalog_transfer_rows_applied_product_idx'));
    }

    public function down(): void
    {
        Schema::table('catalog_transfer_rows', fn (Blueprint $table) => $table->dropIndex('catalog_transfer_rows_applied_product_idx'));
    }
};
