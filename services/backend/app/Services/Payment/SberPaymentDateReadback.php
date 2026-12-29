<?php

namespace App\Services\Payment;

use App\Models\Order\Order;
use App\Services\Order\PaymentExportFacts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use Vanilo\Payment\Models\PaymentProxy;

/** Read one confirmed acquiring payment date; independent of the fiscal issuer. */
final class SberPaymentDateReadback
{
    public static function enabled(): bool
    {
        return config('fiscalization.sber_readback_enabled')
            && ! config('local_sber.enabled')
            && config('payment.sberbank_acquiring.verify_ssl', true)
            && SberbankConnectionSettings::credentialsPresent()
            && SberbankConnectionSettings::transportProblems() === [];
    }

    /** Binding shared with Sber fiscal readback. The fiscal job has its own
     * additional provider guard: this acquiring-date service can read a
     * Ferma-linked bank payment, but cannot access or create a cash receipt.
     */
    public static function binding(?Model $payment, int $orderId): ?array
    {
        if (! $payment || $payment->payable_type !== 'order'
            || (int) $payment->payable_id !== $orderId
            || ! Order::query()->whereKey($orderId)->exists()
            || $payment->currency !== 'RUB' || $payment->method?->gateway !== 'sberbank_acquiring'
            || (float) $payment->amount_paid <= 0
            || ! in_array($payment->getRawOriginal('status'), ['paid', 'partially_paid', 'refunded', 'partially_refunded'], true)
            || ! Str::isUuid((string) $payment->remote_id) || LocalSberSimulator::isSimulatedId((string) $payment->remote_id)
            || PaymentProxy::query()->where('remote_id', $payment->remote_id)->whereKeyNot($payment->id)->exists()) {
            return null;
        }

        return [$orderId, (int) $payment->id, (string) $payment->remote_id];
    }

    /** One exact read, no receipt request, callback, events, ACK or retry. */
    public function read(int $orderId, int $paymentId, ?string $expectedRemoteId = null): string
    {
        if (! self::enabled()) {
            return 'disabled';
        }

        try {
            $payment = PaymentProxy::query()->with('method')->find($paymentId);
            $binding = self::binding($payment, $orderId);
            if (! $binding || ($expectedRemoteId !== null && $binding[2] !== $expectedRemoteId)) {
                return 'unbound';
            }
            if ($payment->bank_paid_at !== null) {
                return 'already_known';
            }
            if (! $payment->updated_at || $payment->updated_at->gt(now()->subMinutes(6))) {
                return 'too_recent';
            }

            $remoteId = $binding[2];
            // The standard acquiring status, not an OFD/fiscal endpoint.
            // The client suppresses raw response logging for this read.
            $bank = app(SberbankAcquiringClient::class)->getOrderStatusExtended($remoteId, '', false);

            return DB::transaction(function () use ($bank, $orderId, $paymentId, $remoteId): string {
                $payment = PaymentProxy::query()->with('method')->whereKey($paymentId)->lockForUpdate()->first();
                if (self::binding($payment, $orderId) !== [$orderId, $paymentId, $remoteId]) {
                    return 'unbound';
                }
                if ($payment->bank_paid_at !== null) {
                    return 'already_known';
                }
                $expected = (int) round((float) $payment->amount * 100);
                $paid = (int) round((float) $payment->amount_paid * 100);
                $amount = filter_var($bank['amount'] ?? null, FILTER_VALIDATE_INT);
                $deposited = filter_var(data_get($bank, 'paymentAmountInfo.depositedAmount', $amount), FILTER_VALIDATE_INT);
                if (filter_var($bank['errorCode'] ?? null, FILTER_VALIDATE_INT) !== 0
                    || ! in_array(filter_var($bank['orderStatus'] ?? null, FILTER_VALIDATE_INT), [2, 4], true)
                    || $expected <= 0 || $paid <= 0 || $paid > $expected
                    || $amount !== $expected || $deposited !== $paid
                    || (isset($bank['currency']) && (string) $bank['currency'] !== '643')
                    || ! ($date = PaymentExportFacts::validatedSberDate($bank, $payment))) {
                    return 'unconfirmed';
                }

                // A confirmed timestamp is immutable; use only the existing
                // metadata column, under the same exact payment row lock.
                $updated = DB::table('payments')->where('id', $paymentId)->whereNull('bank_paid_at')->update(['bank_paid_at' => $date]);

                return $updated === 1 ? 'stored' : 'already_known';
            });
        } catch (Throwable) {
            Log::warning('Sber confirmed payment date read failed');

            return 'read_failed';
        }
    }
}
