<?php

namespace App\Services\Fiscalization;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Only allow-listed fiscal strings, never the raw document or buyer/card data. */
final class FiscalIdentifiers
{
    public static function digits(mixed $value): ?string
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $text = (string) $value;

        return preg_match('/^[0-9]{1,32}$/D', $text) ? $text : null;
    }

    public static function fromFerma(array $status): array
    {
        return self::map($status['Device'] ?? [], [
            'receipt_number_in_shift' => 'ReceiptNumInShift',
            'shift_number' => 'ShiftNumber',
            'cash_register_number' => 'RNM',
            'fiscal_storage_number' => 'FN',
            'fiscal_document_number' => 'FDN',
            'fiscal_sign' => 'FPD',
        ]);
    }

    public static function map(mixed $payload, array $fields): array
    {
        $result = [];
        foreach ($fields as $field => $key) {
            $result[$field] = is_array($payload) ? self::digits($payload[$key] ?? null) : null;
        }

        return $result;
    }

    /** Confirmed authenticated Ferma status only. */
    public static function fermaFacts(array $status): array
    {
        $url = data_get($status, 'Device.OfdReceiptUrl');
        $parts = is_string($url) && strlen($url) <= 2048 ? parse_url($url) : false;
        $host = strtolower((string) ($parts['host'] ?? ''));
        $url = $parts && ($parts['scheme'] ?? '') === 'https' && str_ends_with($host, '.ofd.ru')
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment'])
            && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
        $issued = null;
        $raw = $status['ReceiptDateUtc'] ?? null;
        if (is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?$/D', $raw)) {
            try {
                $issued = Carbon::parse($raw, 'Europe/Moscow')->utc()->format('Y-m-d H:i:s');
            } catch (Throwable) {
                // Unknown remains null.
            }
        }

        return self::fromFerma($status) + [
            'provider_id' => $status['ReceiptId'] ?? null,
            'receipt_url' => $url,
            'issued_at' => $issued,
        ];
    }

    /** Caller holds the row lock and supplies only verified provider facts.
     * An explicit conflict rejects the whole enrichment; no existing value is
     * rewritten and no model lifecycle/issued-state transition is invoked.
     */
    public static function fillMissing(Model $record, array $facts): bool
    {
        $missing = [];
        foreach ($facts as $field => $value) {
            if ($value === null) {
                continue;
            }
            $existing = $record->getRawOriginal($field);
            if ($existing !== null && (string) $existing !== (string) $value) {
                return false;
            }
            if ($existing === null) {
                $missing[$field] = $value;
            }
        }
        if ($missing !== []) {
            $query = DB::table($record->getTable())->where('id', $record->getKey());
            foreach (array_keys($missing) as $field) {
                $query->whereNull($field);
            }
            $query->update($missing);
        }

        return true;
    }
}
