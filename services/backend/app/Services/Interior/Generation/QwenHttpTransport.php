<?php

namespace App\Services\Interior\Generation;

use RuntimeException;

/** Bounded HTTPS without redirects, automatic retries, request logging or arbitrary URL destinations. */
final class QwenHttpTransport implements ImageProviderTransport, ResultImageDownloader
{
    public function __construct(private readonly GenerationConfiguration $configuration) {}

    public function request(string $method, string $endpoint, array $headers, #[\SensitiveParameter] ?array $body = null): array
    {
        $c = $this->configuration->settings() ?? throw new RuntimeException('Provider unavailable.');
        $host = $c['workspace'].'.'.$c['region'].'.maas.aliyuncs.com';
        $path = parse_url($endpoint, PHP_URL_PATH);
        if (! (($method === 'POST' && $path === '/api/v1/services/aigc/image-generation/generation') || ($method === 'GET' && is_string($path) && preg_match('~^/api/v1/tasks/[0-9a-f-]{36}$~Di', $path)))) {
            throw new RuntimeException('Invalid provider request.');
        }
        $list = ['Authorization: Bearer '.$c['key'], 'Accept: application/json'];
        foreach ($headers as $name => $value) {
            $list[] = $name.': '.$value;
        }
        [$status, $bytes] = $this->receive($endpoint, [$host], $method, $list, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR), 1024 * 1024);
        $decoded = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('Malformed provider reply.');
        }

        return ['status' => $status, 'body' => $decoded];
    }

    public function download(#[\SensitiveParameter] string $locator): ?string
    {
        $c = $this->configuration->settings();
        if (! $c) {
            return null;
        }
        try {
            [$status, $bytes] = $this->receive($locator, $c['hosts'], 'GET', ['Accept: image/jpeg, image/png, image/webp'], null, 8 * 1024 * 1024);

            return $status === 200 && $bytes !== '' ? $bytes : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function receive(#[\SensitiveParameter] string $url, array $hosts, string $method, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?string $body, int $limit): array
    {
        $parts = strlen($url) <= 8192 && ! preg_match('/[\x00-\x20\x7f]/', $url) && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ! in_array($parts['host'] ?? null, $hosts, true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443) || ! extension_loaded('curl')) {
            throw new RuntimeException('Disallowed provider endpoint.');
        }
        // Pin a verified public IPv4 address for this request. No proxies or redirect to another destination.
        $host = $parts['host'];
        $ips = @gethostbynamel($host);
        if (! is_array($ips) || $ips === []) {
            throw new RuntimeException('Provider address unavailable.');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                throw new RuntimeException('Provider address not public.');
            }
        }
        $curl = curl_init($url);
        $bytes = '';
        try {
            curl_setopt_array($curl, [
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROXY => '', CURLOPT_RESOLVE => [$host.':443:'.$ips[0]],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bytes, $limit): int {
                    if (strlen($bytes) + strlen($chunk) > $limit) {
                        return 0;
                    }
                    $bytes .= $chunk;

                    return strlen($chunk);
                },
            ]);
            if ($body !== null) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
            }
            if (curl_exec($curl) === false) {
                throw new RuntimeException('Provider transport failed.');
            }

            return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $bytes];
        } finally {
            curl_close($curl);
        }
    }
}
