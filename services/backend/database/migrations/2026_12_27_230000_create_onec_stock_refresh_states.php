<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('onec_stock_refresh_states', function (Blueprint $table): void {
            $table->intOrBigIntBasedOnRelated('product_id', Schema::connection(null), 'products.id')->primary();
            $table->foreign('product_id', 'onec_stock_refresh_product_fk')->references('id')->on('products')->cascadeOnDelete();
            $table->string('external_id',255);
            $table->dateTime('last_attempt_at');
            $table->dateTime('last_success_at')->nullable();
            $table->dateTime('next_attempt_at')->index();
            $table->unsignedSmallInteger('failure_count')->default(0);
            $table->string('last_result',32);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onec_stock_refresh_states');
    }
};
