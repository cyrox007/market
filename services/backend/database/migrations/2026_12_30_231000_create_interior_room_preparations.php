<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interior_room_preparations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('key_hash', 64);
            $table->string('fingerprint', 64);
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('media_id');
            $table->string('reference_sha256', 64);
            $table->string('room_sha256', 64);
            $table->unsignedInteger('room_width');
            $table->unsignedInteger('room_height');
            $table->unsignedInteger('room_bytes');
            $table->string('consent_version', 48);
            $table->dateTime('consented_at');
            $table->string('status', 24);
            $table->string('failure_code', 32)->nullable();
            $table->boolean('cleanup_pending')->default(false);
            $table->unsignedTinyInteger('dispatch_attempts')->default(0);
            $table->dateTime('next_dispatch_at')->nullable();
            $table->dateTime('expires_at')->index();
            $table->timestamps();
            $table->unique(['user_id', 'key_hash'], 'interior_room_owner_key_unique');
            $table->index(['status', 'next_dispatch_at'], 'interior_room_dispatch_idx');
            $table->index(['user_id', 'created_at'], 'interior_room_owner_created_idx');
        });
    }

    public function down(): void
    {
        // The private bytes have a lifecycle independent of SQL rollback. Do not orphan them.
        if (DB::table('interior_room_preparations')->exists()) {
            throw new \RuntimeException('Удалите или дождитесь истечения всех подготовок комнаты штатной очисткой перед откатом.');
        }
        Schema::dropIfExists('interior_room_preparations');
    }
};
