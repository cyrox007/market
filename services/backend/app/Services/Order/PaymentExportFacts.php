<?php

namespace App\Services\Order;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Recorded confirmation time, never creation/update time of the payment. */
final class PaymentExportFacts
{
    public static function paidAt(Model $payment): ?Carbon
    {
        if ((float) $payment->amount_paid <= 0) {
            return null;
        }

        return $payment->history
            ->filter(fn ($entry) => in_array($entry->getRawOriginal('new_status'), ['paid', 'partially_paid'], true))
            ->filter(fn ($entry) => $entry->created_at !== null)
            ->sortBy('created_at')->first()?->created_at;
    }
}
