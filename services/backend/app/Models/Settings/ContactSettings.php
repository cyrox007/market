<?php

namespace App\Models\Settings;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ContactSettings extends Model
{
    use HasFactory;

    public const PUBLISHED_SELLER = [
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
    public const ONLINE_STORE_HOURS = [['day'=>'Пн–Пт','hours'=>'9:00–18:00']];
    public const ORGANIZATION_FIELDS = [
        'organization_full_name','organization_short_name','organization_inn','organization_kpp','organization_ogrn','organization_okpo',
        'organization_legal_address','organization_factual_address','organization_postal_address','organization_director',
        'organization_bank_name','organization_bank_bik','organization_bank_account','organization_bank_correspondent_account',
    ];
    // The existing public legal document snapshot is independent of these settings.
    public const PUBLIC_ORGANIZATION_FIELDS = [
        'organization_full_name','organization_short_name','organization_inn','organization_kpp','organization_ogrn','organization_okpo',
        'organization_legal_address','organization_factual_address','organization_postal_address','organization_director',
    ];
    public const CONTACT_PURPOSES = [
        'general'=>'Общие вопросы','orders'=>'Заказы и консультации','delivery'=>'Доставка и сервис',
        'claims'=>'Возвраты и претензии','privacy'=>'Персональные данные','hr'=>'Кадры','purchasing'=>'Закупки','rental'=>'Аренда',
    ];

    protected $fillable = [
        ...self::ORGANIZATION_FIELDS,
        'company_name',
        'home_meta_title',
        'address',
        'phones',
        'emails',
        'social_networks',
        'map_embed',
        'working_hours',
    ];

    protected $casts = [
        'phones' => 'array',
        'emails' => 'array',
        'social_networks' => 'array',
        'working_hours' => 'array',
    ];

    /** Additive selection over the current list; no guessed addresses or numbers. */
    public function primaryContact(string $field): ?string
    {
        return $this->selectContact($field,null);
    }

    /** Exact department only; callers choose explicitly whether a generic fallback is appropriate. */
    public function contactForPurpose(string $field,string $purpose): ?string
    {
        return isset(self::CONTACT_PURPOSES[$purpose])?$this->selectContact($field,$purpose):null;
    }

    private function selectContact(string $field,?string $purpose): ?string
    {
        if (! in_array($field,['phones','emails'],true)) { return null; }
        $key=$field==='phones'?'phone':'email';
        $first=null; $primary=null;
        $rows=$this->getAttribute($field);
        if (!is_array($rows)) { return null; }
        foreach ($rows as $row) {
            $value=is_array($row)?($row[$key]??null):$row;
            if (! self::validContact($key,$value)) { continue; }
            $tag=is_array($row)?($row['purpose']??null):null;
            $explicit=is_array($row)&&($row['is_primary']??false)===true;
            if ($purpose!==null && $tag!==$purpose) { continue; }
            if ($purpose===null && ! $explicit && !in_array($tag,[null,'','general','orders'],true)) { continue; }
            $value=trim($value);
            $first??=$value;
            if ($explicit) { $primary??=$value; }
        }
        return $primary??$first;
    }

    public static function validContact(string $key,mixed $value): bool
    {
        if (! is_string($value) || trim($value)==='' || strlen($value)>255) { return false; }
        if ($key==='email') { return (bool)filter_var(trim($value),FILTER_VALIDATE_EMAIL); }
        return $key==='phone' && preg_match('/^[+0-9() .\-]+$/D',trim($value))===1 && PhoneNumber::isValidRu(PhoneNumber::normalize($value));
    }

    /** Strict public allowlist. Banking/other admin settings are not added to public API. */
    public function publicOrganization(): array
    {
        $result=[];
        foreach (self::PUBLIC_ORGANIZATION_FIELDS as $field) {
            $value=$this->getAttribute($field);
            $result[substr($field,strlen('organization_'))]=is_string($value) && trim($value)!=='' ? trim($value) : null;
        }
        return $result;
    }

    /**
     * Get the singleton instance of contact settings.
     */
    public static function getInstance(): self
    {
        if ($existing=static::query()->useWritePdo()->find(1)) { return $existing; }
        if (static::query()->useWritePdo()->where('id','<>',1)->exists()) {
            // Legacy rows may contain real administrator settings. Never infer which is canonical.
            if ($existing=static::query()->useWritePdo()->find(1)) { return $existing; }
            throw new ContactSettingsReconciliationRequired('Contact settings require operator reconciliation.');
        }
        // id is intentionally not fillable. firstOrCreate would discard id=1 and
        // allocate the next auto-increment value (especially after MySQL rollback).
        try {
            return DB::transaction(function (): self {
                $settings=new static([...self::PUBLISHED_SELLER,'working_hours'=>self::ONLINE_STORE_HOURS]);
                $settings->setAttribute($settings->getKeyName(),1);
                $settings->save();
                return $settings;
            });
        } catch (UniqueConstraintViolationException $error) {
            // Another request created the same singleton; the explicit PK is the concurrency fence.
            return static::query()->useWritePdo()->lockForUpdate()->find(1) ?? throw $error;
        }
    }

    /**
     * Get or create the singleton instance.
     */
    public static function instance(): self
    {
        return static::getInstance();
    }
}


