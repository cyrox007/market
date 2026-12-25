<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const FIELDS = [
        'organization_full_name','organization_short_name','organization_inn','organization_kpp','organization_ogrn','organization_okpo',
        'organization_legal_address','organization_factual_address','organization_postal_address','organization_director',
        'organization_bank_name','organization_bank_bik','organization_bank_account','organization_bank_correspondent_account',
    ];

    // Approved snapshot from the current public seller record, not from the former regional seller.
    private const PUBLISHED_SELLER = [
        'organization_full_name'=>'ООО «МЕБЕЛЬНЫЙ РАЙ»',
        'organization_inn'=>'4823025960',
        'organization_kpp'=>'482301001',
        'organization_ogrn'=>'1054800242639',
        'organization_okpo'=>'74018808',
        'organization_legal_address'=>'398007 г. Липецк, Ул.Римского-Корсакова, д.1а',
        'organization_director'=>'Шипулин Анатолий Николаевич',
        'organization_bank_name'=>'АО «РАЙФФАЙЗЕНБАНК»',
        'organization_bank_bik'=>'044525700',
        'organization_bank_account'=>'40702810400001453226',
        'organization_bank_correspondent_account'=>'30101810200000000700',
    ];

    public function up(): void
    {
        Schema::table('contact_settings', function (Blueprint $table): void {
            foreach (self::FIELDS as $field) {
                $table->string($field, str_ends_with($field,'_address') ? 500 : 255)->nullable();
            }
        });
        foreach (self::PUBLISHED_SELLER as $field=>$value) {
            DB::table('contact_settings')->where('id',1)->whereNull($field)->update([$field=>$value]);
        }
        // Separately confirmed online-store hours; do not overwrite a configured schedule.
        DB::table('contact_settings')->where('id',1)->whereNull('working_hours')->update([
            'working_hours'=>json_encode([['day'=>'Пн–Пт','hours'=>'9:00–18:00']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
        ]);
    }

    public function down(): void
    {
        Schema::table('contact_settings', fn(Blueprint $table) => $table->dropColumn(self::FIELDS));
    }
};
