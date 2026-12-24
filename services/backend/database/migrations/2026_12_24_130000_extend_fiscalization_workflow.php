<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_settings', function (Blueprint $table): void {
            $table->id();
            $table->text('settings');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        Schema::create('fiscal_order_snapshots', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id')->primary();
            $table->text('snapshot');
        });
        Schema::create('fiscal_fulfillments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('stage', 16);
            $table->unsignedBigInteger('confirmed_by');
            $table->timestamp('confirmed_at');
            $table->unique(['order_id', 'stage']);
        });
        Schema::table('fiscal_receipts', function (Blueprint $table): void {
            $table->foreignId('supersedes_id')->nullable()->unique()->constrained('fiscal_receipts')->restrictOnDelete();
            $table->unsignedBigInteger('prepared_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_receipts', function (Blueprint $table): void {
            $table->dropForeign(['supersedes_id']);
            $table->dropUnique(['supersedes_id']);
        });
        Schema::table('fiscal_receipts', function (Blueprint $table): void {
            $table->dropColumn(['supersedes_id', 'prepared_by']);
        });
        Schema::dropIfExists('fiscal_fulfillments');
        Schema::dropIfExists('fiscal_order_snapshots');
        Schema::dropIfExists('fiscal_settings');
    }
};
