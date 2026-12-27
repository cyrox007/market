<?php

namespace Tests\Feature\Services;

use App\Services\CustomerNotifications\WebPush\BrowserPushTransport;
use App\Services\CustomerNotifications\WebPush\PushProviderClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

class BrowserPushTransportTest extends TestCase
{
    public function test_standard_web_push_encrypts_with_synthetic_keys_and_mock_http_only(): void
    {
        $vapid=VAPID::createVapidKeys(); $browser=VAPID::createVapidKeys();
        config(['customer_notifications.web_push.subject'=>'mailto:push@example.test', 'customer_notifications.web_push.public_key'=>$vapid['publicKey'], 'customer_notifications.web_push.private_key'=>$vapid['privateKey']]);
        $history=[]; $stack=HandlerStack::create(new MockHandler([new Response(201),new Response(410),new Response(503), new Response(302,['Location'=>'https://example.test/never-follow'])]));
        $stack->push(Middleware::history($history));
        $provider=$this->createMock(PushProviderClient::class);
        $provider->expects($this->exactly(4))->method('forEndpoint')->with('https://fcm.googleapis.com/fcm/send/synthetic')->willReturn(new Client(['handler'=>$stack]));
        $transport=new BrowserPushTransport($provider);
        $prepared=['endpoint'=>'https://fcm.googleapis.com/fcm/send/synthetic','public_key'=>$browser['publicKey'],
            'auth_token'=>rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),'payload'=>'{"v":1,"action":"opaque-synthetic"}'];
        self::assertSame('sent',$transport->send($prepared));
        self::assertSame('expired',$transport->send($prepared));
        self::assertSame('uncertain',$transport->send($prepared));
        self::assertSame('rejected',$transport->send($prepared));
        self::assertCount(4,$history);
        foreach ($history as $entry) {
            $request=$entry['request'];
            self::assertSame('POST',$request->getMethod());
            self::assertSame('aes128gcm',$request->getHeaderLine('Content-Encoding'));
            self::assertStringContainsString('vapid',strtolower($request->getHeaderLine('Authorization')));
            self::assertStringNotContainsString('opaque-synthetic',(string)$request->getBody());
            self::assertSame('300',$request->getHeaderLine('TTL'));
        }
    }
}
