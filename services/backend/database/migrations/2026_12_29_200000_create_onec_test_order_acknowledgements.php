<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onec_test_order_acknowledgements', function (Blueprint $table): void {
            $table->string('number', 40)->primary();
            $table->boolean('exported_to_1c')->default(false);
            $table->boolean('payment_exported_to_1c')->default(false);
        });
        DB::table('onec_test_order_acknowledgements')->insert([
            ['number' => 'TEST-1C-20261229-001'],
            ['number' => 'TEST-1C-20261229-002'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('onec_test_order_acknowledgements');
    }
};
