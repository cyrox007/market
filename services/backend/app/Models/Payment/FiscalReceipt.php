<?php

namespace App\Models\Payment;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use LogicException;

class FiscalReceipt extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'issued_at' => 'datetime',
            'next_check_at' => 'datetime',
            'amount_minor' => 'integer',
            'checks' => 'integer',
            'metadata_checks' => 'integer',
            'metadata_next_check_at' => 'datetime',
        ];
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'supersedes_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $receipt): void {
            if ($receipt->getRawOriginal('state') === 'issued' || $receipt->isDirty([
                'order_id', 'payment_id', 'operation', 'provider', 'kind', 'amount_minor', 'payload', 'supersedes_id', 'prepared_by',
            ])) {
                throw new LogicException('Фискальный документ и его исходные данные неизменяемы.');
            }
        });
        static::deleting(fn () => throw new LogicException('Нельзя удалить фискальный документ.'));
        static::saved(function (self $receipt): void {
            if ($receipt->wasRecentlyCreated || $receipt->wasChanged(['state', 'reason'])) {
                DB::table('fiscal_receipt_events')->insert([
                    'fiscal_receipt_id' => $receipt->id,
                    'state' => $receipt->state,
                    'reason' => $receipt->reason,
                    'created_at' => now(),
                ]);
            }
        });
    }
}
