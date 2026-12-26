<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('private_price_links', fn (Blueprint $t) => $t->boolean('is_prepared')->default(false));
        Schema::create('private_price_link_items', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('private_price_link_id')->constrained('private_price_links')->cascadeOnDelete();
            $t->intOrBigIntBasedOnRelated('product_id', Schema::connection(null), 'products.id')->nullable();
            $t->foreign('product_id', 'prepared_offer_item_product_fk')->references('id')->on('products')->nullOnDelete();
            $t->decimal('price', 14, 2);
            $t->unsignedInteger('quantity');
            $t->unsignedInteger('position');
            $t->unique(['private_price_link_id', 'product_id'], 'prepared_offer_unique_sku');
        });
    }

    public function down(): void
    {
        // Do not turn a prepared offer into a valid legacy single-SKU token.
        if (DB::table('private_price_links')->where('is_prepared', true)->exists()) {
            throw new RuntimeException('Удалите или архивируйте новые подготовленные предложения до отката миграции.');
        }
        Schema::dropIfExists('private_price_link_items');
        Schema::table('private_price_links', fn (Blueprint $t) => $t->dropColumn('is_prepared'));
    }
};
