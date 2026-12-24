<?php

namespace App\Observers;

use App\Services\Fiscalization\Fiscalization;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final class FiscalPaymentObserver
{
    public function creating(Model $payment): void
    {
        $mode = Fiscalization::mode();
        if ($mode !== 'off' && $payment->payable_type === 'order') {
            $payment->fiscal_provider = $mode;
        }
    }

    public function updating(Model $payment): void
    {
        if ($payment->isDirty('fiscal_provider')) {
            throw new LogicException('Способ фискализации исходного платежа неизменяем.');
        }
    }

    public function saved(Model $payment): void
    {
        if ($payment->wasRecentlyCreated || $payment->wasChanged(['status', 'amount_paid'])) {
            app(Fiscalization::class)->payment($payment);
        }
    }
}
