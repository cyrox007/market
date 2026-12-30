<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ozon_rating_snapshots', function (Blueprint $table): void {
            $table->intOrBigIntBasedOnRelated('product_id', Schema::connection(null), 'products.id');
            $table->primary('product_id');
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $table->string('article');
            $table->string('ozon_sku', 24)->unique();
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedInteger('rating_count');
            $table->unsignedInteger('rating_sum');
            $table->json('distribution');
            $table->string('file_hash', 64);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('ozon_rating_snapshots') && DB::table('ozon_rating_snapshots')->exists()) {
            throw new \RuntimeException('Снимок содержит проверенные оценки; сначала выполните согласованное резервное копирование и очистку снимка.');
        }
        Schema::dropIfExists('ozon_rating_snapshots');
    }
};
