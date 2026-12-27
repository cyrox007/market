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
