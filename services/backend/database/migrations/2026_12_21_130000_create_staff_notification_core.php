<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_notification_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key', 160)->unique();
            $table->string('type', 80);
            $table->json('payload');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->index(['processed_at', 'failed_at', 'available_at'], 'staff_events_pending');
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->foreignId('staff_event_id')->nullable()->constrained('staff_notification_events')->cascadeOnDelete();
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->unique(['staff_event_id', 'notifiable_type', 'notifiable_id'], 'notifications_staff_recipient_unique');
            $table->timestamps();
        });
        Schema::create('staff_notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event_type', 80);
            $table->string('channel', 40);
            $table->boolean('enabled');
            $table->unique(['user_id', 'event_type', 'channel'], 'staff_preferences_unique');
        });
        Schema::create('staff_notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('notification_id')->constrained('notifications')->cascadeOnDelete();
            $table->string('channel', 40);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('skipped_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->unique(['notification_id', 'channel'], 'staff_deliveries_unique');
            $table->index(['sent_at', 'skipped_at', 'failed_at', 'available_at'], 'staff_deliveries_pending');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_notification_deliveries');
        Schema::dropIfExists('staff_notification_preferences');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('staff_notification_events');
    }
};
