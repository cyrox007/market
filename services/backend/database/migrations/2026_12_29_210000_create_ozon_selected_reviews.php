<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ozon_selected_reviews', function (Blueprint $table): void {
            $table->id();
            $table->intOrBigIntBasedOnRelated('product_id', Schema::connection(null), 'products.id');
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $table->string('article');
            $table->string('article_key', 64)->index();
            $table->string('ozon_sku', 64);
            $table->string('source_published_at', 20);
            $table->unsignedTinyInteger('rating');
            $table->text('comment');
            $table->boolean('has_text');
            $table->string('fingerprint', 64)->unique();
            $table->text('rights_reference')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['product_id', 'approved_at', 'has_text']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ozon_selected_reviews');
    }
};
