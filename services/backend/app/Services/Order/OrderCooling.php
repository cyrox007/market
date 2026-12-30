<?php

namespace App\Services\Order;

use App\Models\Order\Order;
use App\Models\Order\OrderStatus;
use App\Support\Integration\OrderOneCSyncDispatcher;
use Illuminate\Support\Facades\DB;
use Vanilo\Payment\Models\PaymentStatusProxy;

class OrderCooling
{
    public function isPaid(Order $order): bool
    {
        return $order->payments()->get()->contains(fn ($p) =>
            $p->getStatus()->equals(PaymentStatusProxy::PAID()) && (float) $p->getAmountPaid() >= (float) $order->total);
    }

    public function advance(int $id): void
    {
        $candidate = Order::find($id);
        if ($candidate && $candidate->status === OrderStatus::MANAGER_PROCESSING->value
            && $candidate->cooling_until && now()->gte($candidate->cooling_until)
            && $candidate->getPaymentGateway() === 'sberbank_acquiring' && ! $this->isPaid($candidate)
            && ! app(\App\Services\Payment\SberbankPaymentAttempts::class)->reconcileOrder($candidate)) {
            // Bank outcome is unknown: do not release a potentially paid sale.
            return;
        }
        DB::transaction(function () use ($id): void {
            $order = Order::lockForUpdate()->find($id);
            if (! $order || ! $order->cooling_until || now()->lt($order->cooling_until)
                || $order->status !== OrderStatus::MANAGER_PROCESSING->value) {
                return;
            }
            if (in_array($order->getPaymentGateway(), ['raiffeisen_ecom', 'raiffeisen_acquiring', 'sberbank_acquiring'], true) && ! $this->isPaid($order)) {
                $order->changeStatus(OrderStatus::CANCELLED, 'Не оплачен по истечении 60 минут охлаждения.');
                return;
            }
            // Payment timeout/reconciliation still applies to cross-source pickup.
            // Its confirmed payment (or payment on receipt) cannot authorize movement.
            if (! empty($order->fulfillment_snapshot['requires_source_confirmation'])) { return; }
            $order->changeStatus(OrderStatus::ASSEMBLING, 'Период охлаждения завершён.');
            DB::afterCommit(fn () => OrderOneCSyncDispatcher::dispatch($id));
        });
    }
}
