<?php

namespace App\Services\Order;

use App\Models\Order\Order;
use App\Models\Payment\PaymentRefund;
use App\Payment\Gateways\RaiffeisenEcomGateway;
use App\Payment\Gateways\SberbankAcquiringGateway;
use App\Services\Payment\SberbankAcquiringClient;
use Vanilo\Payment\Models\PaymentStatusProxy;
use App\Services\Payment\RaiffeisenEcomClientFactory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/** Stable bank reference permits reconciliation after a response timeout, without a new refund. */
class AutomaticOrderRefunds
{
    public function execute(int $orderId): void
    {
        \Illuminate\Support\Facades\Cache::lock('order-refund:'.$orderId, 180)->block(1, function () use ($orderId): void {
            $order = Order::findOrFail($orderId);
            if ($order->status !== 'cancelled') { return; }
            foreach ($order->payments()->get() as $payment) {
                if ((float) $payment->amount_paid <= 0) { continue; }
                if ($payment->getMethod()?->getGateway() instanceof SberbankAcquiringGateway) {
                    if (config('orders.sberbank_auto_refunds') || PaymentRefund::where('payment_id', $payment->id)
                        ->where('refund_id', 'CANCEL-SBER-'.$payment->id)->where('status', PaymentRefund::STATUS_IN_PROGRESS)->exists()) {
                        $this->processSberbankRefund($order, $payment);
                    }
                    continue;
                }
                if (! config('orders.automatic_cancel_refunds')
                    || ! ($payment->getMethod()?->getGateway() instanceof RaiffeisenEcomGateway)) { continue; }
                $refundId = 'CANCEL-'.$payment->id;
                $record = PaymentRefund::where('payment_id', $payment->id)->where('refund_id', $refundId)->first();
                if ($record?->isCompleted() || $record?->isFailed()) { continue; }
                $existing = PaymentRefund::where('payment_id', $payment->id)->where('refund_id', '!=', $refundId);
                $client = app(RaiffeisenEcomClientFactory::class)->createForPayment($payment);
                foreach ((clone $existing)->whereIn('status', ['pending', 'in_progress'])->get() as $pending) {
                    $state = $client->getRefundStatus($order->number, $pending->refund_id);
                    $bankStatus = strtoupper((string) ($state['refundStatus'] ?? $state['status'] ?? ''));
                    if ($bankStatus === 'COMPLETED') {
                        // Only the actual status GET can establish this provenance. Preserve earlier response metadata.
                        app(\App\Services\CustomerNotifications\ConfirmedRefund::class)->persist($order, $pending, ['meta' => [
                            'bank_status'=>$bankStatus, 'customer_refund_confirmation'=>[
                                'version'=>1, 'source'=>'raiffeisen_status_api', 'bank_status'=>$bankStatus,
                                'observed_at'=>now()->toISOString(),
                            ],
                        ]]);
                    }
                    elseif (in_array($bankStatus, ['FAILED', 'DECLINED', 'CANCELLED'], true)) { $pending->update(['status' => 'failed']); }
                    Log::channel('payments')->info('Проверен статус возврата Райффайзена', ['order_id' => $order->id, 'refund_id' => $pending->refund_id, 'bank_status' => $bankStatus]);
                }
                if ((clone $existing)->whereIn('status', ['pending', 'in_progress'])->exists()) { continue; }
                $remaining = round((float) $payment->amount_paid - (float) (clone $existing)->where('status', 'completed')->sum('amount'), 2);
                if ($remaining <= 0) { continue; }
                if ($record) {
                    $response = $client->getRefundStatus($order->number, $refundId);
                } else {
                    $record = PaymentRefund::create(['payment_id' => $payment->id, 'refund_id' => $refundId, 'amount' => $remaining,
                        'status' => 'in_progress', 'gateway' => 'raiffeisen_ecom', 'comment' => 'Возврат после отмены заказа']);
                    // Autocommit the intent before network IO; a crash cannot erase the bank reference.
                    try { $response = $client->createRefund($order->number, $refundId, $remaining); }
                    catch (\Throwable $error) {
                        $record->update(['meta' => ['reconciliation_required' => true]]);
                        report($error);
                        Log::channel('payments')->error('Ошибка запроса возврата Райффайзена: '.$error->getMessage(), ['order_id' => $order->id, 'refund_id' => $refundId, 'exception' => $error]);
                        continue;
                    }
                }
                $status = strtoupper((string) ($response['refundStatus'] ?? $response['status'] ?? ''));
                Log::channel('payments')->info('Статус возврата Райффайзена после отмены', ['order_id' => $order->id, 'refund_id' => $refundId, 'amount' => $record->amount, 'bank_status' => $status]);
                if ($status === 'COMPLETED') { app(\App\Services\CustomerNotifications\ConfirmedRefund::class)->persist($order, $record, ['meta' => ['bank_status' => $status]]); }
                elseif (in_array($status, ['FAILED', 'DECLINED', 'CANCELLED'], true)) { $record->update(['status' => 'failed', 'meta' => ['bank_status' => $status]]); }
                // Unknown / pending response is never considered a completed bank refund.
            }
            app(OrderRefundTasks::class)->ensure($order);
        });
    }

