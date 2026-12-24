<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('fiscal_provider', 16)->nullable();
        });
        Schema::create('fiscal_handover_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id')->primary();
            $table->unsignedBigInteger('confirmed_by');
            $table->timestamp('confirmed_at');
        });
        Schema::create('fiscal_receipts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('payment_id')->index();
            $table->string('operation', 64)->unique();
            $table->string('provider', 16);
            $table->string('kind', 16);
            $table->string('state', 24);
            $table->unsignedBigInteger('amount_minor');
            $table->text('payload')->nullable();
            $table->string('provider_id')->nullable();
            $table->text('receipt_url')->nullable();
            $table->string('reason')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->unsignedSmallInteger('checks')->default(0);
            $table->timestamps();
            $table->index(['state', 'next_check_at']);
        });
        Schema::create('fiscal_receipt_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('fiscal_receipt_id')->constrained()->restrictOnDelete();
            $table->string('state', 24);
            $table->string('reason')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_receipt_events');
        Schema::dropIfExists('fiscal_receipts');
        Schema::dropIfExists('fiscal_handover_events');
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('fiscal_provider'));
    }
};
