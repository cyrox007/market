<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_conversations', function (Blueprint $table): void {
            // Контакт хранится зашифрованным, не является идентификатором сеанса.
            $table->text('guest_contact')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_conversations', fn (Blueprint $table) => $table->dropColumn('guest_contact'));
    }
};