    public function canManuallyRefundSberbank(Order $order, $payment): bool
    {
        return $order->status === 'cancelled'
            && $order->cooling_until && now()->gte($order->cooling_until)
            && $payment && (int) $payment->payable_id === (int) $order->id
            && $payment->getRawOriginal('status') === 'paid'
            && (float) $payment->amount_paid > 0 && filled($payment->remote_id)
            && $payment->getMethod()?->getGateway() instanceof SberbankAcquiringGateway
            && ! PaymentRefund::where('payment_id', $payment->id)->exists();
    }

    public function manuallyRefundSberbank(int $orderId, int $paymentId, ?string $comment, int $userId): ?PaymentRefund
    {
        return Cache::lock('order-refund:'.$orderId, 180)->block(5, function () use ($orderId, $paymentId, $comment, $userId): ?PaymentRefund {
            $order = Order::findOrFail($orderId);
            $payment = $order->payments()->whereKey($paymentId)->firstOrFail();
            if (! $this->canManuallyRefundSberbank($order, $payment)) {
                throw ValidationException::withMessages(['comment' => 'Возврат недоступен. Проверьте отмену заказа, срок охлаждения и историю платежа.']);
            }
            $this->processSberbankRefund($order, $payment, $userId, $comment);
            $record = PaymentRefund::where('payment_id', $paymentId)->where('refund_id', 'CANCEL-SBER-'.$paymentId)->first();
            if ($record) {
                app(OrderRefundTasks::class)->ensure($order);
                $this->processSberbankRefund($order, $payment);
            }

            return $record?->fresh();
        });
    }

