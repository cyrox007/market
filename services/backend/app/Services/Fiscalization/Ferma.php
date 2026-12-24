<?php

namespace App\Services\Fiscalization;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class Ferma
{
    private const URL = 'https://ferma.ofd.ru';

    public function submit(array $request): string
    {
        $response = $this->call('POST', '/api/kkt/cloud/receipt', $request);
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

        $statuses = $providerId ? [$response['Data'] ?? null] : ($response['DataList'] ?? null);
        if (! is_array($statuses) || ! array_is_list($statuses)) {
            throw new RuntimeException('ferma_invalid_status_response');
        }

        return $statuses;
    }

    public function health(): array
    {
        return $this->call('GET', '/api/kkt/cloud/stats/cashboxes/extended', [
            'deviceId' => (int) config('fiscalization.device_id'),
        ]);
    }

    private function call(string $method, string $path, array $data): array
    {
        try {
            $http = Http::baseUrl(self::URL)->acceptJson()->asJson()->withoutRedirecting()
                ->connectTimeout(3)->timeout(8);
            $tokenResponse = $http->post('/api/Authorization/CreateAuthToken', [
                'Login' => config('fiscalization.login'),
                'Password' => config('fiscalization.password'),
            ]);
            $token = $tokenResponse->json('Data.AuthToken');
            if (! $tokenResponse->successful() || ! is_string($token) || $token === '') {
                throw new RuntimeException();
            }
            $response = $method === 'GET'
                ? $http->get($path, $data + ['AuthToken' => $token])
                : $http->withQueryParameters(['AuthToken' => $token])->post($path, $data);

            $body = $response->json();
            if (! $response->successful() || ! is_array($body) || ($body['Status'] ?? null) !== 'Success') {
                throw new RuntimeException();
            }

            return $body;
        } catch (Throwable) {
            // Transport exceptions can include the token-bearing request URL.
            throw new RuntimeException('ferma_request_failed');
        }
    }
}
