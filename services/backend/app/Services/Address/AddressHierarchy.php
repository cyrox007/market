<?php

namespace App\Services\Address;

final class AddressHierarchy
{
    /** Separate authoritative municipal chain; absent/invalid data is never inferred from path. */
    public static function municipalPath(array $snapshot): ?array
    {
        $path = $snapshot['municipalPath'] ?? null;
        if (! is_array($path) || ! array_is_list($path) || $path === [] || count($path) > 32) {
            return null;
        }
        $region = collect($snapshot['path'] ?? [])->firstWhere('kind', 'region');
        $targetId = $snapshot['target']['externalId'] ?? $snapshot['external_id'] ?? null;
        $seen = [];
        $previous = null;
        foreach ($path as $index => $node) {
            if (! is_array($node) || ! is_string($node['externalId'] ?? null) || $node['externalId'] === ''
                || ! is_string($node['kind'] ?? null) || isset($seen[$node['externalId']])
                || ($index === 0 && ($node['kind'] !== 'region' || ($region && $region['externalId'] !== $node['externalId'])))
                || ($node['parentExternalId'] ?? null) !== $previous) {
                return null;
            }
            $previous = $node['externalId'];
            $seen[$previous] = true;
        }

        if ($targetId !== null && $previous !== $targetId) {
            return null;
        }
        // ОКТМО — дополнительное классификаторное свойство, а не ключ покрытия.
        $codes = [];
        foreach ($path as &$node) {
            if (! in_array($node['kind'], ['municipality', 'settlement'], true)) {
                unset($node['oktmoCode']);
                continue;
            }
            $code = $node['oktmoCode'] ?? null;
            $node['oktmoCode'] = is_string($code) && preg_match('/^[0-9]{8}$/D', $code) && $code !== '00000000' ? $code : null;
            if ($node['oktmoCode'] !== null) {
                $codes[$code] = ($codes[$code] ?? 0) + 1;
            }
        }
        unset($node);
        foreach ($path as &$node) {
            if (isset($node['oktmoCode']) && $codes[$node['oktmoCode']] > 1) {
                $node['oktmoCode'] = null;
            }
        }
        unset($node);

        return $path;
    }

    /** Select a municipal object only if the independent chain confirms its identity. */
    public static function territoryTarget(array $snapshot): array
    {
        $target = $snapshot['target'] ?? [];
        $municipal = self::municipalPath($snapshot);
        $node = $municipal ? end($municipal) : null;

        if ($node && in_array($node['kind'], ['municipality', 'settlement'], true)) {
            return $node;
        }

        return in_array($target['kind'] ?? null, ['municipality', 'settlement'], true) ? [] : $target;
    }

    public static function isLocality(array $node): bool
    {
        return ($node['kind'] ?? null) === 'locality'
            || (in_array($node['kind'] ?? null, ['region', 'area'], true)
                && in_array(mb_strtolower(trim($node['type'] ?? '', ' .')), ['г', 'город'], true));
    }

    public static function locality(array $snapshot): ?array
    {
        return collect($snapshot['path'] ?? [])->last(fn (array $node): bool => self::isLocality($node));
    }
}