    /**
     * Sberbank refunds are opt-in. Persist the one-shot intent BEFORE network
     * I/O, and reconcile exclusively via the bank status API. Never issue a
     * second POST on timeout, worker restart or an ambiguous response.
     */
    private function processSberbankRefund(Order $order, $payment, ?int $userId = null, ?string $comment = null): void
    {
        $remoteId = (string) ($payment->remote_id ?? '');
        $paid = round((float) $payment->amount_paid, 2);
        if ($remoteId === '' || $paid <= 0 || ! preg_match('/^[0-9a-fA-F-]{36}$/', $remoteId)) {
            return;
        }

        // Never create a second refund beside another manual or automatic
        // payment refund (including one awaiting reconciliation).
        $refundId = 'CANCEL-SBER-' . $payment->id;
        $record = PaymentRefund::where('payment_id', $payment->id)
            ->where('refund_id', $refundId)->first();
        if ($record?->isCompleted() || $record?->isFailed()) { return; }
        if (! $record && PaymentRefund::where('payment_id', $payment->id)->exists()) { return; }
        // Check the recorded cancellation time, even if the worker starts after the deadline.
        if (! $record && $userId === null && ! Order::whereKey($order->id)->cancelledDuringCooling()->exists()) { return; }

        $client = app(SberbankAcquiringClient::class);
        $bank = $client->getOrderStatusExtended($remoteId);
        $status = filter_var($bank['orderStatus'] ?? null, FILTER_VALIDATE_INT);
        $status = $status !== false && $status !== null ? $status : -1;
        $errorCode = filter_var($bank['errorCode'] ?? null, FILTER_VALIDATE_INT);
        $bankOk = is_array($bank) && $bank !== [] && $errorCode === 0;
        if (! $bankOk) {
            Log::channel('payments')->warning('Возврат Сбера отложен: статус банка недоступен', ['order_id' => $order->id, 'payment_id' => $payment->id]);
            return;
        }
        // orderStatus=4 also occurs after PARTIAL refunds. Verify the actual
        // minor-unit refunded amount before marking the payment as refunded.
        $rawRefunded = data_get($bank, 'paymentAmountInfo.refundedAmount');
        $refundedMinor = filter_var($rawRefunded, FILTER_VALIDATE_INT);
        $refundedMinor = $refundedMinor !== false && $refundedMinor !== null && $refundedMinor >= 0
            ? $refundedMinor : null;
        $expectedMinor = (int) round($paid * 100);

        if ($record) {
            if ($status === 4 && $refundedMinor === $expectedMinor) {
                \Illuminate\Support\Facades\DB::transaction(function () use ($order, $payment, $record, $status, $remoteId, $expectedMinor): void {
                    // All three writes are atomic. Keep the same lock order as
                    // callback reconciliation (order -> payment -> refund).
                    $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);
                    $lockedPayment = $payment->newQuery()->lockForUpdate()->findOrFail($payment->id);
                    $lockedRefund = PaymentRefund::lockForUpdate()->findOrFail($record->id);
                    if ($lockedOrder->status !== 'cancelled'
                        || (int) $lockedPayment->payable_id !== (int) $lockedOrder->id
                        || (string) $lockedPayment->remote_id !== $remoteId
                        || (int) round((float) $lockedPayment->amount_paid * 100) !== $expectedMinor
                        || (int) $lockedRefund->payment_id !== (int) $lockedPayment->id
                        || (int) round((float) $lockedRefund->amount * 100) !== $expectedMinor
                        || $lockedRefund->isFailed()) { return; }
                    $lockedRefund->update(['status' => PaymentRefund::STATUS_COMPLETED,
                        'meta' => array_merge($lockedRefund->meta ?? [], ['bank_order_status' => $status,
                            'verified_at' => now()->toISOString(), 'reconciliation_required' => false])]);
                    $lockedPayment->status = PaymentStatusProxy::REFUNDED();
                    $lockedPayment->saveOrFail();
                    app(\App\Services\CustomerNotifications\OrderFacts::class)->refundConfirmed($lockedOrder, $lockedRefund);
                    app(OrderRefundTasks::class)->ensure($lockedOrder);
                    Log::channel('payments')->info('Возврат Сбера завершён', ['order_id' => $lockedOrder->id, 'payment_id' => $lockedPayment->id, 'refund_id' => $lockedRefund->refund_id, 'amount' => $lockedRefund->amount]);
                });
            }
            return;
        }

        // Only a completely paid (captured) transaction is eligible for
        // an automatic full refund. Partial/manual cases stay on review.
        $bankAmount = filter_var($bank['amount'] ?? null, FILTER_VALIDATE_INT);
        if ($status !== 2 || $bankAmount === false || $bankAmount === null
            || $bankAmount !== $expectedMinor || $refundedMinor !== 0) { return; }

        $record = PaymentRefund::create([
            'payment_id' => $payment->id,
            'refund_id' => $refundId,
            'amount' => $paid,
            'status' => PaymentRefund::STATUS_IN_PROGRESS,
            'gateway' => 'sberbank_acquiring',
            'comment' => filled($comment) ? $comment : 'Возврат после отмены заказа',
            'created_by' => $userId,
            'meta' => ['submitted_at' => now()->toISOString(), 'reconciliation_required' => true],
        ]);

        $result = $client->refundOrder($order, $remoteId, $paid, $refundId);
        $record->update(['meta' => array_merge($record->meta ?? [],
            ['request_result' => $result['error'] ?? 'accepted',
                'reconciliation_required' => true])]);
        // Even a 200 OK is not proof of money returned; the next invocation
        // must verify bank orderStatus=4 before marking completed.
    }
}
