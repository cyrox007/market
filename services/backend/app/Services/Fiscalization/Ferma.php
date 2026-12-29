<?php

namespace App\Services\Fiscalization;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class Ferma
{
    private const URL = 'https://ferma.ofd.ru';

    private const TEST_URL = 'https://ferma-test.ofd.ru';

    public function __construct(private readonly bool $sandbox = false) {}

    public static function forSandbox(): self
    {
        return new self(sandbox: true);
    }

    public function submit(array $request): string
    {
        $response = $this->call('POST', '/api/kkt/cloud/receipt', ['Request' => $request['Request']]);
        $id = data_get($response, 'Data.ReceiptId');
        if (! is_string($id) || $id === '' || strlen($id) > 255) {
            throw new RuntimeException('ferma_missing_receipt_id');
        }

        return $id;
    }

    public function status(string $operation, ?string $providerId): array
    {
        $response = $this->call('POST', '/api/kkt/cloud/status', [
            'Request' => $providerId ? ['ReceiptId' => $providerId] : ['InvoiceId' => $operation],
        ]);

        $data = $response['Data'] ?? null;
        $statuses = $response['DataList'] ?? (is_array($data) ? [$data] : null);
        if (! is_array($statuses) || ! array_is_list($statuses)) {
            throw new RuntimeException('ferma_invalid_status_response');
        }
        // The authenticated exact lookup binds a response without echoed IDs.
        // Explicitly different IDs are never accepted.
        foreach ($statuses as $status) {
            if (! is_array($status) || (isset($status['InvoiceId']) && $status['InvoiceId'] !== $operation)
                || ($providerId !== null && isset($status['ReceiptId']) && $status['ReceiptId'] !== $providerId)
                || (isset($status['ReceiptId']) && (! is_string($status['ReceiptId']) || $status['ReceiptId'] === '' || strlen($status['ReceiptId']) > 255))) {
                throw new RuntimeException('ferma_unbound_status_response');
            }
        }

        return $statuses;
    }

    public function health(?string $rnm = null): array
    {
        $filters = $rnm === null
            ? ['deviceId' => (int) app(ConnectionSettings::class)->all()['device_id']]
            : ['rnm' => $rnm];

        return retry(3, fn () => $this->call('GET', '/api/kkt/cloud/stats/cashboxes/extended', $filters),
            700, fn (Throwable $failure) => $failure->getMessage() === 'ferma_health_temporarily_unavailable');
    }

    private function call(string $method, string $path, array $data): array
    {
        try {
            if ($this->sandbox && (! app()->environment('testing') || config('database.default') !== 'sqlite'
                || config('database.connections.sqlite.database') !== ':memory:')) {
                throw new RuntimeException('ferma_sandbox_requires_isolation');
            }
            $http = Http::baseUrl($this->sandbox ? self::TEST_URL : self::URL)->acceptJson()->asJson()->withoutRedirecting()
                ->connectTimeout(3)->timeout(8);
            $settings = app(ConnectionSettings::class)->all();
            $tokenResponse = $http->post('/api/Authorization/CreateAuthToken', [
                'Login' => $settings['login'],
                'Password' => $settings['password'],
            ]);
            $token = $tokenResponse->json('Data.AuthToken');
            if (! $tokenResponse->successful() || ! is_string($token) || $token === '') {
                if ($path === '/api/kkt/cloud/stats/cashboxes/extended' && in_array($tokenResponse->status(), [401, 403], true)) {
                    throw new RuntimeException('ferma_health_auth_rejected');
                }
                throw new RuntimeException($tokenResponse->serverError() ? 'ferma_health_temporarily_unavailable' : '');
            }
            $response = $method === 'GET'
                ? $http->get($path, $data + ['AuthToken' => $token])
                : $http->withQueryParameters(['AuthToken' => $token])->post($path, $data);

            $body = $response->json();
            $error = (int) data_get($body, 'Error.Code');
            if ($path === '/api/kkt/cloud/status' && $response->status() === 404 && $error === 1004) {
                return ['DataList' => []];
            }
            if ($path === '/api/kkt/cloud/receipt' && $response->status() === 400
                && in_array($error, [1010, 1011, 1017, 1050], true)) {
                throw new FermaValidationRejection(FermaValidationRejection::REASON);
            }
            if (! $response->successful() || ! is_array($body) || ($body['Status'] ?? null) !== 'Success') {
                throw new RuntimeException($response->serverError() ? 'ferma_health_temporarily_unavailable' : '');
            }

            return $body;
        } catch (FermaValidationRejection $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            // Transport exceptions can include the token-bearing request URL.
            if ($path === '/api/kkt/cloud/stats/cashboxes/extended') {
                if ($failure instanceof \Illuminate\Http\Client\ConnectionException || $failure->getMessage() === 'ferma_health_temporarily_unavailable') {
                    throw new RuntimeException('ferma_health_temporarily_unavailable');
                }
                if ($failure->getMessage() === 'ferma_health_auth_rejected') {
                    throw new RuntimeException('ferma_health_auth_rejected');
                }
            }
            throw new RuntimeException('ferma_request_failed');
        }
    }
}
