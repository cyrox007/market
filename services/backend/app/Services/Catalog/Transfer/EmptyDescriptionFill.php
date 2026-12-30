<?php

declare(strict_types=1);

namespace App\Services\Catalog\Transfer;

use App\Models\Product\Product;
use App\Services\Product\ProductDescriptionHtml;
use Illuminate\Support\Facades\DB;

/** Only already published sellable positions, with exact 1C/offer identity. */
final class EmptyDescriptionFill
{
    public function __construct(
        private readonly ProductDescriptionHtml $html,
        private readonly OzonTransfer $ozon,
        private readonly TransferApiSettings $settings,
        private readonly TransferTableAuthority $authority,
    ) {}

    /** @return array{rows:array,stats:array,merchant:?string} */
    public function preview(string $source, int $limit, int $maxPages): array
    {
        $candidates = [];
        $stats = ['checked' => 0, 'missing' => 0, 'no_code' => 0, 'historical_conflict' => 0,
            'code_conflict' => 0, 'ozon_ambiguous' => 0, 'ozon_matched' => 0, 'ozon_blank' => 0];
        Product::query()->catalogItems()->soldSeparately()
            ->select(['id', 'parent_product_id', 'external_id', 'sku', 'description', 'is_variable'])
            ->with('parentProduct:id,description')
            ->chunkById(200, function ($products) use (&$candidates, &$stats): void {
                foreach ($products as $product) {
                    $stats['checked']++;
                    if ($this->html->hasContent($product->getEffectiveDescription())) {
                        continue;
                    }
                    $stats['missing']++;
                    $code = (string) $product->external_id;
                    if ($code === '' || trim($code) !== $code) {
                        $stats['no_code']++;
                        continue;
                    }
                    $candidates[$product->id] = $this->fingerprint($product);
                }
            });

        $rows = [];
        $matches = [];
        // Read applied historical source rows in bounded batches; no per-card network calls.
        foreach (array_chunk($candidates, 200, true) as $chunk) {
            $unique = $this->matchCodes(array_values($chunk));
            $history = DB::table('catalog_transfer_rows')->whereIn('applied_product_id', array_keys($chunk))
                ->whereNotNull('table_applied_at')->orderByDesc('table_applied_at')->orderByDesc('id')
                ->get(['id', 'applied_product_id', 'code', 'source'])->groupBy('applied_product_id');
            foreach ($chunk as $id => $candidate) {
                if (($unique[$candidate['code']] ?? null) !== $candidate['id']) {
                    $stats['code_conflict']++;
                    continue;
                }
                $historical = $this->history($history[$id] ?? [], $candidate['code']);
                if ($historical['owned']) {
                    if ($historical['entry'] !== null && $source !== 'ozon' && count($rows) < $limit) {
                        $rows[] = [...$candidate, ...$historical['entry']];
                    } else {
                        $stats['historical_conflict'] += (int) ($historical['entry'] === null);
                    }
                    continue; // Never replace table-owned descriptions via Ozon.
                }
                $matches[$candidate['code']][] = $candidate;
            }
        }
        $merchant = null;
        if ($source !== 'history' && count($rows) < $limit && $matches !== []) {
            $merchant = $this->merchant();
            $mapping = $this->sellerMapping($matches, $maxPages, $stats);
            $ids = array_slice($mapping, 0, $limit - count($rows), true);
            if ($ids !== []) {
                $this->pace();
                $info = $this->ozon->descriptionProductInfo(array_values($ids))['items'] ?? null;
                if (! is_array($info) || ! array_is_list($info) || count($info) !== count($ids)) {
                    throw new EmptyDescriptionFillRejected('Неполный ответ Ozon по идентичности товаров.');
                }
                foreach ($ids as $code => $ozonId) {
                    $verified = array_filter($info, fn ($item) => is_array($item)
                        && (string) ($item['id'] ?? '') === $ozonId
                        && (string) ($item['offer_id'] ?? '') === (string) $code);
                    if (count($verified) !== 1) {
                        throw new EmptyDescriptionFillRejected('Ozon не подтвердил точный артикул и ID товара.');
                    }
                    $this->pace();
                    $response = $this->ozon->descriptionByProductId($ozonId)['result'] ?? null;
                    if (! is_array($response) || ! array_key_exists('description', $response)
                        || (! is_string($response['description']) && $response['description'] !== null)
                        || (isset($response['product_id']) && (string) $response['product_id'] !== $ozonId)
                        || (isset($response['offer_id']) && (string) $response['offer_id'] !== (string) $code)) {
                        throw new EmptyDescriptionFillRejected('Неполный или несогласованный ответ описания Ozon.');
                    }
                    $raw = $response['description'] ?? '';
                    $description = $this->description($raw);
                    if ($description === '') {
                        $stats['ozon_blank']++;
                        continue;
                    }
                    $rows[] = [...$matches[$code][0], 'source' => 'ozon', 'source_id' => $ozonId,
                        'source_hash' => hash('sha256', $raw), 'description' => $description];
                }
            }
            if (! hash_equals($merchant, $this->merchant())) {
                throw new EmptyDescriptionFillRejected('Настройки продавца изменились во время просмотра.');
            }
        }

        return ['rows' => $rows, 'stats' => [...$stats, 'staged' => count($rows)], 'merchant' => $merchant];
    }

