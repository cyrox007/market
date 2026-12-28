<?php

namespace App\Services\Interior\Generation;

/** Authenticated transport must not retry POST or log payloads. */
interface ImageProviderTransport
{
    /** @return array{status:int,body:array} */
    public function request(string $method, string $endpoint, array $headers, #[\SensitiveParameter] ?array $body = null): array;
}
