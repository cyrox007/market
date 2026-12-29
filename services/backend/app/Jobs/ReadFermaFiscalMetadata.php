<?php

namespace App\Jobs;

use App\Models\Payment\FiscalReceipt;
use App\Services\Fiscalization\ConnectionSettings;
use App\Services\Fiscalization\Ferma;
use App\Services\Fiscalization\FiscalIdentifiers;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Read confirmed, previously issued Ferma documents. Never calls submit(). */
final class ReadFermaFiscalMetadata implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public const MAX_CHECKS = 12;
    public int $uniqueFor = 180;

    public const FIELDS = ['provider_id', 'issued_at', 'receipt_url', 'receipt_number_in_shift',
        'shift_number', 'cash_register_number', 'fiscal_storage_number', 'fiscal_document_number', 'fiscal_sign'];

    public function __construct(public int $receiptId) {}

    public function uniqueId(): string
    {
        return (string) $this->receiptId;
    }

    public static function enabled(): bool
    {
        if (! config('fiscalization.ferma_readback_enabled') || config('local_sber.enabled')) {
            return false;
        }
        $settings = app(ConnectionSettings::class)->all();

        return filled($settings['login'] ?? null) && filled($settings['password'] ?? null);
    }

    public function handle(Ferma $ferma): void
    {
        if (! self::enabled()) {
            return;
        }
        $claim = DB::transaction(function (): ?array {
            $record = FiscalReceipt::query()->whereKey($this->receiptId)->lockForUpdate()->first();
            if (! $record || $record->provider !== 'ferma' || $record->state !== 'issued'
                || $record->metadata_checks >= self::MAX_CHECKS
                || ($record->metadata_next_check_at && now()->lt($record->metadata_next_check_at))
                || ! collect(self::FIELDS)->contains(fn ($field) => $record->getRawOriginal($field) === null)) {
                return null;
            }
            $checks = $record->metadata_checks + 1;
            DB::table('fiscal_receipts')->where('id', $record->id)->update([
                'metadata_checks' => $checks, 'metadata_next_check_at' => now()->addMinutes(30),
            ]);

            return [$record->operation, $record->provider_id, $checks];
        });
        if (! $claim) {
            return;
        }
        [$operation, $providerId, $checks] = $claim;

        try {
            $statuses = $ferma->status($operation, $providerId);
            if (count($statuses) !== 1 || ($statuses[0]['StatusName'] ?? null) !== 'CONFIRMED') {
                return;
            }
            $facts = FiscalIdentifiers::fermaFacts($statuses[0]);
            DB::transaction(function () use ($operation, $providerId, $checks, $facts): void {
                $record = FiscalReceipt::query()->whereKey($this->receiptId)->lockForUpdate()->first();
                if (! $record || $record->provider !== 'ferma' || $record->state !== 'issued'
                    || $record->operation !== $operation || $record->provider_id !== $providerId
                    || (int) $record->metadata_checks !== $checks) {
                    return;
                }
                if (! FiscalIdentifiers::fillMissing($record, $facts)) {
                    Log::warning('Ferma fiscal metadata conflict');
                }
            });
        } catch (Throwable) {
            Log::warning('Ferma issued fiscal metadata read failed');
        }
    }
}
