<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interior_room_preparations', function (Blueprint $table): void {
            $table->string('generation_scope', 64)->nullable();
            $table->string('generation_status', 24)->nullable();
            $table->dateTime('generation_next_at')->nullable();
            $table->unsignedSmallInteger('generation_polls')->default(0);
            $table->uuid('generation_dispatch_token')->nullable();
            $table->unsignedTinyInteger('generation_dispatch_attempts')->default(0);
            $table->string('result_sha256', 64)->nullable();
            $table->unsignedInteger('result_bytes')->nullable();
            $table->index(['generation_status', 'generation_next_at'], 'interior_generation_dispatch_idx');
        });
        // Independent, non-personal attempt ledger: deletion of a customer's photo must not refund a billable slot.
        Schema::create('interior_generation_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('fingerprint', 64);
            $table->string('provider_scope', 64);
            $table->date('budget_day');
            $table->unsignedSmallInteger('budget_slot');
            $table->string('state', 16);
            $table->uuid('task_id')->nullable();
            $table->timestamps();
            $table->unique(['budget_day', 'budget_slot'], 'interior_generation_budget_unique');
            $table->unique(['provider_scope', 'task_id'], 'interior_generation_provider_task_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('interior_generation_attempts')->exists() || DB::table('interior_room_preparations')->whereNotNull('generation_scope')->exists()) {
            throw new \RuntimeException('Откат генерации возможен после штатной очистки фото и завершения срока учёта попыток.');
        }
        Schema::dropIfExists('interior_generation_attempts');
        Schema::table('interior_room_preparations', function (Blueprint $table): void {
            $table->dropIndex('interior_generation_dispatch_idx');
            $table->dropColumn(['generation_scope', 'generation_status', 'generation_next_at', 'generation_polls', 'generation_dispatch_token', 'generation_dispatch_attempts', 'result_sha256', 'result_bytes']);
        });
    }
};
