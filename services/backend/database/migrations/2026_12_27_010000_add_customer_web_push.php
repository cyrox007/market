<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_notification_deliveries', function (Blueprint $table): void {
            $table->string('recipient_key', 64)->default('legacy');
            $table->unique(['event_id', 'channel', 'recipient_key'], 'customer_delivery_recipient_unique');
        });
        Schema::table('customer_notification_deliveries', fn (Blueprint $table) => $table->dropUnique(['event_id', 'channel']));
        Schema::table('users', fn (Blueprint $table) => $table->unsignedInteger('push_consent_revision')->default(0));
        Schema::create('customer_push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_digest', 64)->unique();
            $table->string('endpoint_digest', 64)->unique();
            $table->string('generation', 64)->unique();
            $table->string('vapid_digest', 64);
            $table->text('endpoint');
            $table->text('public_key');
            $table->text('auth_token');
            $table->dateTime('expires_at')->index();
            $table->dateTime('consented_at');
            $table->timestamps();
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('customer_push_subscriptions')->exists() || DB::table('customer_notification_deliveries')->where('channel', 'web_push')->exists()) {
            throw new \RuntimeException('Web Push data exists; disable the channel and reconcile before rolling back.');
        }
        Schema::table('customer_notification_deliveries', fn (Blueprint $table) => $table->unique(['event_id', 'channel']));
        Schema::table('customer_notification_deliveries', function (Blueprint $table): void {
            $table->dropUnique('customer_delivery_recipient_unique');
            $table->dropColumn('recipient_key');
        });
        Schema::dropIfExists('customer_push_subscriptions');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('push_consent_revision'));
    }
};
