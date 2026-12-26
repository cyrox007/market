<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_dialogues', function (Blueprint $table) {
            $table->text('checkout_context')->nullable();
            $table->timestamp('checkout_expires_at')->nullable()->index();
            $table->string('last_order_number', 40)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('telegram_dialogues')->whereNotNull('checkout_context')->orWhereNotNull('last_order_number')->exists()) {
            throw new \RuntimeException('Telegram checkout context or order reference exists; rollback requires review.');
        }
        Schema::table('telegram_dialogues', function (Blueprint $table) {
            $table->dropIndex(['checkout_expires_at']);
            $table->dropColumn(['checkout_context', 'checkout_expires_at', 'last_order_number']);
        });
    }
};
