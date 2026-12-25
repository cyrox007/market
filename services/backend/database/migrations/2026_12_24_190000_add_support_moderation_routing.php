<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_conversations', function (Blueprint $table): void {
            $table->string('moderation_state', 20)->default('normal');
            $table->unsignedInteger('moderation_generation')->default(0);
            $table->json('moderation_reason_codes')->nullable();
            $table->timestamp('review_started_at')->nullable();
            $table->timestamp('review_escalated_at')->nullable();
            $table->index(['moderation_state','state','last_message_at','id'], 'support_moderation_queue');
            $table->index(['moderation_state','review_escalated_at','review_started_at','id'], 'support_review_sla');
        });
        Schema::table('support_moderation_actions', fn(Blueprint $table) => $table->json('reason_codes')->nullable());
        // Старое предупреждение не является подтверждением изоляции.
        DB::table('support_conversations')->where('review_required', true)->where('state','!=','spam')->update(['moderation_state'=>'warning']);
        DB::table('support_conversations')->where('state','spam')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('support_conversations')->where('id',$row->id)->update([
                    'moderation_state'=>'quarantine','moderation_generation'=>1,
                    'state'=>in_array($row->previous_state,['new','in_progress','closed'],true) ? $row->previous_state : 'new',
                    'review_required'=>false,
                ]);
            }
        });
    }

    public function down(): void
    {
        DB::table('support_conversations')->where('moderation_state','quarantine')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('support_conversations')->where('id',$row->id)->update(['previous_state'=>$row->state,'state'=>'spam']);
            }
        });
        DB::table('support_conversations')->whereIn('moderation_state',['warning','review'])->update(['review_required'=>true]);
        Schema::table('support_moderation_actions', fn(Blueprint $table) => $table->dropColumn('reason_codes'));
        Schema::table('support_conversations', function (Blueprint $table): void {
            $table->dropIndex('support_moderation_queue');
            $table->dropIndex('support_review_sla');
            $table->dropColumn(['moderation_state','moderation_generation','moderation_reason_codes','review_started_at','review_escalated_at']);
        });
    }
};
