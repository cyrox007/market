<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_notification_events', function (Blueprint $table): void {
            $table->dateTime('registered_at', 6)->nullable();
        });
        Schema::table('staff_notification_preferences', function (Blueprint $table): void {
            $table->dateTime('enabled_since', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('staff_notification_preferences', function (Blueprint $table): void {
            $table->dropColumn('enabled_since');
        });
        Schema::table('staff_notification_events', function (Blueprint $table): void {
            $table->dropColumn('registered_at');
        });
    }
};
