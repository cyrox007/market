<?php

namespace App\Services\CustomerNotifications\WebPush;

/** Only deployed browser push service hosts; never arbitrary callback URLs. */
final class Endpoint
{
    private const HOSTS = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'];

    public static function host(string $endpoint): ?string
    {
        if (strlen($endpoint) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint)) { return null; }
        $parts = parse_url($endpoint);
        if (! $parts || ($parts['scheme'] ?? null) !== 'https' || ! in_array($parts['host'] ?? null, self::HOSTS, true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || isset($parts['port']) && $parts['port'] !== 443 || empty($parts['path']) || $parts['path'] === '/') { return null; }
        if ($parts['host'] === 'fcm.googleapis.com' && ! str_starts_with($parts['path'], '/fcm/send/')) { return null; }
        if ($parts['host'] === 'updates.push.services.mozilla.com' && ! str_starts_with($parts['path'], '/wpush/')) { return null; }
        return $parts['host'];
    }

    /** Same endpoint separation across the two authorization domains, preserving #281 digests. */
    public static function digestForAudience(string $audience,string $endpoint): string
    {
        $prefix=match($audience){'customer'=>'push-endpoint:','staff'=>'staff-push-endpoint:',default=>throw new \InvalidArgumentException('Unknown push audience')};
        return hash_hmac('sha256',$prefix.$endpoint,(string)config('app.key'));
    }

    public static function base64url(string $value, int $length, bool $public = false): bool
    {
        if (! preg_match('/\A[A-Za-z0-9_-]+\z/', $value)) { return false; }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);
        return is_string($bytes) && strlen($bytes) === $length && (! $public || $bytes[0] === "\x04")
            && rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') === $value;
    }

    public static function publicIp(string $host): ?string
    {
        // Re-check at transport time and pin the approved public address in cURL;
        // the HTTP client cannot re-resolve to a private address or follow redirects.
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        $ips = [];
        foreach ($records ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($ip === null) { continue; }
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE)) { return null; }
            $ips[] = $ip;
        }
        return $ips[0] ?? null;
    }
}
