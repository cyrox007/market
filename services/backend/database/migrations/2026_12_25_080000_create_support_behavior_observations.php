<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Отдельные ограниченные выборки по уже существующему контексту обращения.
        Schema::table('support_conversations', function (Blueprint $table): void {
            $table->index(['owner_id', 'created_at', 'id'], 'support_behavior_owner_created');
            $table->index(['guest_digest', 'owner_id', 'created_at', 'id'], 'support_behavior_guest_created');
        });
        Schema::create('support_behavior_observations', function (Blueprint $table): void {
            $table->foreignId('conversation_id')->primary()->constrained('support_conversations')->cascadeOnDelete();
            // При штатном удалении переписки диагностический снимок также исчезает.
            $table->foreignId('message_id')->constrained('support_messages')->cascadeOnDelete();
            $table->string('source_type', 8);
            $table->unsignedSmallInteger('feature_version');
            $table->json('signals');
            // Required UTC TTL is supplied explicitly by the service; legacy TIMESTAMP
            // defaults must never assign or change the expiry on unrelated updates.
            $table->dateTime('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_behavior_observations');
        Schema::table('support_conversations', function (Blueprint $table): void {
            $table->dropIndex('support_behavior_owner_created');
            $table->dropIndex('support_behavior_guest_created');
        });
    }
};
