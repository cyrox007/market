<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->boolean('onec_price_locked')->default(false));
        Schema::table('onec_stock_refresh_states', function (Blueprint $table): void {
            $table->string('last_price_result', 32)->nullable();
            $table->dateTime('last_price_success_at')->nullable();
            $table->dateTime('priority_requested_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('onec_stock_refresh_states', fn (Blueprint $table) => $table->dropColumn(['last_price_result','last_price_success_at','priority_requested_at']));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('onec_price_locked'));
    }
};
