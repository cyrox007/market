<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('source', 16)->default('web');
        });
    }

    public function down(): void
    {
        if (DB::table('orders')->where('source', '!=', 'web')->exists()) {
            throw new \RuntimeException('Cannot discard an existing non-web order source.');
        }
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
