<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_dialogues', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bot_id');
            $table->string('profile', 12);
            $table->unsignedBigInteger('chat_id');
            $table->unsignedBigInteger('revision')->default(0);
            $table->unsignedBigInteger('last_update_id')->default(0);
            $table->string('stage', 24)->default('idle');
            $table->timestamps();
            $table->unique(['bot_id', 'chat_id'], 'tg_dialog_bot_chat');
        });
        Schema::create('telegram_updates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bot_id');
            $table->unsignedBigInteger('update_id');
            // Required UTC dates are supplied by the application; DATETIME avoids
            // legacy MySQL 5.7 implicit TIMESTAMP defaults and ON UPDATE behavior.
            $table->dateTime('received_at');
            $table->unique(['bot_id', 'update_id'], 'tg_update_bot_id');
            $table->index('received_at');
        });
        Schema::create('telegram_callbacks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dialogue_id')->constrained('telegram_dialogues')->cascadeOnDelete();
            $table->char('digest', 64)->unique();
            $table->unsignedBigInteger('revision');
            $table->string('action', 24);
            $table->unsignedBigInteger('message_id')->nullable();
            $table->dateTime('expires_at')->index();
        });
        Schema::create('telegram_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dialogue_id')->constrained('telegram_dialogues')->cascadeOnDelete();
            $table->foreignId('update_record_id')->constrained('telegram_updates')->cascadeOnDelete();
            $table->unsignedBigInteger('revision');
            $table->string('method', 16);
            $table->text('parameters')->nullable();
            $table->string('state', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('available_at');
            $table->dateTime('expires_at');
            $table->timestamp('lease_until')->nullable();
            $table->char('lease_token', 36)->nullable();
            $table->string('reason', 48)->nullable();
            $table->timestamps();
            $table->unique(['update_record_id', 'method'], 'tg_reply_update_method');
            $table->index(['state', 'available_at'], 'tg_reply_available');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_replies');
        Schema::dropIfExists('telegram_callbacks');
        Schema::dropIfExists('telegram_updates');
        Schema::dropIfExists('telegram_dialogues');
    }
};
