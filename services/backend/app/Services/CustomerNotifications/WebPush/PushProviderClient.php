<?php

namespace App\Services\CustomerNotifications\WebPush;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Psr\Http\Client\ClientInterface;

/** Resolve and pin a public address for the exact permitted HTTPS provider. */
class PushProviderClient
{
    public function forEndpoint(string $endpoint): ?ClientInterface
    {
        $host = Endpoint::host($endpoint);
        $ip = $host ? Endpoint::publicIp($host) : null;
        if (! $host || ! $ip) { return null; }
        $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        return new Client([
            'handler' => HandlerStack::create(new CurlHandler()), 'verify' => true, 'proxy' => '',
            'allow_redirects' => false, 'http_errors' => false, 'timeout' => 15, 'connect_timeout' => 5,
            'curl' => [CURLOPT_RESOLVE => [$host.':443:'.$address], CURLOPT_PROTOCOLS => CURLPROTO_HTTPS],
        ]);
    }
}
