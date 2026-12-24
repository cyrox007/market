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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;
use Vanilo\Payment\Models\PaymentProxy;

final class Fiscalization
{
    public function __construct(
        private ReceiptPayload $payload,
        private StaffNotifications $staff,
        private Ferma $ferma,
    ) {}

    public static function mode(): string
    {
        if (! config('fiscalization.live') || config('local_sber.enabled')) {
            return 'off';
        }
        $settings = app(ConnectionSettings::class)->all();
        $mode = $settings['mode'];

        return in_array($mode, ['sberbank', 'ferma'], true) && self::cutoverReached($settings['cutover_at']) ? $mode : 'off';
    }

    public function payment(Model $payment): void
    {
        $provider = $payment->fiscal_provider;
        $status = $payment->getAttributes()['status'] ?? null;
        if (! in_array($provider, ['ferma', 'sberbank'], true) || $payment->payable_type !== 'order'
            || ! in_array($status, ['paid', 'partially_paid'], true) || (float) $payment->amount_paid <= 0) {
            return;
        }

        $gateway = $payment->method?->gateway;
        if (! in_array($gateway, ['sberbank_acquiring', 'raiffeisen_acquiring', 'raiffeisen_ecom'], true)) {
            return;
        }

        DB::transaction(function () use ($payment, $provider, $gateway): void {
            $order = Order::query()->lockForUpdate()->find($payment->payable_id);
            if (! $order) {
                return;
            }

            $captured = ReceiptPayload::minor($payment->amount_paid);
            $registered = (int) $order->fiscalReceipts()->where('payment_id', $payment->id)
                ->where('kind', 'prepayment')->whereNull('supersedes_id')->sum('amount_minor');
            $amount = $captured - $registered;
            if ($amount <= 0) {
                return;
            }
            $operation = 'market-prepayment-'.$payment->id.($registered ? '-'.$captured : '');
            $this->record($order, $payment->id, $operation, 'prepayment', $provider, $amount,
                function () use ($order, $operation, $amount, $payment, $provider, $gateway): ?array {
                    if ($payment->currency !== 'RUB' || ($provider === 'sberbank' && $gateway !== 'sberbank_acquiring')) {
                        throw new DomainException('payment_requires_review');
                    }
                    $snapshot = $this->snapshot($order);
                    if ($provider === 'sberbank') {
                        return null;
                    }

                    return $this->allocatedPayload($order, $snapshot, $operation, 'prepayment', $payment->id, $amount);
                });
        }, 3);
    }

