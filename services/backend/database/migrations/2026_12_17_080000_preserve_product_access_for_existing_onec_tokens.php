<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('onec_orders_access_tokens')->select('id', 'abilities')->chunkById(100, function ($tokens): void {
            foreach ($tokens as $token) {
                $abilities = json_decode($token->abilities, true, flags: JSON_THROW_ON_ERROR);
                if (in_array('orders:read', $abilities, true) && ! in_array('products:read', $abilities, true)) {
                    $abilities[] = 'products:read';
                    DB::table('onec_orders_access_tokens')->where('id', $token->id)->update([
                        'abilities' => json_encode($abilities, JSON_THROW_ON_ERROR),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // New tokens may have been issued with products:read explicitly.
    }
};
