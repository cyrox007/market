<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsletter_subscribers', function (Blueprint $table): void {
            $table->string('consent_source', 24)->nullable();
            $table->timestamp('consent_requested_at')->nullable();
            $table->timestamp('consent_confirmed_at')->nullable();
            $table->uuid('confirmation_id')->nullable()->unique();
            $table->timestamp('confirmation_expires_at')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('newsletter_subscribers', function (Blueprint $table): void {
            $table->dropUnique(['confirmation_id']);
            $table->dropColumn(['consent_source', 'consent_requested_at', 'consent_confirmed_at', 'confirmation_id', 'confirmation_expires_at']);
        });
    }
};
