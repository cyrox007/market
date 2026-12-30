<?php

declare(strict_types=1);

namespace App\Services\Catalog\Transfer;

use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Offline reviewed aggregate only; never synthesizes review records. */
final class OzonRatingSnapshotImport
{
    public const HEADER = ['article', 'sku', 'rating_1', 'rating_2', 'rating_3', 'rating_4', 'rating_5',
        'rating_count', 'rating_sum', 'period_start', 'period_end'];

    public function __construct(private OzonTransfer $catalog) {}

    public function run(string $bytes, bool $commit): array
    {
        if (strlen($bytes) > 2_000_000 || ! mb_check_encoding($bytes, 'UTF-8')) {
            throw new \DomainException('Ожидается UTF-8 CSV до 2 МБ.');
        }
        $hash = hash('sha256', $bytes);
        $stream = fopen('php://temp', 'w+b');
        $rows = $articles = $skus = [];
        $period = null;
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            if (fgetcsv($stream, 0, ';', '"', '') !== self::HEADER) {
                throw new \DomainException('Некорректный заголовок CSV.');
            }
            while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== 11 || count($rows) >= 5000) {
                    throw new \DomainException('Некорректное количество строк или полей.');
                }
                [$article, $sku] = $row;
                if ($article === '' || $article !== trim($article) || mb_strlen($article) > 255
                    || preg_match('/[\x00-\x1F]/', $article) || ! preg_match('/\A[0-9]{1,24}\z/', $sku)
                    || isset($articles[$article]) || isset($skus[$sku])) {
                    throw new \DomainException('Некорректный или повторный артикул/SKU.');
                }
                $articles[$article] = $skus[$sku] = true;
                foreach (array_slice($row, 2, 7) as $number) {
                    if (! preg_match('/\A(?:0|[1-9][0-9]{0,7})\z/', $number)) {
                        throw new \DomainException('Некорректное число оценок.');
                    }
                }
                $distribution = array_map('intval', array_slice($row, 2, 5));
                $count = (int) $row[7];
                $sum = (int) $row[8];
                if ($count <= 0 || array_sum($distribution) !== $count
                    || array_sum(array_map(fn ($n, $i) => $n * ($i + 1), $distribution, array_keys($distribution))) !== $sum) {
                    throw new \DomainException('Распределение не соответствует количеству и сумме оценок.');
                }
                $dates = array_slice($row, 9);
                foreach ($dates as $date) {
                    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                    if (! $parsed || $parsed->format('Y-m-d') !== $date) {
                        throw new \DomainException('Некорректный период.');
                    }
                }
                if ($dates[0] > $dates[1] || ($period !== null && $dates !== $period)) {
                    throw new \DomainException('Все строки должны иметь одинаковый корректный период.');
                }
                $period = $dates;
                $rows[] = ['article' => $article, 'ozon_sku' => $sku, 'period_start' => $dates[0], 'period_end' => $dates[1],
                    'rating_count' => $count, 'rating_sum' => $sum, 'distribution' => json_encode($distribution, JSON_THROW_ON_ERROR), 'file_hash' => $hash];
            }
        } finally {
            fclose($stream);
        }
        if ($rows === []) {
            throw new \DomainException('Пустой экспорт.');
        }

        $apply = function () use ($commit, $rows, $hash): array {
            $existing = DB::table('ozon_rating_snapshots')->when($commit, fn ($q) => $q->lockForUpdate())->get();
            if ($existing->contains(fn ($r) => $r->file_hash !== $hash)) {
                throw new \DomainException('Другой снимок уже загружен. Сначала согласуйте его замену; периоды нельзя суммировать.');
            }
            $stats = ['read' => count($rows), 'ready' => 0, 'unchanged' => 0, 'missing' => 0, 'ambiguous' => 0, 'ratings' => 0, 'sum' => 0];
            $issues = [];
            foreach ($rows as $row) {
                try {
                    $product = $this->catalog->match($row['article'], lock: $commit);
                    if (($product && ! OzonSelectedReviewImport::matchesExactly($product, $row['article']))
                        || OzonSelectedReview::where('article_key', hash('sha256', $row['article']))->where('ozon_sku', '!=', $row['ozon_sku'])->exists()) {
                        throw new \DomainException('Несовпадение артикула/SKU.');
                    }
                } catch (\DomainException) {
                    $stats['ambiguous']++;
                    $issues['ambiguous'][] = $row['article'];
                    continue;
                }
                if (! $product || ! Product::catalogItems()->soldSeparately()->whereKey($product->id)->exists()) {
                    $stats['missing']++;
                    $issues['missing'][] = $row['article'];
                    continue;
                }
                $prior = $existing->firstWhere('product_id', $product->id);
                if ($prior) {
                    if ($prior->article !== $row['article'] || $prior->ozon_sku !== $row['ozon_sku']) {
                        throw new \DomainException('Сопоставление существующего снимка изменилось.');
                    }
                    $stats['unchanged']++;
                } else {
                    $stats['ready']++;
                    if ($commit) {
                        DB::table('ozon_rating_snapshots')->insert(['product_id' => $product->id, ...$row]);
                    }
                }
                $stats['ratings'] += $row['rating_count'];
                $stats['sum'] += $row['rating_sum'];
            }
            return ['stats' => $stats, 'issues' => $issues, 'sha256' => $hash];
        };
        $result = $commit ? Cache::lock('ozon_rating_snapshot_import', 300)->block(15, fn () => DB::transaction($apply, 3)) : $apply();
        if ($commit) {
            Cache::forever('catalog_rating_revision:all', (string) Str::uuid());
        }
        return $result;
    }
}
