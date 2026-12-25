<?php

declare(strict_types=1);

namespace App\Models\Payment;

use Illuminate\Database\Eloquent\Model;
use Vanilo\Payment\Models\PaymentProxy;

class PaymentRefund extends Model
{
    use \App\Models\Traits\TransactionalActivityAudit;

    protected static function booted(): void
    {
        static::updating(function (self $refund): void {
            if ($refund->isDirty(['payment_id', 'refund_id', 'gateway', 'amount'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['payment_id' => 'Возврат привязан к исходному платежу. Его получателя, идентификатор и сумму подменять нельзя.']);
            }
        });
    }
    protected $table = 'payment_refunds';

    protected $fillable = [
        'payment_id',
        'refund_id',
        'amount',
        'status',
        'gateway',
        'meta',
        'comment',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'meta' => 'array',
        ];
    }

    public const STATUS_PENDING = 'pending';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    public function payment()
    {
        return $this->belongsTo(PaymentProxy::modelClass(), 'payment_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    /** Клиентское подтверждение: завершённый статус и сохранённое независимое доказательство.
     * Не используется для финансовых переходов, проводок или расчёта доступного возврата.
     */
    public function isConfirmedForCustomer(): bool
    {
        if (! $this->isCompleted() || (float) $this->amount <= 0) { return false; }
        $meta = $this->meta ?? [];
        $legacy = $meta['customer_refund_confirmation'] ?? null;
        $legacyConfirmed = $this->gateway === 'raiffeisen_ecom' && is_array($legacy)
            && ($legacy['version'] ?? null) === 1 && ($legacy['source'] ?? null) === 'legacy_raiffeisen_reconcile_log'
            && ($legacy['bank_status'] ?? null) === 'COMPLETED'
            && is_string($legacy['observed_at'] ?? null)
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/D', $legacy['observed_at'])
            && is_string($legacy['log_line_sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $legacy['log_line_sha256']);
        return $legacyConfirmed || isset($meta['customer_notice_confirmed_at']) || isset($meta['verified_at'])
            || strtoupper((string) ($meta['bank_status'] ?? '')) === 'COMPLETED'
            || strtoupper((string) (data_get($meta, 'api_response.refundStatus') ?? data_get($meta, 'api_response.status') ?? '')) === 'COMPLETED';
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }
}
