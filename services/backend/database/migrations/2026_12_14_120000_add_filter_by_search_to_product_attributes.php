<?php

use App\Services\Product\AttributeFilterSearch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_attributes', function (Blueprint $table): void {
            $table->boolean('filter_by_search')->default(false);
        });
        app(AttributeFilterSearch::class)->sync();
        DB::table('product_attributes')->where('slug', 'rich-kontent-json')->update(['is_filterable' => false]);
    }

    public function down(): void
    {
        Schema::table('product_attributes', function (Blueprint $table): void {
            $table->dropColumn('filter_by_search');
        });
    }
};
