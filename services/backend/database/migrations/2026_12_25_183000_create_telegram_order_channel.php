<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('telegram_order_subjects', function (Blueprint $table): void {
            $table->id();
            $table->char('subject_digest',64)->unique();
            $table->unsignedBigInteger('bot_id');
            $table->string('profile',12);
            $table->text('destination')->nullable();
            $table->string('state',12)->default('off');
            $table->char('generation',64)->nullable();
            $table->unsignedBigInteger('after_event_id')->default(0);
            $table->timestamp('consented_at')->nullable();
            $table->timestamps();
        });
        Schema::create('telegram_order_bindings', function (Blueprint $table): void {
            $table->intOrBigIntBasedOnRelated('order_id', Schema::connection(null), 'orders.id')->primary();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained('telegram_order_subjects')->cascadeOnDelete();
            $table->index(['subject_id','order_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('telegram_order_bindings')->exists() || DB::table('telegram_order_subjects')->exists()
            || DB::table('customer_notification_deliveries')->where('channel','telegram')->exists()) {
            throw new \RuntimeException('Telegram order bindings or channel evidence exist.');
        }
        Schema::dropIfExists('telegram_order_bindings');
        Schema::dropIfExists('telegram_order_subjects');
    }
};