    public function handover(Order $order, int $staffId, string $stage = 'all'): void
    {
        if (! in_array($stage, ['all', 'delivery', 'assembly'], true)) {
            throw ValidationException::withMessages(['handover' => 'Выберите этап передачи.']);
        }

        DB::transaction(function () use ($order, $staffId, $stage): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->getStatusAsString() === 'cancelled') {
                throw ValidationException::withMessages(['handover' => 'Передача отменённого заказа недоступна.']);
            }
            $facts = DB::table('fiscal_fulfillments')->where('order_id', $order->id)->pluck('stage');
            if ($facts->contains('all') || $facts->contains($stage)
                || DB::table('fiscal_handover_events')->where('order_id', $order->id)->exists()) {
                return;
            }
            if ($stage === 'all' && $facts->isNotEmpty()) {
                throw ValidationException::withMessages(['handover' => 'Подтвердите оставшийся этап отдельно.']);
            }
            $payments = $this->current($order)->where('kind', 'prepayment')->orderBy('id')->get();
            $source = $payments->first();
            if (! $source) {
                throw ValidationException::withMessages(['handover' => 'Для заказа требуется зарегистрированная оплата.']);
            }
            try {
                $snapshot = $this->snapshot($order);
                $lines = $this->stageLines($snapshot, $stage);
            } catch (DomainException $failure) {
                $this->invalid($failure);
            }
            if ($lines === []) {
                throw ValidationException::withMessages(['handover' => 'На этом этапе нет позиций расчёта.']);
            }

            DB::table('fiscal_fulfillments')->insert([
                'order_id' => $order->id, 'stage' => $stage, 'confirmed_by' => $staffId, 'confirmed_at' => now(),
            ]);
            $operation = 'market-settlement-'.$order->id.($stage === 'all' ? '' : '-'.$stage);
            $this->record($order, $source->payment_id, $operation, 'settlement', $source->provider,
                array_sum($lines), function () use ($order, $snapshot, $operation, $lines, $source, $payments): ?array {
                    if ($payments->pluck('provider')->unique()->count() !== 1) {
                        throw new DomainException('mixed_fiscal_providers');
                    }

                    return $source->provider === 'ferma' ? $this->settlementPayload($order, $snapshot, $operation, $lines) : null;
                });
        }, 3);
    }

    public function refund(PaymentRefund $refund): void
    {
        if (! $refund->isCompleted()) {
            return;
        }

        DB::transaction(function () use ($refund): void {
            $source = FiscalReceipt::query()->where('payment_id', $refund->payment_id)->where('kind', 'prepayment')->first();
            if (! $source) {
                return;
            }
            $order = Order::query()->lockForUpdate()->find($source->order_id);
            $operation = 'market-refund-'.$refund->id;
            if (! $order || FiscalReceipt::query()->where('operation', $operation)->exists()) {
                return;
            }
            $amount = ReceiptPayload::minor($refund->amount);
            $this->record($order, $refund->payment_id, $operation, 'refund', $source->provider, $amount,
                fn () => $source->provider === 'sberbank' && $source->state === 'external' ? null
                    : $this->allocatedPayload($order, $this->snapshot($order), $operation, 'refund', $refund->payment_id, $amount));
        }, 3);
    }

    public function allocationFields(FiscalReceipt $receipt): array
    {
        $order = Order::query()->findOrFail($receipt->order_id);
        try {
            $snapshot = $this->snapshot($order, persist: false);
        } catch (DomainException $failure) {
            $this->invalid($failure);
        }

        return collect($snapshot['lines'])
            ->map(fn (array $line, string $key) => [
                'position' => $key, 'label' => $line['label'].' · '.$line['qty'].' × '.number_format($line['unit'] / 100, 2, ',', ' ').' ₽',
                'amount' => null,
            ])->values()->all();
    }

    public function prepare(FiscalReceipt $receipt, array $allocation, int $actor): FiscalReceipt
    {
        return DB::transaction(function () use ($receipt, $allocation, $actor): FiscalReceipt {
            [$order, $receipt] = $this->lockReview($receipt);
            if ($receipt->checks !== 0 || $receipt->payload !== null) {
                throw ValidationException::withMessages(['allocation' => 'Сначала подтвердите результат запроса к Ferma.']);
            }

            try {
                $snapshot = $this->snapshotForPreparation($order, $receipt);
                $operation = $this->nextOperation($receipt);
                if ($receipt->kind === 'settlement') {
                    $root = $this->root($receipt);
                    $stage = $this->stageOf($root);
                    $result = $this->settlementPayload($order, $snapshot, $operation, $this->stageLines($snapshot, $stage), $root->id);
                } else {
                    $payment = PaymentProxy::modelClass()::find($receipt->payment_id);
                    if (! $payment || $payment->currency !== 'RUB') {
                        throw new DomainException('payment_requires_review');
                    }
                    $result = $this->allocatedPayload($order, $snapshot, $operation, $receipt->kind,
                        $receipt->payment_id, $receipt->amount_minor, $allocation === [] ? null : $allocation,
                        $this->root($receipt)->id);
                }
            } catch (DomainException $failure) {
                $this->invalid($failure);
            }

            return $this->replace($receipt, $operation, $result, $actor);
        }, 3);
    }

    public function recoverRejected(FiscalReceipt $receipt, int $actor): FiscalReceipt
    {
        $reason = $receipt->reason;
        if ($receipt->state !== 'review' || $receipt->provider !== 'ferma' || ! $receipt->payload
            || ! in_array($reason, ['ferma_kkt_error', FermaValidationRejection::REASON], true)) {
            throw ValidationException::withMessages(['recovery' => 'Повтор доступен после подтверждённого отказа Ferma.']);
        }

        try {
            $statuses = $this->ferma->status($receipt->operation, null);
        } catch (Throwable) {
            throw ValidationException::withMessages(['recovery' => 'Ferma не подтвердила состояние исходной операции.']);
        }
        $status = $statuses[0] ?? [];
        $matchesReceipt = filled($status['ReceiptId'] ?? null) && filled($receipt->provider_id)
            ? $status['ReceiptId'] === $receipt->provider_id
            : ($status['InvoiceId'] ?? null) === $receipt->operation;
        $confirmedRejection = $reason === FermaValidationRejection::REASON
            ? $statuses === [] && blank($receipt->provider_id)
            : count($statuses) === 1 && $matchesReceipt
                && (int) ($status['StatusCode'] ?? 0) === 3 && ($status['StatusName'] ?? null) === 'KKT_ERROR'
                && blank(data_get($status, 'Device.FDN')) && blank(data_get($status, 'Device.FPD'));
        if (! $confirmedRejection) {
            throw ValidationException::withMessages(['recovery' => 'Ferma не подтвердила однозначный отказ без фискального документа.']);
        }

        return DB::transaction(function () use ($receipt, $actor, $reason): FiscalReceipt {
            [$order, $current] = $this->lockReview($receipt);
            if ($current->reason !== $reason || $current->provider_id !== $receipt->provider_id) {
                throw ValidationException::withMessages(['recovery' => 'Состояние операции изменилось. Обновите реестр.']);
            }
            try {
                $payload = $this->payload->repair($order, $current->payload);
            } catch (DomainException $failure) {
                $this->invalid($failure);
            }
            $operation = $this->nextOperation($current);
            $payload['Request']['InvoiceId'] = $operation;

            return $this->replace($current, $operation, $payload, $actor);
        }, 3);
    }

    public function alert(FiscalReceipt $receipt): void
    {
        $event = $this->staff->register(FiscalFailureEvent::CODE, (string) $receipt->id, [
            'order_id' => (int) $receipt->order_id,
        ]);
        $this->staff->dispatchAfterCommit($event->id);
    }

    private function allocatedPayload(Order $order, array $snapshot, string $operation, string $kind, int $payment, int $amount, ?array $allocation = null, ?int $before = null): array
    {
        $refund = $kind === 'refund';
        $receipts = $this->current($order)->where('provider', 'ferma')->get();
        $payments = $refund ? $this->prior($receipts->where('kind', 'prepayment'), $before) : $receipts->where('kind', 'prepayment');
        $refunds = $receipts->where('kind', 'refund');
        $settlements = $this->prior($receipts->where('kind', 'settlement'), $before);
        $settled = $this->totals($settlements->where('state', 'issued'));
        $credit = [];
        foreach ($settlements->where('state', 'issued') as $settlement) {
            $credit += $settlement->payload['credit'] ?? [];
        }
        $available = $refund
            ? $this->totals($payments->where('payment_id', $payment)->where('state', 'issued'))
            : array_map(fn (array $line) => $line['total'], $snapshot['lines']);
        $used = $refund ? $this->totals($refunds->where('payment_id', $payment)) : $this->totals($payments);
        $released = $refund ? [] : $this->totals($refunds->where('state', 'issued'));
        $creditPayments = [];
        if (! $refund && $settled !== []) {
            foreach ($payments as $capture) {
                foreach ($capture->payload['methods'] ?? [] as $key => $method) {
                    if ($method === 7) {
                        $creditPayments[$key] = ($creditPayments[$key] ?? 0) + $capture->payload['allocation'][$key];
                    }
                }
            }
        }
        foreach ($available as $key => &$minor) {
            $minor = ! $refund && isset($settled[$key])
                ? max(0, ($credit[$key] ?? 0) - ($creditPayments[$key] ?? 0))
                : max(0, $minor - ($used[$key] ?? 0) + ($released[$key] ?? 0));
        }
        unset($minor);
        $available = array_filter($available);
        $allocation ??= $amount === array_sum($available) ? $available : [];
        if ($amount <= 0 || $allocation === [] || array_sum($allocation) !== $amount) {
            throw new DomainException($refund ? 'refund_requires_allocation_or_review' : 'amount_requires_allocation');
        }
        $methods = [];
        $pending = $settlements->where('state', '!=', 'issued')->map(fn (FiscalReceipt $receipt) => $this->stageOf($this->root($receipt)));
        foreach ($allocation as $key => $minor) {
            if (! is_int($minor) || $minor <= 0 || $minor > ($available[$key] ?? 0)) {
                throw new DomainException('allocation_exceeds_balance');
            }
            $line = $snapshot['lines'][$key];
            if ($pending->contains('all') || $pending->contains($line['stage'])) {
                throw new DomainException('allocation_waits_for_settlement');
            }
            $sourceMethod = $refund
                ? $payments->where('payment_id', $payment)->where('state', 'issued')
                    ->filter(fn (FiscalReceipt $source) => isset($source->payload['allocation'][$key]))
                    ->map(fn (FiscalReceipt $source) => $source->payload['methods'][$key] ?? null)
                    ->filter()->unique()->values()
                : collect();
            if ($refund && $sourceMethod->count() > 1 && ! isset($settled[$key])) {
                throw new DomainException('refund_mixed_methods');
            }
            if (isset($settled[$key])) {
                $methods[$key] = $refund ? 4 : 7;
            } else {
                $methods[$key] = $sourceMethod->first() ?? ($minor === $line['total'] ? 1 : 2);
            }
        }

        return $this->payload->build($snapshot, $operation, $kind, $allocation, $methods);
    }

    private function settlementPayload(Order $order, array $snapshot, string $operation, array $lines, ?int $before = null): array
    {
        $receipts = $this->prior($this->current($order)->get(), $before);
        if ($receipts->where('kind', 'prepayment')->where('provider', '!=', 'ferma')->isNotEmpty()) {
            throw new DomainException('mixed_fiscal_providers');
        }
        if ($receipts->whereIn('kind', ['prepayment', 'refund'])->contains(fn (FiscalReceipt $receipt) =>
            $receipt->state !== 'issued' && ($receipt->payload === null || array_intersect_key($lines, $receipt->payload['allocation'] ?? []) !== []))) {
            throw new DomainException('settlement_waits_for_payment');
        }
        $paid = $this->totals($receipts->where('kind', 'prepayment')->where('state', 'issued'));
        $refunded = $this->totals($receipts->where('kind', 'refund')->where('state', 'issued'));
        $methods = [];
        $credit = [];
        foreach ($lines as $key => $amount) {
            $covered = ($paid[$key] ?? 0) - ($refunded[$key] ?? 0);
            if ($covered < 0 || $covered > $amount || $amount <= 0) {
                throw new DomainException('settlement_waits_for_payment');
            }
            $credit[$key] = $amount - $covered;
            $methods[$key] = $covered === $amount ? 4 : ($covered > 0 ? 5 : 6);
        }

        return $this->payload->build($snapshot, $operation, 'settlement', $lines, $methods, array_filter($credit));
    }

    private function snapshot(Order $order, bool $persist = true): array
    {
        $stored = DB::table('fiscal_order_snapshots')->where('order_id', $order->id)->value('snapshot');
        if ($stored !== null) {
            return Crypt::decrypt($stored);
        }
        $snapshot = $this->payload->snapshot($order);
        if ($persist) {
            DB::table('fiscal_order_snapshots')->insert(['order_id' => $order->id, 'snapshot' => Crypt::encrypt($snapshot)]);
        }

        return $snapshot;
    }

    private function snapshotForPreparation(Order $order, FiscalReceipt $receipt): array
    {
        $snapshot = $this->snapshot($order);
        if ($this->current($order)->whereNotNull('payload')->exists()) {
            return $snapshot;
        }

        $settings = app(ConnectionSettings::class)->all();
        if ($snapshot['inn'] !== $settings['inn']) {
            throw new DomainException('fiscal_seller_changed');
        }
        $snapshot = array_replace($snapshot, [
            'taxation' => $settings['taxation'],
            'goods_vat' => $settings['goods_vat'],
            'services_vat' => $settings['services_vat'],
            'address' => $settings['settlement_address'],
            'email' => $order->contact_email,
            'phone' => $order->contact_phone,
        ]);
        DB::table('fiscal_order_snapshots')->where('order_id', $receipt->order_id)->update(['snapshot' => Crypt::encrypt($snapshot)]);

        return $snapshot;
    }

    private function stageLines(array $snapshot, string $stage): array
    {
        return collect($snapshot['lines'])->filter(fn (array $line) => $stage === 'all' || $line['stage'] === $stage)
            ->map(fn (array $line) => $line['total'])->all();
    }

    private function totals(Collection $receipts): array
    {
        $totals = [];
        foreach ($receipts as $receipt) {
            foreach ($receipt->payload['allocation'] ?? [] as $key => $amount) {
                $totals[$key] = ($totals[$key] ?? 0) + $amount;
            }
        }

        return $totals;
    }

    private function current(Order $order)
    {
        return $order->fiscalReceipts()->whereDoesntHave('replacement');
    }

    private function prior(Collection $receipts, ?int $before): Collection
    {
        return $before === null ? $receipts
            : $receipts->filter(fn (FiscalReceipt $receipt) => $this->root($receipt)->id < $before);
    }

    private function stageOf(FiscalReceipt $root): string
    {
        if (str_ends_with($root->operation, '-assembly')) {
            return 'assembly';
        }

        return str_ends_with($root->operation, '-delivery') ? 'delivery' : 'all';
    }

    private function lockReview(FiscalReceipt $receipt): array
    {
        $order = Order::query()->lockForUpdate()->findOrFail($receipt->order_id);
        $receipt = FiscalReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
        if ($receipt->provider !== 'ferma' || $receipt->state !== 'review' || $receipt->replacement()->exists()) {
            throw ValidationException::withMessages(['fiscal_receipt' => 'Операция уже обработана или закреплена за другой кассой.']);
        }

        return [$order, $receipt];
    }

    private function root(FiscalReceipt $receipt): FiscalReceipt
    {
        while ($receipt->supersedes_id) {
            $receipt = FiscalReceipt::query()->findOrFail($receipt->supersedes_id);
        }

        return $receipt;
    }

    private function nextOperation(FiscalReceipt $receipt): string
    {
        return 'market-retry-'.$receipt->id;
    }

    private function replace(FiscalReceipt $previous, string $operation, array $payload, int $actor): FiscalReceipt
    {
        $receipt = FiscalReceipt::query()->create([
            'order_id' => $previous->order_id, 'payment_id' => $previous->payment_id, 'operation' => $operation,
            'kind' => $previous->kind, 'provider' => $previous->provider, 'amount_minor' => $previous->amount_minor,
            'payload' => $payload, 'state' => 'queued', 'next_check_at' => now(),
            'supersedes_id' => $previous->id, 'prepared_by' => $actor,
        ]);
        $previous->update(['state' => 'superseded', 'next_check_at' => null]);

        return $receipt;
    }

    private function invalid(DomainException $failure): never
    {
        throw ValidationException::withMessages(['fiscal_receipt' => trans('fiscalization.'.$failure->getMessage(), [], 'ru')]);
    }

    private static function cutoverReached(mixed $cutover): bool
    {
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
