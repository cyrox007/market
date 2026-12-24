<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cache_locks', function (Blueprint $table): void {
            // Laravel DatabaseLock периодически удаляет истёкшие записи.
            // Индекс исключает полный обход активных lock, не меняет TTL.
            $table->index('expiration', 'cache_locks_expiration_idx');
        });
    }

    public function down(): void
    {
        Schema::table('cache_locks', function (Blueprint $table): void {
            $table->dropIndex('cache_locks_expiration_idx');
        });
    }
};
