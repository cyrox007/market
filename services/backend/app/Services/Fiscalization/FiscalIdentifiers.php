<?php

namespace App\Services\Fiscalization;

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
}
