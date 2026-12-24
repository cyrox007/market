<?php

namespace App\Observers;

use App\Models\Payment\PaymentRefund;
use App\Services\Fiscalization\Fiscalization;

final class FiscalRefundObserver
{
    public function saved(PaymentRefund $refund): void
    {
        if ($refund->wasRecentlyCreated || $refund->wasChanged('status')) {
            app(Fiscalization::class)->refund($refund);
        }
    }
}
