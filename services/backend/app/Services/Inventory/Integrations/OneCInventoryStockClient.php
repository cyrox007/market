<?php

declare(strict_types=1);

namespace App\Services\Inventory\Integrations;

use Illuminate\Support\Facades\Http;

/**
 * Узкий HTTP-клиент остатков 1С.
 *
 * Не импортирует товар и не меняет модели приложения.
 */
class OneCInventoryStockClient
{
    private const DEFAULT_BASE_URL = 'http://api.svetofor-mebel.ru';

    private string $baseUrl;
    private string $apiKey;
    private int $timeout;
    private string $productStocksPathTemplate;

    public function __construct()
    {
        $config = config('catalog_import.config.svetofor_1c', []);
        $baseUrl = trim((string) ($config['base_url'] ?? ''));

        $this->baseUrl = rtrim(
            $baseUrl !== '' ? $baseUrl : self::DEFAULT_BASE_URL,
            '/'
        );
        $this->apiKey = (string) ($config['api_key'] ?? '');
        $this->timeout = max(
            1,
            (int) ($config['stock_refresh_timeout'] ?? $config['timeout'] ?? 30)
        );
        $this->productStocksPathTemplate = (string) (
            $config['stock_product_path_template']
            ?? '/api/v1/integration/1c/v2/cache/products/{external_id}/stocks'
        );
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function fetchProductStocks(string $externalId, bool $strict = false): array
    {
        $externalId = trim($externalId);

        if ($externalId === '') {
            throw new \InvalidArgumentException('external_id 1С не может быть пустым.');
        }

        $path = str_replace(
            '{external_id}',
            rawurlencode($externalId),
            $this->productStocksPathTemplate
        );

        $request = Http::timeout($strict ? min(12, $this->timeout) : $this->timeout)
            ->withHeaders($this->requestHeaders());
        if ($strict) {
            if (parse_url($this->baseUrl, PHP_URL_SCHEME) !== 'https') {
                throw new \RuntimeException('api_configuration');
            }
            $request->connectTimeout(min(5, $this->timeout))->withOptions([
                'allow_redirects' => false,
                'progress' => static function ($downloadTotal, $downloaded): void {
                    if ($downloadTotal > 262144 || $downloaded > 262144) {
                        throw new \UnexpectedValueException('invalid_snapshot');
                    }
                },
            ]);
        }
        $response = $request->get($this->baseUrl . '/' . ltrim($path, '/'));

        if (! $response->successful()) {
            if ($strict) {
                throw new \RuntimeException('api_failure');
            }
            throw new \RuntimeException(
                "1C stock API failed for {$externalId}: {$response->status()} {$response->body()}"
            );
        }

        if ($strict && strlen($response->body()) > 262144) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        $payload = $response->json();

        if ($strict) {
            return $this->validatedRows($payload);
        }
        if (! is_array($payload)) {
            throw new \RuntimeException(
                "1C stock API returned invalid JSON for {$externalId}."
            );
        }

        $rows = $this->unwrapRows($payload);

        return array_values(array_filter($rows, 'is_array'));
    }

    /** Legacy documented read-only price route; zero is an uninitialized value. */
    public function fetchProductBasePrice(string $externalId): ?string
    {
        $path = '/api/v1/integration/1c/v2/cache/products/'.rawurlencode($externalId).'/price';
        $payload = $this->boundedRead($path, [], 8192);
        if (! is_array($payload) || ($payload['externalId'] ?? null) !== $externalId
            || ! array_key_exists('price', $payload)) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        $price = $payload['price'];
        if (! is_numeric($price) || ! is_finite((float) $price) || (float) $price < 0
            || (float) $price > 99999999.99 || abs(round((float) $price,2)-(float) $price) > 0.000001) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        return (float) $price > 0 ? number_format((float) $price,2,'.','') : null;
    }

    /** Read one recent change list, only IDs; never import its products. */
    public function fetchChangedProductIds(string $changedAfter): array
    {
        $payload = $this->boundedRead('/api/v1/integration/1c/v2/cache/products/stock-changed',
            ['changedAfter'=>$changedAfter], 4194304);
        if (! is_array($payload) || ! array_is_list($payload) || count($payload) > 30000) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        $ids = [];
        foreach ($payload as $row) {
            $id = $row['externalId'] ?? null;
            if (! is_string($id) || trim($id) !== $id || $id === '' || mb_strlen($id) > 36
                || isset($ids[$id])) {
                throw new \UnexpectedValueException('invalid_snapshot');
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    private function boundedRead(string $path, array $query, int $maxBytes): mixed
    {
        if (parse_url($this->baseUrl, PHP_URL_SCHEME) !== 'https') {
            throw new \RuntimeException('api_configuration');
        }
        $headers = ['Accept'=>'application/json'];
        if ($this->apiKey !== '') {
            $headers['X-API-TOKEN'] = $this->apiKey;
        }
        $response = Http::timeout(min(12,$this->timeout))->connectTimeout(min(5,$this->timeout))
            ->withHeaders($headers)->withOptions([
                'allow_redirects'=>false,
                'progress'=>static function ($total,$downloaded) use ($maxBytes): void {
                    if ($total > $maxBytes || $downloaded > $maxBytes) {
                        throw new \UnexpectedValueException('invalid_snapshot');
                    }
                },
            ])->get($this->baseUrl.$path,$query);
        if (! $response->successful()) {
            throw new \RuntimeException('api_failure');
        }
        if (strlen($response->body()) > $maxBytes) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        return $response->json();
    }

    /** Bounded read-only request; exactly one response entry per requested external ID. */
    public function fetchProductSnapshots(array $externalIds): array
    {
        if (count($externalIds) < 1 || count($externalIds) > 200 || count(array_unique($externalIds)) !== count($externalIds)
            || parse_url($this->baseUrl, PHP_URL_SCHEME) !== 'https') {
            throw new \RuntimeException('api_configuration');
        }
        foreach ($externalIds as $id) {
            if (! is_string($id) || trim($id) !== $id || $id === '' || mb_strlen($id) > 36) {
                throw new \UnexpectedValueException('invalid_snapshot');
            }
        }
        $headers = ['Accept' => 'application/json'];
        if ($this->apiKey !== '') {
            $headers['X-API-TOKEN'] = $this->apiKey;
        }
        $path = (string) config('catalog_import.config.svetofor_1c.stock_bulk_path', '/api/v1/integration/1c/v2/cache/products/snapshot');
        $response = Http::timeout(min(12, $this->timeout))->connectTimeout(min(5, $this->timeout))
            ->withHeaders($headers)->withOptions([
                'allow_redirects' => false,
                'progress' => static function ($downloadTotal, $downloaded): void {
                    if ($downloadTotal > 8388608 || $downloaded > 8388608) {
                        throw new \UnexpectedValueException('invalid_snapshot');
                    }
                },
            ])->post($this->baseUrl.'/'.ltrim($path, '/'), ['externalIds' => array_values($externalIds)]);
        if (! $response->successful()) {
            throw new \RuntimeException('api_failure');
        }
        if (strlen($response->body()) > 8388608) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        $payload = $response->json();
        if (! is_array($payload) || ($payload['version'] ?? null) !== 1 || ! is_array($payload['items'] ?? null)
            || ! array_is_list($payload['items']) || count($payload['items']) !== count($externalIds)) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        $result = [];
        foreach ($payload['items'] as $entry) {
            $id = $entry['externalId'] ?? null;
            if (! is_string($id) || ! in_array($id, $externalIds, true) || array_key_exists($id, $result)
                || ! array_key_exists('price', $entry) || ! array_key_exists('stocks', $entry)) {
                throw new \UnexpectedValueException('invalid_snapshot');
            }
            $status = $entry['status'] ?? null;
            if (in_array($status, ['missing', 'stocks_limit'], true)) {
                if ($entry['price'] !== null || $entry['stocks'] !== null) {
                    throw new \UnexpectedValueException('invalid_snapshot');
                }
                $result[$id] = ['status' => $status];
                continue;
            }
            if ($status !== 'found') {
                throw new \UnexpectedValueException('invalid_snapshot');
            }
            try {
                $rows = $this->validatedRows($entry['stocks']);
                $price = $entry['price'];
                if ($price !== null && (! is_string($price) || ! preg_match('/^\d{1,8}\.\d{2}$/D', $price) || (float) $price <= 0)) {
                    throw new \UnexpectedValueException('invalid_snapshot');
                }
                $result[$id] = ['status' => 'found', 'stocks' => $rows, 'price' => $price];
            } catch (\UnexpectedValueException) {
                $result[$id] = ['status' => 'invalid_snapshot'];
            }
        }
        return $result;
    }

    /** A complete, nonempty stock snapshot is required for automatic changes. */
    private function validatedRows(mixed $payload): array
    {
        if (! is_array($payload)) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        // The documented v2 endpoint returns a bare complete list. A wrapper
        // might be a partial/paginated response; automatic mode fails closed.
        $rows = $payload;
        if (! array_is_list($rows) || $rows === [] || count($rows) > 500) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        $seen = [];
        $validated = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new \UnexpectedValueException('invalid_snapshot');
            }
            $id = $row['stockId'] ?? $row['stock_id'] ?? $row['warehouseId'] ?? $row['warehouse_id'] ?? null;
            $quantity = $row['count'] ?? $row['quantity'] ?? $row['stock'] ?? null;
            if (! is_string($id) || trim($id) === '' || mb_strlen(trim($id)) > 36
                || ! is_numeric($quantity) || ! is_finite((float) $quantity) || (float) $quantity < 0
                || round((float) $quantity) > 999999999) {
                throw new \UnexpectedValueException('invalid_snapshot');
            }
            $canonical = mb_strtolower(trim($id));
            if (isset($seen[$canonical])) {
                throw new \UnexpectedValueException('invalid_snapshot');
            }
            $seen[$canonical] = true;
            $name = $row['stockName'] ?? $row['stock_name'] ?? $row['warehouseName'] ?? $row['warehouse_name'] ?? $id;
            $validated[] = ['stockId'=>trim($id),'count'=>$quantity,'stockName'=>is_string($name) ? mb_substr($name,0,255) : trim($id)];
        }

        return $validated;
    }

    /**
     * @return list<mixed>
     */
    private function unwrapRows(array $payload): array
    {
        foreach (['data', 'items', 'stocks', 'results'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return array_values($payload[$key]);
            }
        }

        return array_is_list($payload) ? array_values($payload) : [$payload];
    }

    /**
     * @return array<string,string>
     */
    private function requestHeaders(): array
    {
        $headers = ['Accept' => 'application/json'];

        if ($this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }

        return $headers;
    }
}
