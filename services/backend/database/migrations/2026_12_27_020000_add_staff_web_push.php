<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_notification_events', fn (Blueprint $table) => $table->uuid('web_push_activation_id')->nullable());
        Schema::table('staff_notification_deliveries', function (Blueprint $table): void {
            $table->string('recipient_key', 64)->default('legacy');
            $table->unique(['notification_id', 'channel', 'recipient_key'], 'staff_delivery_recipient_unique');
        });
        Schema::table('staff_notification_deliveries', fn (Blueprint $table) => $table->dropUnique('staff_deliveries_unique'));
        Schema::table('users', fn (Blueprint $table) => $table->unsignedInteger('staff_push_consent_revision')->default(0));
        Schema::create('staff_push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_digest',64)->unique();
            $table->string('endpoint_digest',64)->unique();
            $table->string('generation',64)->unique();
            $table->uuid('activation_id');
            $table->string('vapid_digest',64);
            $table->text('endpoint'); $table->text('public_key'); $table->text('auth_token');
            $table->dateTime('expires_at')->index();
            $table->dateTime('consented_at',6);
            $table->timestamps();
            $table->index(['user_id','expires_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('staff_push_subscriptions')->exists() || DB::table('staff_notification_deliveries')->where('channel','web_push')->exists()) {
            throw new \RuntimeException('Staff Push data exists; disable the channel and reconcile before rollback.');
        }
        Schema::table('staff_notification_deliveries', fn (Blueprint $table) => $table->unique(['notification_id','channel'],'staff_deliveries_unique'));
        Schema::table('staff_notification_deliveries', function(Blueprint $table): void {
            $table->dropUnique('staff_delivery_recipient_unique'); $table->dropColumn('recipient_key');
        });
        Schema::dropIfExists('staff_push_subscriptions');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('staff_push_consent_revision'));
        Schema::table('staff_notification_events', fn (Blueprint $table) => $table->dropColumn('web_push_activation_id'));
    }
};
