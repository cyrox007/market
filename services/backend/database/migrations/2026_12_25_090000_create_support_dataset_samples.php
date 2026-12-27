<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_dataset_samples', function (Blueprint $table): void {
            $table->foreignId('conversation_id')->primary()->constrained('support_conversations')->cascadeOnDelete();
            $table->string('purpose', 24);
            $table->string('safety', 24);
            $table->string('reason', 24);
            $table->string('partition', 12);
            $table->unsignedSmallInteger('dataset_version');
            $table->unsignedBigInteger('revision');
            $table->unsignedBigInteger('source_message_id');
            $table->json('signals')->nullable();
            // Required UTC TTL is supplied explicitly by the service; legacy TIMESTAMP
            // defaults must never assign or change the expiry on unrelated updates.
            $table->dateTime('expires_at')->index();
            $table->timestamps();
            $table->index(['dataset_version', 'partition', 'expires_at'], 'support_dataset_partition_expiry_idx');
        });
    }

    public function down(): void
    {
        // Curated audit entries belong solely to this dataset; legacy decisions remain untouched.
        \Illuminate\Support\Facades\DB::table('support_moderation_actions')->where('action', 'dataset_label')->delete();
        \Illuminate\Support\Facades\DB::table('support_classifier_state')->where('id', 2)->delete();
        Schema::dropIfExists('support_dataset_samples');
    }
};