    /** @return array<string,string> */
    private function sellerMapping(array $matches, int $maxPages, array &$stats): array
    {
        $cursor = '';
        $seen = [];
        $mapping = [];
        $usedIds = [];
        $ambiguous = [];
        for ($page = 0; $page < $maxPages; $page++) {
            $this->pace();
            $response = $this->ozon->descriptionCatalogPage($cursor)['result'] ?? null;
            $items = $response['items'] ?? null;
            $next = $response['last_id'] ?? null;
            if (! is_array($items) || ! array_is_list($items) || count($items) > 1000 || ! is_string($next)
                || ($items !== [] && $next !== '' && ($next === $cursor || isset($seen[$next])))
                || ($items === [] && $next !== '' && $next !== $cursor)) {
                throw new EmptyDescriptionFillRejected('Неполная или повторная страница каталога Ozon.');
            }
            foreach ($items as $item) {
                if (! is_array($item) || ! is_string($item['offer_id'] ?? null)
                    || filter_var((string) ($item['product_id'] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    throw new EmptyDescriptionFillRejected('Некорректная позиция каталога Ozon.');
                }
                $code = $item['offer_id'];
                $id = (string) $item['product_id'];
                // A product ID may never identify two different offers, including non-candidates.
                if (isset($usedIds[$id]) && $usedIds[$id] !== $code) {
                    throw new EmptyDescriptionFillRejected('Один ID Ozon относится к разным артикулам.');
                }
                $usedIds[$id] = $code;
                if (! isset($matches[$code])) {
                    continue;
                }
                if (count($matches[$code]) !== 1 || isset($mapping[$code]) || isset($ambiguous[$code])) {
                    $ambiguous[$code] = true;
                    unset($mapping[$code]);
                    continue;
                }
                $mapping[$code] = $id;
            }
            if ($next === '' || $items === []) {
                $stats['ozon_ambiguous'] = count($ambiguous);
                $stats['ozon_matched'] = count($mapping);
                return $mapping;
            }
            $seen[$next] = true;
            $cursor = $next;
        }
        throw new EmptyDescriptionFillRejected('Лимит страниц Ozon исчерпан; не создан неполный план.');
    }

    /** @return array{owned:bool,entry:?array} */
    private function history(iterable $rows, string $code): array
    {
        $owned = false;
        $conflict = false;
        $valid = [];
        foreach ($rows as $row) {
            $raw = data_get(json_decode($row->source ?? '{}', true, 32, JSON_THROW_ON_ERROR), 'product_data.description');
            if ($raw === null || $raw === '') {
                continue;
            }
            $owned = true;
            if ((string) $row->code !== $code || ! is_string($raw)) {
                $conflict = true;
                continue;
            }
            $description = $this->description($raw);
            if ($description === '') {
                continue;
            }
            $key = hash('sha256', $description);
            $valid[$key] ??= ['source' => 'history', 'source_id' => (string) $row->id,
                'source_hash' => hash('sha256', $raw), 'description' => $description];
        }

        return ['owned' => $owned, 'entry' => ! $conflict && count($valid) === 1 ? reset($valid) : null];
    }

    private function description(string $raw): string
    {
        // Existing seller descriptions are plain text in the original importer.
        // Preserve readable line boundaries without importing active media/HTML.
        $decoded = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $safe = $this->html->sanitize($decoded);
        $safe = preg_replace('~<br\s*/?>|</(?:p|li|div)>~i', "\n", $safe) ?? '';
        $text = trim(html_entity_decode(strip_tags($safe), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (strlen($text) > 100_000 || ! $this->html->hasContent($text)) {
            return '';
        }

        return $this->html->sanitize($this->html->forEditor($text));
    }

    /** Same conservative code matching as the catalogue transfer, in a batch. */
    private function matchCodes(array $rows): array
    {
        $codes = array_values(array_unique(array_column($rows, 'code')));
        $by = [];
        foreach (Product::query()->where(fn ($query) => $query->whereIn('external_id', $codes)->orWhereIn('sku', $codes))
            ->get(['id', 'external_id', 'sku']) as $product) {
            foreach (array_unique([(string) $product->external_id, (string) $product->sku]) as $code) {
                if (in_array($code, $codes, true)) {
                    $by[$code][] = $product->id;
                }
            }
        }

        return array_map(fn ($ids) => count($ids) === 1 ? $ids[0] : null, $by);
    }

    private function fingerprint(Product $product): array
    {
        return ['id' => $product->id, 'code' => (string) $product->external_id,
            'sku' => (string) $product->sku, 'parent_id' => $product->parent_product_id,
            'own_hash' => hash('sha256', (string) $product->description),
            'parent_hash' => hash('sha256', (string) $product->parentProduct?->description)];
    }

    private function merchant(): string
    {
        $settings = $this->settings->ozon();
        if (blank($settings['client_id'] ?? null) || blank($settings['api_key'] ?? null)) {
            throw new EmptyDescriptionFillRejected('Доступ к каталогу Ozon не настроен.');
        }

        return hash('sha256', (string) $settings['client_id']);
    }

    private function pace(): void
    {
        if (! app()->environment('testing')) {
            usleep(1_000_000);
        }
    }

    /** Apply only the byte-identical reviewed plan; every row is rechecked before any save. */
    public function apply(array $plan): int
    {
        $rows = $plan['rows'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 100) {
            throw new EmptyDescriptionFillRejected('Некорректный план описаний.');
        }
        $ids = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($row['id'] ?? null) || isset($ids[$row['id']])
                || ! in_array($row['source'] ?? null, ['history', 'ozon'], true)
                || ! is_string($row['description'] ?? null)
                || ! $this->html->hasContent($row['description'])
                || $this->html->sanitize($row['description']) !== $row['description']) {
                throw new EmptyDescriptionFillRejected('Некорректная строка плана описаний.');
            }
            $ids[$row['id']] = $row['id'];
        }
        if (collect($rows)->contains('source', 'ozon')
            && (! is_string($plan['merchant'] ?? null) || ! hash_equals($plan['merchant'], $this->merchant()))) {
            throw new EmptyDescriptionFillRejected('Продавец Ozon изменился после просмотра.');
        }

        $changed = DB::transaction(function () use ($rows, $ids, $plan): array {
            if (collect($rows)->contains('source', 'ozon') && ! hash_equals($plan['merchant'], $this->merchant())) {
                throw new EmptyDescriptionFillRejected('Продавец Ozon изменился после просмотра.');
            }
            $lockIds = array_values(array_unique([...array_values($ids), ...array_filter(array_column($rows, 'parent_id'))]));
            sort($lockIds, SORT_NUMERIC);
            $locked = Product::query()->whereKey($lockIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $sellable = Product::query()->catalogItems()->soldSeparately()->whereKey(array_values($ids))->pluck('id')->all();
            $unique = $this->matchCodes($rows);
            foreach ($rows as $row) {
                $product = $locked[$row['id']] ?? null;
                if (! $product || ! in_array($row['id'], $sellable, true) || ($unique[$row['code']] ?? null) !== $row['id']) {
                    throw new EmptyDescriptionFillRejected('Карточка больше не доступна для заполнения.');
                }
                $product->setRelation('parentProduct', $locked[$product->parent_product_id] ?? null);
                if ($this->html->hasContent($product->getEffectiveDescription())
                    || $this->fingerprint($product) !== array_intersect_key($row, $this->fingerprint($product))) {
                    throw new EmptyDescriptionFillRejected('Карточка или родитель изменились после просмотра.');
                }
                if ($row['source'] === 'history') {
                    $history = DB::table('catalog_transfer_rows')->where('applied_product_id', $product->id)
                        ->whereNotNull('table_applied_at')->orderByDesc('table_applied_at')->orderByDesc('id')
                        ->get(['id', 'code', 'source']);
                    $entry = $this->history($history, $row['code'])['entry'];
                    if ($entry === null || $entry !== array_intersect_key($row, $entry)) {
                        throw new EmptyDescriptionFillRejected('Историческое описание изменилось после просмотра.');
                    }
                } elseif ($this->authority->owns($product, 'description')) {
                    throw new EmptyDescriptionFillRejected('Описание принадлежит другому источнику.');
                }
            }
            $changed = [];
            foreach ($rows as $row) {
                $product = $locked[$row['id']];
                $product->description = $row['description'];
                // The generic saved hook recalculates parent price even for text
                // updates. Keep this operator action description-only.
                if (! $product->saveQuietly()) {
                    throw new EmptyDescriptionFillRejected('Не удалось сохранить описание.');
                }
                $changed[] = $product;
            }

            return $changed;
        }, 3);
        // Same model cache invalidation, after the transaction is committed.
        try {
            foreach ($changed as $product) {
                $product->flushCache();
            }
        } catch (\Throwable) {
            throw new EmptyDescriptionFillRejected('Описания уже записаны: '.count($changed).'. Не удалось обновить кэш; проверьте его вручную и не повторяйте применение.');
        }

        return count($changed);
    }
}
