<?php

namespace App\Services\Fiscalization;

use App\Models\Order\Order;
use App\Models\Payment\FiscalReceipt;
use App\Models\Payment\PaymentRefund;
use App\Services\StaffNotifications\FiscalFailureEvent;
use App\Services\StaffNotifications\StaffNotifications;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class Fiscalization
{
    public function __construct(private ReceiptPayload $payload, private StaffNotifications $staff) {}

    public static function mode(): string
    {
        $mode = config('fiscalization.mode');

        return config('fiscalization.live') && ! config('local_sber.enabled')
            && in_array($mode, ['sberbank', 'ferma'], true) && self::cutoverReached() ? $mode : 'off';
    }

    public function payment(Model $payment): void
    {
        $mode = $payment->fiscal_provider;
        if (! in_array($mode, ['ferma', 'sberbank'], true) || $payment->payable_type !== 'order'
            || ($payment->getAttributes()['status'] ?? null) !== 'paid' || (float) $payment->amount_paid <= 0) {
            return;
        }

        $gateway = $payment->method?->gateway;
        if (! in_array($gateway, ['sberbank_acquiring', 'raiffeisen_acquiring', 'raiffeisen_ecom'], true)) {
            return;
        }

        DB::transaction(function () use ($payment, $mode, $gateway): void {
            $order = Order::query()->lockForUpdate()->find($payment->payable_id);
            if (! $order) {
                return;
            }
            $operation = 'market-prepayment-'.$payment->id;
            if (FiscalReceipt::query()->where('operation', $operation)->exists()) {
                return;
            }

            $amount = ReceiptPayload::minor($payment->amount_paid);
            $this->record($order, $payment->id, $operation, 'prepayment', $mode, $amount,
                function () use ($order, $operation, $amount, $payment, $mode, $gateway): ?array {
                    if ($order->payments()->where('id', '!=', $payment->id)->where('amount_paid', '>', 0)->exists()
                        || $payment->currency !== 'RUB') {
                        throw new DomainException('payment_requires_review');
                    }
                    if ($mode === 'sberbank') {
                        if ($gateway !== 'sberbank_acquiring') {
                            throw new DomainException('bank_provider_mismatch');
                        }

                        return null;
                    }

                    return $this->payload->prepayment($order, $operation, $amount);
                });
        }, 3);
    }

    public function handover(Order $order, int $staffId): void
    {
        DB::transaction(function () use ($order, $staffId): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (DB::table('fiscal_handover_events')->where('order_id', $order->id)->exists()) {
                return;
            }
            $source = FiscalReceipt::query()->where('order_id', $order->id)->where('kind', 'prepayment')->get();
            if ($source->count() !== 1) {
                throw ValidationException::withMessages(['handover' => 'Нужен один зарегистрированный платёж для окончательного расчёта.']);
            }
            $prepayment = $source->first();
            if (($prepayment->provider === 'ferma' && $prepayment->state !== 'issued')
                || ($prepayment->provider === 'sberbank' && $prepayment->state !== 'external')
                || $prepayment->amount_minor !== ReceiptPayload::minor($order->total)
                || PaymentRefund::query()->where('payment_id', $prepayment->payment_id)
                    ->where('status', '!=', PaymentRefund::STATUS_FAILED)->exists()) {
                throw ValidationException::withMessages(['handover' => 'Расчёт по заказу требует проверки в разделе «Онлайн-касса».']);
            }

            DB::table('fiscal_handover_events')->insert([
                'order_id' => $order->id, 'confirmed_by' => $staffId, 'confirmed_at' => now(),
            ]);
            $operation = 'market-settlement-'.$order->id;
            $this->record($order, $prepayment->payment_id, $operation, 'settlement', $prepayment->provider,
                $prepayment->amount_minor, fn () => $prepayment->payload
                    ? $this->payload->derive($prepayment->payload, $operation, 'settlement', false) : null);
        }, 3);
    }

    public function refund(PaymentRefund $refund): void
    {
        if (! $refund->isCompleted()) {
            return;
        }

        DB::transaction(function () use ($refund): void {
            $prepayment = FiscalReceipt::query()->where('operation', 'market-prepayment-'.$refund->payment_id)->first();
            if (! $prepayment) {
                return;
            }
            $order = Order::query()->lockForUpdate()->find($prepayment->order_id);
            $operation = 'market-refund-'.$refund->id;
            if (! $order || FiscalReceipt::query()->where('operation', $operation)->exists()) {
                return;
            }

            $amount = ReceiptPayload::minor($refund->amount);
            $this->record($order, $refund->payment_id, $operation, 'refund', $prepayment->provider, $amount,
                function () use ($prepayment, $order, $operation, $amount): ?array {
                    if ($prepayment->provider === 'sberbank' && $prepayment->state === 'external') {
                        return null;
                    }
                    $settlement = FiscalReceipt::query()->where('operation', 'market-settlement-'.$order->id)->first();
                    if ($amount !== $prepayment->amount_minor || $prepayment->state !== 'issued'
                        || ($settlement && $settlement->state !== 'issued')) {
                        throw new DomainException('refund_requires_allocation_or_review');
                    }

                    return $this->payload->derive($prepayment->payload, $operation, 'refund', $settlement !== null);
                });
        }, 3);
    }

    public function alert(FiscalReceipt $receipt): void
    {
        $event = $this->staff->register(FiscalFailureEvent::CODE, (string) $receipt->id, [
            'order_id' => (int) $receipt->order_id,
        ]);
        $this->staff->dispatchAfterCommit($event->id);
    }

    private static function cutoverReached(): bool
    {
        $cutover = config('fiscalization.cutover_at');
        if (! is_string($cutover) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $cutover)) {
            return false;
        }

        try {
            return now()->gte(Carbon::parse($cutover));
        } catch (Throwable) {
            return false;
        }
    }

    private function record(Order $order, int $paymentId, string $operation, string $kind, string $provider, int $amount, callable $build): FiscalReceipt
    {
        $reason = null;
        $state = $provider === 'sberbank' ? 'external' : 'queued';
        try {
            $payload = $build();
        } catch (DomainException $failure) {
            $payload = null;
            $reason = $failure->getMessage();
            $state = 'review';
        }

        $receipt = FiscalReceipt::query()->create([
            'order_id' => $order->id, 'payment_id' => $paymentId, 'operation' => $operation,
            'kind' => $kind, 'provider' => $provider, 'amount_minor' => $amount,
            'payload' => $payload, 'state' => $state, 'reason' => $reason,
            'next_check_at' => $state === 'queued' ? now() : null,
        ]);

        if ($state === 'review') {
            $this->alert($receipt);
        }

        return $receipt;
    }
}
