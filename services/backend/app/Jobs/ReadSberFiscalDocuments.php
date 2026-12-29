<?php

namespace App\Jobs;

use App\Models\Payment\FiscalReceipt;
use App\Models\Payment\SberFiscalDocument;
use App\Services\Fiscalization\FiscalIdentifiers;
use App\Services\Payment\LocalSberSimulator;
use App\Services\Payment\SberbankConnectionSettings;
use App\Services\Payment\SberbankAcquiringClient;
use App\Services\Order\PaymentExportFacts;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Vanilo\Payment\Models\PaymentProxy;
use DateTimeImmutable;
use Throwable;

/** Read-only bank status. Never creates, retries or changes a fiscal intent. */
final class ReadSberFiscalDocuments implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $uniqueFor = 180;
    public const MAX_CHECKS = 12;

    public function __construct(public int $receiptId, public ?int $historicalPaymentId = null) {}

    public function uniqueId(): string
    {
        return $this->historicalPaymentId === null ? 'intent:'.$this->receiptId : 'payment:'.$this->historicalPaymentId;
    }

    public static function enabled(): bool
    {
        return config('fiscalization.sber_readback_enabled')
            && ! config('local_sber.enabled')
            && config('payment.sberbank_acquiring.verify_ssl', true)
            && SberbankConnectionSettings::credentialsPresent()
            && SberbankConnectionSettings::transportProblems() === [];
    }

    public function handle(): void
    {
        if (! self::enabled()) {
            return;
        }

        $claim = DB::transaction(function (): ?array {
            if ($this->historicalPaymentId !== null) {
                $payment = PaymentProxy::query()->with('method')->whereKey($this->historicalPaymentId)->lockForUpdate()->first();
                if (! $payment || ! $payment->updated_at || $payment->updated_at->gt(now()->subMinutes(6))
                    || ! ($binding = $this->boundPayment($payment, (int) $payment->payable_id))) {
                    return null;
                }
                $changed = ! $payment->sber_readback_basis_at || $payment->updated_at->gt($payment->sber_readback_basis_at);
                $recent = $changed && $payment->updated_at->gte(now()->subDay());
                $due = $payment->sber_readback_next_at && now()->gte($payment->sber_readback_next_at);
                $checks = $recent ? 0 : (int) $payment->sber_readback_checks;
                if ((! $recent && ! $due) || $checks >= self::MAX_CHECKS) {
                    return null;
                }
                DB::table('payments')->where('id', $payment->id)->update([
                    'sber_readback_checks' => $checks + 1, 'sber_readback_next_at' => now()->addMinutes(30),
                    'sber_readback_basis_at' => $payment->updated_at,
                ]);

                return $binding;
            }
            $intent = FiscalReceipt::query()->whereKey($this->receiptId)->lockForUpdate()->first();
            if (! $intent || $intent->provider !== 'sberbank' || $intent->state !== 'external'
                || $intent->checks >= self::MAX_CHECKS
                || $intent->created_at->gt(now()->subMinutes(6))
                || $intent->next_check_at?->isFuture()) {
                return null;
            }

            // Reserve a bounded, durable read attempt before any network call.
            $intent->update(['checks' => $intent->checks + 1, 'next_check_at' => now()->addMinutes(30)]);
            $payment = PaymentProxy::query()->with('method')->find($intent->payment_id);
            return $this->boundPayment($payment, (int) $intent->order_id);
        });
        if (! $claim) {
            return;
        }
        [$orderId, $paymentId, $remoteId] = $claim;
        $this->readMissingBankDate($orderId, $paymentId, $remoteId);

        try {
            // Official acquiring service, merchant login/password documented for
            // getReceiptStatus. No redirect, raw response logging or orderNumber fallback.
            $response = Http::asJson()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(12)
                ->withOptions(SberbankConnectionSettings::verifyOptions())
                ->post(rtrim((string) config('payment.sberbank_acquiring.base_url'), '/').'/ecomm/gw/partner/api/ofd/v1/getReceiptStatus', [
                    'userName' => config('payment.sberbank_acquiring.username'),
                    'password' => config('payment.sberbank_acquiring.password'),
                    'orderId' => $remoteId,
                ]);
            $body = $response->json();
            if (! $response->successful() || ! is_array($body) || ($body['orderId'] ?? null) !== $remoteId
                || ! is_array($body['receipts'] ?? null) || ! array_is_list($body['receipts']) || count($body['receipts']) > 100) {
                return;
            }

            DB::transaction(function () use ($body, $orderId, $paymentId, $remoteId): void {
                // Recheck payment ownership/binding after the external read.
                $payment = PaymentProxy::query()->with('method')->whereKey($paymentId)->lockForUpdate()->first();
                if ($this->boundPayment($payment, $orderId) !== [$orderId, $paymentId, $remoteId]) {
                    return;
                }
                $documents = [];
                $ambiguous = [];
                foreach ($body['receipts'] as $entry) {
                    if (! is_array($entry) || ! ($attributes = self::document($entry))) {
                        continue;
                    }
                    $id = $attributes['provider_receipt_id'];
                    if (isset($documents[$id]) && $documents[$id] !== $attributes) {
                        $ambiguous[$id] = true;
                    }
                    $documents[$id] = $attributes;
                }
                foreach ($documents as $id => $attributes) {
                    if (isset($ambiguous[$id])) {
                        Log::warning('Sber fiscal readback ambiguous document');
                        continue;
                    }
                    $identity = ['provider_receipt_id' => $id];
                    unset($attributes['provider_receipt_id']);
                    $document = SberFiscalDocument::query()->firstOrCreate($identity, $attributes + [
                        'order_id' => $orderId, 'payment_id' => $paymentId, 'bank_order_id' => $remoteId,
                    ]);
                    $document = SberFiscalDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
                    if ((int) $document->order_id !== $orderId || (int) $document->payment_id !== $paymentId
                        || $document->bank_order_id !== $remoteId || ! FiscalIdentifiers::fillMissing($document, $attributes)) {
                        Log::warning('Sber fiscal readback identity or metadata conflict');
                    }
                    // Only previously missing fields may now be populated,
                    // and only if every repeated known field matches.
                }
            });
        } catch (Throwable) {
            // Exceptions may contain merchant credentials or raw document data.
            // A later bounded read will reconcile; never retry issue/payment.
            Log::warning('Sber fiscal status read failed');
        }
    }

    private function readMissingBankDate(int $orderId, int $paymentId, string $remoteId): void
    {
        $payment = PaymentProxy::query()->find($paymentId);
        if (! $payment || $payment->bank_paid_at !== null) {
            return;
        }
        // Precisely the existing acquiring status, with raw body logging disabled.
        // No callback, payment transition, notifications or reconciliation ACK.
        try {
            $bank = app(SberbankAcquiringClient::class)->getOrderStatusExtended($remoteId, '', false);
            DB::transaction(function () use ($bank, $orderId, $paymentId, $remoteId): void {
                $payment = PaymentProxy::query()->with('method')->whereKey($paymentId)->lockForUpdate()->first();
                if ($this->boundPayment($payment, $orderId) !== [$orderId, $paymentId, $remoteId]
                    || $payment->bank_paid_at !== null) {
                    return;
                }
                $expected = (int) round((float) $payment->amount * 100);
                $paid = (int) round((float) $payment->amount_paid * 100);
                $amount = filter_var($bank['amount'] ?? null, FILTER_VALIDATE_INT);
                $deposited = filter_var(data_get($bank, 'paymentAmountInfo.depositedAmount', $amount), FILTER_VALIDATE_INT);
                if (filter_var($bank['errorCode'] ?? null, FILTER_VALIDATE_INT) !== 0
                    || ! in_array(filter_var($bank['orderStatus'] ?? null, FILTER_VALIDATE_INT), [2, 4], true)
                    || $amount !== $expected || $deposited !== $paid
                    || (isset($bank['currency']) && (string) $bank['currency'] !== '643')
                    || ! ($date = PaymentExportFacts::validatedSberDate($bank, $payment))) {
                    return;
                }
                DB::table('payments')->where('id', $paymentId)->whereNull('bank_paid_at')->update(['bank_paid_at' => $date]);
            });
        } catch (Throwable) {
            Log::warning('Sber confirmed payment date read failed');
        }
    }

    private function boundPayment($payment, int $orderId): ?array
    {
        if (! $payment || $payment->payable_type !== 'order'
            || (int) $payment->payable_id !== $orderId
            || ! \App\Models\Order\Order::query()->whereKey($orderId)->exists()
            || $payment->fiscal_provider === 'ferma'
            || $payment->currency !== 'RUB' || $payment->method?->gateway !== 'sberbank_acquiring'
            || (float) $payment->amount_paid <= 0
            || ! in_array($payment->getRawOriginal('status'), ['paid', 'partially_paid', 'refunded', 'partially_refunded'], true)
            || ! Str::isUuid((string) $payment->remote_id) || LocalSberSimulator::isSimulatedId((string) $payment->remote_id)
            || PaymentProxy::query()->where('remote_id', $payment->remote_id)->whereKeyNot($payment->id)->exists()) {
            return null;
        }

        return [$orderId, (int) $payment->id, (string) $payment->remote_id];
    }

    private static function document(array $entry): ?array
    {
        if (($entry['receiptStatus'] ?? null) !== 3 || ! is_string($entry['receiptId'] ?? null)
            || ! Str::isUuid($entry['receiptId']) || ! is_array($entry['payload'] ?? null)) {
            return null;
        }
        $payload = $entry['payload'];
        $fields = FiscalIdentifiers::map($payload, [
            'receipt_number_in_shift' => 'fiscalReceiptNumber', 'shift_number' => 'shiftNumber',
            'cash_register_number' => 'ecrRegistrationNumber', 'fiscal_storage_number' => 'fnNumber',
            'fiscal_document_number' => 'fiscalDocumentNumber', 'fiscal_sign' => 'fiscalDocumentAttribute',
            'ofd_inn' => 'ofdInn',
        ]);
        // A successful state alone is not evidence of a fiscalized document.
        if (! $fields['fiscal_storage_number'] || ! $fields['fiscal_document_number'] || ! $fields['fiscal_sign']) {
            return null;
        }
        $total = FiscalIdentifiers::digits($payload['total'] ?? null);
        $rawDate = $payload['receiptDatetime'] ?? null;
        $date = is_string($rawDate) && preg_match('/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2}$/D', $rawDate) ? DateTimeImmutable::createFromFormat('!d.m.Y H:i:s', $rawDate) : false;
        $date = $date && $date->format('d.m.Y H:i:s') === $rawDate ? $date->format('Y-m-d\TH:i:s') : null;
        $url = $payload['ofdReceiptUrl'] ?? null;
        $parts = is_string($url) && strlen($url) <= 2048 ? parse_url($url) : false;
        // Links to known OFD origins only, no untrusted redirects or credentials.
        $host = strtolower((string) ($parts['host'] ?? ''));
        $url = $parts && ($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment'])
            && ! isset($parts['port']) && filter_var($url, FILTER_VALIDATE_URL)
            && (str_ends_with($host, '.ofd.ru') || str_ends_with($host, '.1-ofd.ru') || str_ends_with($host, '.1-ofd-test.ru'))
            ? $url : null;

        return $fields + [
            'provider_receipt_id' => strtolower($entry['receiptId']),
            'operation_id' => is_string($entry['operationId'] ?? null) && Str::isUuid($entry['operationId']) ? $entry['operationId'] : null,
            'operation_type' => self::code($entry['operationType'] ?? null),
            'receipt_type' => self::code($entry['receiptType'] ?? null),
            // API uses the currency's minor units; no relation to order total.
            'amount_minor' => $total !== null && strlen($total) <= 12 ? (int) $total : null,
            // Bank supplies a wall-clock date with no offset. Never invent UTC.
            'issued_at_local' => $date,
            'receipt_url' => $url,
        ];
    }

    private static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z_]{1,32}$/D', $value) ? $value : null;
    }
}
