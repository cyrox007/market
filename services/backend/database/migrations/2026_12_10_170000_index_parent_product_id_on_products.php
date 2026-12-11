<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('products', ['parent_product_id'])) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE products ADD INDEX products_parent_product_id_index (parent_product_id), ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table('products', fn ($table) => $table->index('parent_product_id'));
    }

    public function down(): void
    {
        if (Schema::hasIndex('products', 'products_parent_product_id_index')) {
            Schema::table('products', fn ($table) => $table->dropIndex('products_parent_product_id_index'));
        }
    }
};
