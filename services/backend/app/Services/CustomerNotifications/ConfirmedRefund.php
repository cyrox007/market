<?php

namespace App\Services\CustomerNotifications;

use App\Models\Order\Order;
use App\Models\Payment\PaymentRefund;
use Illuminate\Support\Facades\DB;

/** Сохранение подтверждённого результата вместе с событием. Сеть и проверка банка находятся у вызывающего сервиса. */
final class ConfirmedRefund
{
    public function persist(Order $order, PaymentRefund $refund, array $attributes = []): PaymentRefund
    {
        return DB::transaction(function () use ($order, $refund, $attributes): PaymentRefund {
            $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);
            $payment = $lockedOrder->payments()->whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            $lockedRefund = PaymentRefund::where('payment_id', $payment->id)->lockForUpdate()->findOrFail($refund->id);
            $changes = ['status' => PaymentRefund::STATUS_COMPLETED];
            if (isset($attributes['meta'])) {
                // Повторная сверка не удаляет уже записанную доказательную отметку.
                $changes['meta'] = array_merge($lockedRefund->meta ?? [], $attributes['meta']);
            }
            $lockedRefund->update($changes);
            app(OrderFacts::class)->refundConfirmed($lockedOrder, $lockedRefund);
            return $lockedRefund;
        });
    }
}
