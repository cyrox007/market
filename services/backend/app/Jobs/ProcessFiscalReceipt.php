<?php

namespace App\Jobs;

use App\Models\Payment\FiscalReceipt;
use App\Services\Fiscalization\Ferma;
use App\Services\Fiscalization\FermaValidationRejection;
use App\Services\Fiscalization\Fiscalization;
use App\Services\Fiscalization\FiscalIdentifiers;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProcessFiscalReceipt implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $uniqueFor = 180;

    public function __construct(public int $receiptId) {}

    public function uniqueId(): string
    {
        return (string) $this->receiptId;
    }

    public function handle(Ferma $ferma, Fiscalization $fiscalization): void
    {
        if (config('local_sber.enabled')) {
            return;
        }

        $claim = DB::transaction(function (): ?array {
            $receipt = FiscalReceipt::query()->whereKey($this->receiptId)->lockForUpdate()->first();
            if (! $receipt || $receipt->provider !== 'ferma' || ! $receipt->next_check_at?->isPast()) {
                return null;
            }

            $submit = $receipt->state === 'queued';
            if ((! $submit && $receipt->state !== 'checking') || ($submit && Fiscalization::mode() === 'off')) {
                return null;
            }

            $receipt->update([
                'state' => 'checking',
                'checks' => $receipt->checks + 1,
                'next_check_at' => now()->addMinutes(2),
            ]);

            return [$receipt, $submit];
        });
        if (! $claim) {
            return;
        }
        [$receipt, $submit] = $claim;

        try {
            $result = $submit
                ? ['provider_id' => $ferma->submit($receipt->payload), 'reason' => null]
                : $this->readStatus($ferma, $receipt);
        } catch (FermaValidationRejection) {
            $result = $submit
                ? ['state' => 'review', 'reason' => FermaValidationRejection::REASON]
                : ['reason' => 'ferma_request_failed'];
        } catch (Throwable) {
            $result = ['reason' => 'ferma_request_failed'];
        }

        DB::transaction(function () use ($receipt, $result, $fiscalization): void {
            $current = FiscalReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            if ($current->state !== 'checking' || $current->checks !== $receipt->checks) {
                return;
            }
            if ($current->checks >= 12 && ! isset($result['state'])) {
                $result['state'] = 'review';
                $result['reason'] ??= 'confirmation_timeout';
            }
            $result['next_check_at'] = isset($result['state']) ? null : now()->addMinute();
            $current->update($result);
            if ($current->state === 'review') {
                $fiscalization->alert($current);
            }
        });
    }

    private function readStatus(Ferma $ferma, FiscalReceipt $receipt): array
    {
        $statuses = $ferma->status($receipt->operation, $receipt->provider_id);
        if ($statuses === [] && ! $receipt->provider_id && $receipt->checks === 2 && Fiscalization::mode() !== 'off') {
            return ['provider_id' => $ferma->submit($receipt->payload), 'reason' => null];
        }
        if (count($statuses) > 1) {
            return ['state' => 'review', 'reason' => 'multiple_provider_receipts'];
        }
        $status = reset($statuses);
        if (! is_array($status)) {
            return ['reason' => 'provider_receipt_unconfirmed'];
        }

        $result = ['provider_id' => $status['ReceiptId'] ?? $receipt->provider_id, 'reason' => null];
        if (($status['StatusName'] ?? null) === 'CONFIRMED') {
            $url = data_get($status, 'Device.OfdReceiptUrl');
            $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
            $url = is_string($host) && str_ends_with(strtolower($host), '.ofd.ru')
                && parse_url($url, PHP_URL_SCHEME) === 'https' && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;

            $bound = ($status['InvoiceId'] ?? null) === $receipt->operation
                || ($receipt->provider_id !== null && ($status['ReceiptId'] ?? null) === $receipt->provider_id);

            return $result + ($bound ? FiscalIdentifiers::fromFerma($status) : []) + [
                'state' => 'issued',
                'receipt_url' => $url,
                'issued_at' => ! empty($status['ReceiptDateUtc'])
                    ? Carbon::parse($status['ReceiptDateUtc'], 'Europe/Moscow')->utc() : null,
            ];
        }
        if (($status['StatusName'] ?? null) === 'KKT_ERROR' || (int) ($status['StatusCode'] ?? 0) === 3) {
            $result['state'] = 'review';
            $result['reason'] = 'ferma_kkt_error';
        }

        return $result;
    }
}
