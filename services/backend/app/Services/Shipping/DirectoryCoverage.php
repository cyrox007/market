<?php

namespace App\Services\Shipping;

use App\Services\Address\AddressDirectoryClient;
use App\Services\Address\AddressHierarchy;
use Illuminate\Validation\ValidationException;

class DirectoryCoverage
{
    public function verify(array $territories): array
    {
        $verified = [];
        foreach ($territories as $territory) {
            $id = ($territory['locality_id'] ?? null) ?: (($territory['municipality_id'] ?? null) ?: (($territory['region_id'] ?? null) ?: ($territory['externalId'] ?? null)));
            if (! $id) {
                throw ValidationException::withMessages(['directory_territories' => 'Выберите территорию из справочника.']);
            }
            try {
                $snapshot = app(AddressDirectoryClient::class)->hierarchy($id);
            } catch (\RuntimeException $error) {
                report($error);
                throw ValidationException::withMessages(['directory_territories' => 'Справочник недоступен. Покрытие не изменено, повторите позже.']);
            }
            $target = AddressHierarchy::territoryTarget($snapshot);
            $municipalPath = AddressHierarchy::municipalPath($snapshot);
            if ((in_array($target['kind'] ?? null, ['municipality', 'settlement'], true)
                || in_array($territory['kind'] ?? null, ['municipality', 'settlement'], true))
                && (! $municipalPath || ! in_array($target['kind'] ?? null, ['municipality', 'settlement'], true))) {
                throw ValidationException::withMessages(['directory_territories' => 'Муниципальная принадлежность не подтверждена независимой цепочкой ГАР.']);
            }
            if (($target['externalId'] ?? null) !== $id || ! in_array($target['kind'] ?? null, ['region', 'area', 'municipality', 'settlement', 'locality'], true)) {
                throw ValidationException::withMessages(['directory_territories' => 'Выберите регион, район, муниципальное образование или населённый пункт из справочника.']);
            }
            if (empty($territory['locality_id']) && ! empty($territory['municipality_id'])
                && ! in_array($target['kind'], ['area', 'municipality', 'settlement'], true)) {
                throw ValidationException::withMessages(['directory_territories' => 'Идентификатор не относится к району или муниципальному образованию.']);
            }
            if (($target['kind'] ?? null) !== 'region' && ! empty($territory['region_id'])
                && ! collect($snapshot['path'] ?? [])->contains('externalId', $territory['region_id'])) {
                throw ValidationException::withMessages(['directory_territories' => 'Населённый пункт не принадлежит выбранному региону.']);
            }
            if (! empty($territory['municipality_id']) && ! empty($territory['locality_id'])
                && ! collect($municipalPath ?? [])->contains(fn ($node) => in_array($node['kind'], ['municipality', 'settlement'], true) && $node['externalId'] === $territory['municipality_id'])
                && ! collect($snapshot['path'] ?? [])->contains(fn ($node) => ($node['kind'] ?? null) === 'area' && ($node['externalId'] ?? null) === $territory['municipality_id'])) {
                throw ValidationException::withMessages(['directory_territories' => 'Населённый пункт не принадлежит выбранному району.']);
            }
            $verified[$id] = [
                'externalId' => $id, 'kind' => $target['kind'], 'kladrCode' => $target['kladrCode'] ?? (ctype_digit($id) ? $id : null),
                ...(in_array($target['kind'], ['municipality', 'settlement'], true) ? ['oktmoCode' => $target['oktmoCode'] ?? null] : []),
                'label' => $snapshot['label'] ?? $target['label'] ?? $target['name'],
                'region_id' => $target['kind'] === 'region' ? $id : ($territory['region_id'] ?? collect($snapshot['path'] ?? [])->firstWhere('kind', 'region')['externalId'] ?? null),
                'locality_id' => $target['kind'] === 'locality' ? $id : null,
                'municipality_id' => in_array($target['kind'], ['area', 'municipality', 'settlement'], true) ? $id : ($territory['municipality_id'] ?? null),
            ];
        }

        return array_values($verified);
    }

    /** Сопоставляем административные и муниципальные правила только с их цепочками.
     * Ранг уровня обеспечивает приоритет населённого пункта над муниципалитетом,
     * даже когда длина двух цепочек различается.
     */
    public function specificity(array $territories, array $snapshot): int
    {
        $rank = 0;
        $municipalPath = AddressHierarchy::municipalPath($snapshot);
        foreach ($territories as $territory) {
            $kind = $territory['kind'] ?? null;
            $municipal = in_array($kind, ['municipality', 'settlement'], true);
            if ($municipal && $municipalPath === null) {
                $this->assertMunicipalDataAvailable($territory, $snapshot);
                continue;
            }
            $nodes = $municipal ? $municipalPath : ($snapshot['path'] ?? []);
            foreach (array_values($nodes) as $index => $node) {
                if (! $this->nodeMatches($territory, $node, $municipal)) {
                    continue;
                }
                $level = match ($kind) {
                    'region' => 100,
                    'area' => 200,
                    'municipality' => 300,
                    'settlement' => 400,
                    'locality' => 500,
                    default => 1,
                };
                $rank = max($rank, $level + min($index, 99));
            }
        }

        return $rank;
    }

    public function matches(array $territories, array $snapshot): bool
    {
        return $this->specificity($territories, $snapshot) > 0;
    }

    private function nodeMatches(array $territory, array $node, bool $municipal): bool
    {
        if (($node['kind'] ?? null) !== ($territory['kind'] ?? null)) {
            return false;
        }
        if (filled($node['externalId'] ?? null) && $node['externalId'] === ($territory['externalId'] ?? null)) {
            return true;
        }
        if ($municipal) {
            return false; // Только точный ID муниципального узла, не КЛАДР или название.
        }
        $nodeCode = $node['kladrCode'] ?? (ctype_digit((string) ($node['externalId'] ?? '')) ? $node['externalId'] : null);

        return filled($territory['kladrCode'] ?? null) && filled($nodeCode)
            && rtrim($territory['kladrCode'], '0') === rtrim($nodeCode, '0');
    }

    private function assertMunicipalDataAvailable(array $territory, array $snapshot): void
    {
        $path = $snapshot['path'] ?? [];
        $last = collect($path)->last();
        $kind = $snapshot['target_kind'] ?? $snapshot['target']['kind'] ?? $last['kind'] ?? null;
        // Общий обзор региона/района не является расчётом конкретного адреса.
        if (! in_array($kind, ['locality', 'street', 'building'], true)) {
            return;
        }
        $region = collect($path)->firstWhere('kind', 'region');
        $regionId = $region['externalId'] ?? null;
        $ruleRegion = $territory['region_id'] ?? null;
        // При несовместимых форматах идентификаторов не предполагаем, что регионы различны.
        if ($regionId && $ruleRegion && $regionId !== $ruleRegion
            && ! ctype_digit((string) $regionId) && ! ctype_digit((string) $ruleRegion)) {
            return;
        }

        throw ValidationException::withMessages(['delivery' => 'Не удалось подтвердить муниципальную принадлежность адреса. Повторите выбор адреса или обратитесь к менеджеру.']);
    }
}
