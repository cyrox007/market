<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_notification_deliveries', function (Blueprint $table): void {
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->timestamp('attempt_started_at')->nullable();
            $table->timestamp('uncertain_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('staff_notification_deliveries', function (Blueprint $table): void {
            $table->dropColumn(['lease_token', 'lease_until', 'attempt_started_at', 'uncertain_at']);
        });
    }
};
