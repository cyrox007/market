<?php

use App\Support\ProductRolePermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(fn () => ProductRolePermissions::apply());
    }

    public function down(): void
    {
        // Не отзываем индивидуально настроенные права при откате схемы.
    }
};
