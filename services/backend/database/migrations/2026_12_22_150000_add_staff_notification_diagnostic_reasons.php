<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['staff_notification_events', 'staff_notification_deliveries'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                // Исторические причины не реконструируем из состояния или логов.
                $table->string('reason_code', 64)->nullable();
                $table->timestamp('reason_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['staff_notification_deliveries', 'staff_notification_events'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['reason_code', 'reason_at']));
        }
    }
};
