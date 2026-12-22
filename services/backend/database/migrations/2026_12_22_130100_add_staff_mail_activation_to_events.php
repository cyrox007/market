<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_notification_events', function (Blueprint $table): void {
            // Отсутствие эпохи у существующих событий не разрешает рассылку.
            $table->uuid('mail_activation_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('staff_notification_events', function (Blueprint $table): void {
            $table->dropColumn('mail_activation_id');
        });
    }
};
