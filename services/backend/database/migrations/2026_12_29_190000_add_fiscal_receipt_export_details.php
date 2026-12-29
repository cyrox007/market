<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->timestamp('bank_paid_at')->nullable());
        Schema::table('fiscal_receipts', function (Blueprint $table): void {
            foreach (['receipt_number_in_shift', 'shift_number', 'cash_register_number', 'fiscal_storage_number', 'fiscal_document_number', 'fiscal_sign'] as $field) {
                $table->string($field, 32)->nullable();
            }
        });
        // A bank can return several independent documents for one transaction.
        // Never replace Market's fiscal intent or its workflow state with them.
        Schema::create('sber_fiscal_documents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('payment_id')->index();
            $table->string('bank_order_id', 36);
            $table->string('provider_receipt_id', 36)->unique();
            $table->string('operation_id', 36)->nullable();
            $table->string('operation_type', 32)->nullable();
            $table->string('receipt_type', 32)->nullable();
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->string('issued_at_local', 19)->nullable();
            foreach (['receipt_number_in_shift', 'shift_number', 'cash_register_number', 'fiscal_storage_number', 'fiscal_document_number', 'fiscal_sign', 'ofd_inn'] as $field) {
                $table->string($field, 32)->nullable();
            }
            $table->text('receipt_url')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sber_fiscal_documents');
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('bank_paid_at'));
        Schema::table('fiscal_receipts', fn (Blueprint $table) => $table->dropColumn([
            'receipt_number_in_shift', 'shift_number', 'cash_register_number', 'fiscal_storage_number', 'fiscal_document_number', 'fiscal_sign',
        ]));
    }
};
