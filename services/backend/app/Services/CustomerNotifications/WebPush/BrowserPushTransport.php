<?php

namespace App\Services\CustomerNotifications\WebPush;

use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/** RFC8291/VAPID via the existing PHP Web Push package; no custom crypto. */
final class BrowserPushTransport implements PushTransport
{
    public function __construct(private readonly PushProviderClient $provider) {}

    public function send(array $prepared): string
    {
        $client = $this->provider->forEndpoint($prepared['endpoint']);
        if (! $client) { return 'not_started'; }
        $factory = new HttpFactory;
        $webPush = new WebPush(['VAPID' => ($prepared['vapid'] ?? PushChannel::vapid())], ['TTL' => 300, 'urgency' => 'normal'], $client, $factory, $factory);
        $subscription = new Subscription($prepared['endpoint'], $prepared['public_key'], $prepared['auth_token'], 'aes128gcm');
        $result = $webPush->sendOneNotification($subscription, $prepared['payload']);
        $status = $result->getResponse()?->getStatusCode();
        if ($result->isSuccess() && $status !== null && $status >= 200 && $status < 300) { return 'sent'; }
        if ($result->isSubscriptionExpired()) { return 'expired'; }
        if ($status !== null && $status >= 300 && $status < 400) { return 'rejected'; } // no redirect followed
        // Do not infer non-delivery from a timeout, lost response or server error.
        if ($status !== null && $status >= 400 && $status < 500 && $status !== 429) { return 'rejected'; }
        return 'uncertain';
    }
}
