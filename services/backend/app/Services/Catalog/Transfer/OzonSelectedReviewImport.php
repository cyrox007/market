<?php

declare(strict_types=1);

namespace App\Services\Catalog\Transfer;

use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Product;
use Illuminate\Support\Facades\DB;

final class OzonSelectedReviewImport
{
    public const HEADER = [
        'Артикул', 'SKU', 'Название товара', 'Номер заказа', 'Статус получения',
        'Текст отзыва', 'Дата публикации', 'Статус отзыва', 'Оценка',
        'Количество фото', 'Количество видео', 'Количество ответов на отзыв',
    ];

    public const MINIMIZED_HEADER = [
        'Артикул', 'SKU', 'Статус получения', 'Текст отзыва', 'Дата публикации', 'Статус отзыва', 'Оценка',
    ];

    public function __construct(private OzonTransfer $catalog) {}

    /** Only the reviewed five-star selection. No marketplace requests, names, order IDs or media. */
    public function run(string $bytes, bool $commit): array
    {
        if (strlen($bytes) > 16_000_000 || ! mb_check_encoding($bytes, 'UTF-8')) {
            throw new \DomainException('Ожидается UTF-8 CSV размером до 16 МБ.');
        }
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes);
            rewind($stream);
            $header = fgetcsv($stream, 0, ';', '"', '');
            if ($header !== self::HEADER && $header !== self::MINIMIZED_HEADER) {
                throw new \DomainException('Заголовок не соответствует выгрузке отзывов Ozon.');
            }
            $stats = array_fill_keys(['read', 'excluded', 'invalid', 'missing', 'ambiguous', 'duplicate', 'ready', 'rating_only'], 0);
            $skuByArticle = [];
            $rows = [];
            while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                $stats['read']++;
                if (count($row) !== count($header)) {
                    $stats['invalid']++;
                    continue;
                }
                if ($header === self::HEADER) {
                    $row = [$row[0], $row[1], $row[4], $row[5], $row[6], $row[7], $row[8]];
                }
                if ($row[6] !== '5' || $row[2] !== 'Получен') {
                    $stats['excluded']++;
                    continue;
                }
                [$article, $sku] = [$row[0], $row[1]];
                $comment = $row[3];
                $date = $row[4];
                $parsed = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $date)
                    ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $date, new \DateTimeZone('UTC')) : false;
                if ($article === '' || $article !== trim($article) || mb_strlen($article) > 255
                    || ! preg_match('/\A[0-9]{1,64}\z/', $sku)
                    || ! $parsed || $parsed->format('Y-m-d\TH:i:s\Z') !== $date
                    || ! in_array($row[5], ['Новый', 'Обработан', 'Просмотрен'], true)
                    || strlen($comment) > 60_000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $comment)) {
                    $stats['invalid']++;
                    continue;
                }
                $skuByArticle[$article][$sku] = true;
                $rows[] = [
                    'article' => $article, 'article_key' => hash('sha256', $article), 'ozon_sku' => $sku, 'source_published_at' => $date,
                    'rating' => 5, 'comment' => $comment, 'has_text' => preg_match('/[^\p{Z}\s]/u', $comment) === 1,
                    'fingerprint' => hash('sha256', json_encode([$article, $sku, $date, str_replace(["\r\n", "\r"], "\n", $comment), 5], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                ];
            }
        } finally {
            fclose($stream);
        }

        $apply = function () use ($commit, $rows, $skuByArticle, $stats): array {
            $seen = [];
            $issues = [];
            foreach ($rows as $row) {
                $article = $row['article'];
                try {
                    if (count($skuByArticle[$article]) > 1) {
                        throw new \DomainException('Несколько SKU Ozon для артикула.');
                    }
                    $product = $this->catalog->match($article, lock: $commit);
                    if (($product && ! self::matchesExactly($product, $article))
                        || OzonSelectedReview::where('article_key', $row['article_key'])->where('ozon_sku', '!=', $row['ozon_sku'])->exists()
                        || ($product && DB::table('ozon_rating_snapshots')->where('product_id', $product->id)
                            ->where('ozon_sku', '!=', $row['ozon_sku'])->exists())) {
                        throw new \DomainException('Код не совпадает точно.');
                    }
                } catch (\DomainException) {
                    $stats['ambiguous']++;
                    $issues['ambiguous'][$article] = true;
                    continue;
                }
                if (! $product) {
                    $stats['missing']++;
                    $issues['missing'][$article] = true;
                    continue;
                }
                $existing = OzonSelectedReview::where('fingerprint', $row['fingerprint'])->first();
                if ($existing && (int) $existing->product_id !== (int) $product->id) {
                    $stats['ambiguous']++;
                    $issues['ambiguous'][$article] = true;
                    continue;
                }
                if ($existing || isset($seen[$row['fingerprint']])) {
                    $stats['duplicate']++;
                    continue;
                }
                $seen[$row['fingerprint']] = true;
                if ($commit) {
                    OzonSelectedReview::create(['product_id' => $product->id, ...$row]);
                }
                $stats['ready']++;
                if (! $row['has_text']) {
                    $stats['rating_only']++;
                }
            }

            return ['stats' => $stats, 'issues' => array_map('array_keys', $issues)];
        };

        return $commit ? DB::transaction($apply, 3) : $apply();
    }

    /** Do not assume the case-insensitive DB collation makes an article an exact match. */
    public static function matchesExactly(Product $product, string $article): bool
    {
        return ((string) $product->external_id === $article || (string) $product->sku === $article)
            && ((string) $product->external_id === '' || (string) $product->external_id === $article);
    }
}
