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
            $table->unsignedBigInteger('region_id')->nullable();
            $table->unsignedInteger('cart_id')->nullable()->unique('tg_dialog_cart');
            $table->foreign('cart_id', 'tg_dialog_cart_fk')->references('id')->on('carts')->nullOnDelete();
            $table->char('reservation_owner', 64)->nullable()->unique('tg_dialog_reservation');
            $table->text('context')->nullable();
        });
        Schema::table('telegram_callbacks', fn (Blueprint $table) => $table->text('arguments')->nullable());
    }

    public function down(): void
    {
        if (DB::table('telegram_dialogues')->whereNotNull('cart_id')->exists()) {
            throw new \RuntimeException('Telegram carts exist; preserve and reconcile them before rollback.');
        }
        Schema::table('telegram_callbacks', fn (Blueprint $table) => $table->dropColumn('arguments'));
        Schema::table('telegram_dialogues', function (Blueprint $table) {
            $table->dropForeign(DB::connection()->getDriverName() === 'sqlite' ? ['cart_id'] : 'tg_dialog_cart_fk');
            $table->dropUnique('tg_dialog_cart');
            $table->dropUnique('tg_dialog_reservation');
            $table->dropColumn(['region_id', 'cart_id', 'reservation_owner', 'context']);
        });
    }
};
