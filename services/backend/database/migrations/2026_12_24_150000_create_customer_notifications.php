<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_notification_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key', 120)->unique();
            $table->string('type', 60);
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->foreignId('owner_id')->nullable()->constrained('users')->cascadeOnDelete();
            // Vanilo использует INT UNSIGNED; учитываем фактический тип связанного поля.
            $table->intOrBigIntBasedOnRelated('order_id', Schema::connection(null), 'orders.id')->nullable();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('body', 500);
            $table->string('old_status', 32)->nullable();
            $table->string('new_status', 32)->nullable();
            // Required UTC dates are supplied by the application; DATETIME avoids
            // legacy MySQL 5.7 implicit TIMESTAMP defaults and ON UPDATE behavior.
            $table->dateTime('occurred_at');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['owner_id', 'id']);
            $table->index(['owner_id', 'read_at', 'id'], 'customer_notification_unread_index');
        });
        Schema::create('customer_notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained('customer_notification_events')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('contact_digest', 64)->nullable();
            $table->string('state', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('available_at');
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->timestamp('attempt_started_at')->nullable();
            $table->string('reason', 60)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['event_id', 'channel']);
            $table->index(['state', 'available_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_notification_deliveries');
        Schema::dropIfExists('customer_notification_events');
    }
};
