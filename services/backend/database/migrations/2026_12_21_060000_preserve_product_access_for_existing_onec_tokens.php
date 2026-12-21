<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'onec_orders_access_tokens';

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'ability_version')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->unsignedTinyInteger('ability_version')->default(1);
            });
        }

        DB::table(self::TABLE)->where('ability_version', 1)->select('id', 'abilities')
            ->chunkById(100, function ($tokens): void {
                foreach ($tokens as $token) {
                    $update = ['ability_version' => 2];
                    $abilities = json_decode($token->abilities);
                    if (in_array($abilities, [
                        ['orders:read'],
                        ['orders:read', 'orders:status:write'],
                        ['orders:status:write', 'orders:read'],
                    ], true)) {
                        $abilities[] = 'products:read';
                        $update['abilities'] = json_encode($abilities, JSON_THROW_ON_ERROR);
                    }

                    // Не трогаем срок, отзыв, секрет и журнал. Не изменяем строку,
                    // если она уже обработана предыдущим запуском.
                    DB::table(self::TABLE)->where('id', $token->id)->where('ability_version', 1)->update($update);
                }
            });
    }

    public function down(): void
    {
        // Права и версия остаются: автоматическое удаление может отозвать
        // явно выданный доступ, а повтор up не должен расширять новые токены.
    }
};
