<?php
namespace Tests\Feature;

use App\Jobs\DeliverTelegramReply;
use App\Models\TelegramCallback;
use App\Models\TelegramDialogue;
use App\Models\TelegramReply;
use App\Models\TelegramUpdate;
use App\Services\Telegram\ReplyDelivery;
use App\Services\Telegram\TelegramTransport;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TelegramAdapterTest extends TestCase
{
    private const SECRET = 'synthetic_webhook_secret_never_real_1234';
    private const URL = '/api/v1/integration/telegram/test/webhook';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['telegram.enabled' => true, 'telegram.bots.test' => [
            'id' => 123456, 'token' => '123456:synthetic_token_not_real_abcdefghijklmnop', 'secret' => self::SECRET,
        ], 'telegram.bots.production' => ['id' => null, 'token' => null, 'secret' => null]]);
    }

    private function message(int $id, string $text = '/start', int $chat = 123456789): array
    {
        return ['update_id' => $id, 'message' => ['message_id' => 1, 'text' => $text, 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat, 'is_bot' => false]]];
    }

    private function callbackUpdate(int $id, string $data, int $chat = 123456789): array
    {
        return ['update_id' => $id, 'callback_query' => ['id' => 'test_callback_'.$id, 'data' => $data, 'from' => ['id' => $chat, 'is_bot' => false], 'message' => ['message_id' => 1, 'chat' => ['id' => $chat, 'type' => 'private']]]];
    }

    private function deliver(array $update)
    {
        return $this->postJson(self::URL, $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET]);
    }

    private function confirmLatestMessage(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        app(ReplyDelivery::class)->process(TelegramReply::where('method', 'send')->latest('id')->firstOrFail()->id, app(TelegramTransport::class));
    }

    public function test_disabled_wrong_secret_other_profile_and_non_private_updates_do_not_create_state(): void
    {
        config(['telegram.enabled' => false]);
        $this->deliver($this->message(1))->assertNotFound();
        config(['telegram.enabled' => true]);
        $this->postJson(self::URL, $this->message(1))->assertNotFound();
        $this->postJson(self::URL, $this->message(1), ['X-Telegram-Bot-Api-Secret-Token' => 'incorrect'])->assertNotFound();
        $this->postJson(str_replace('/test/', '/production/', self::URL), $this->message(1), ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertNotFound();
        $group = $this->message(2); $group['message']['chat']['type'] = 'group';
        $this->deliver($group)->assertNoContent();
        $this->deliver(['update_id' => 3, 'channel_post' => []])->assertNoContent();
        $this->deliver(['update_id' => '4'])->assertStatus(400);
        $this->deliver($this->message(5, str_repeat('x', 65536)))->assertStatus(413);
        $this->assertSame(0, TelegramDialogue::count()); $this->assertSame(0, TelegramUpdate::count());
        Queue::assertNothingPushed(); Http::assertNothingSent();
    }

    public function test_duplicate_and_restart_persist_state_and_callbacks_are_single_use(): void
    {
        $orders = \App\Models\Order\Order::count();
        $this->deliver($this->message(100))->assertNoContent();
        $token = TelegramReply::first()->parameters['keyboard']['inline_keyboard'][0][0]['callback_data'];
        $this->assertLessThanOrEqual(64, strlen($token));
        $this->assertNotContains($token, TelegramCallback::pluck('digest')->all());
        $this->deliver($this->message(100))->assertNoContent();
        $this->assertSame(1, TelegramUpdate::count()); $this->assertSame(1, TelegramReply::count());
        $this->confirmLatestMessage();
        // New service objects use persisted state; a foreign private chat must not consume the button.
        $this->app->forgetInstance(\App\Services\Telegram\DialogueProcessor::class);
        $this->deliver($this->callbackUpdate(101, $token, 9999))->assertNoContent();
        $this->assertSame(1, TelegramCallback::count());
        $wrongMessage = $this->callbackUpdate(102, $token); $wrongMessage['callback_query']['message']['message_id'] = 999;
        $this->deliver($wrongMessage)->assertNoContent();
        $this->assertSame(1, TelegramCallback::count());
        $this->deliver($this->callbackUpdate(103, $token))->assertNoContent();
        $this->deliver($this->callbackUpdate(103, $token))->assertNoContent();
        $this->deliver($this->callbackUpdate(104, $token))->assertNoContent();
        $this->assertSame(0, TelegramCallback::count());
        $this->assertSame(2, TelegramDialogue::where('chat_id', 123456789)->firstOrFail()->revision);
        $this->assertSame(1, TelegramReply::where('method', 'edit')->count());
        $this->assertSame(4, TelegramReply::where('method', 'ack')->count());
        $this->assertSame($orders, \App\Models\Order\Order::count());
        Http::assertSentCount(1);
    }

    public function test_old_revision_expiry_out_of_order_and_unrecognized_text(): void
    {
        $this->deliver($this->message(10))->assertNoContent();
        $token = TelegramReply::first()->parameters['keyboard']['inline_keyboard'][0][0]['callback_data'];
        $this->deliver($this->message(11, '/cancel'))->assertNoContent();
        $this->deliver($this->message(9))->assertNoContent();
        $this->deliver($this->callbackUpdate(12, $token))->assertNoContent();
        $this->assertSame('idle', TelegramDialogue::first()->stage);
        $this->deliver($this->message(13, 'personal@example.invalid'))->assertNoContent();
        $this->deliver($this->message(14, '/resume'))->assertNoContent();
        $token = TelegramReply::where('method', 'send')->latest('id')->first()->parameters['keyboard']['inline_keyboard'][0][0]['callback_data'];
        $this->confirmLatestMessage();
        $this->travel(16)->minutes();
        $this->deliver($this->callbackUpdate(15, $token))->assertNoContent();
        $this->assertSame(0, TelegramReply::where('method', 'edit')->count());
        $this->assertSame(3, TelegramDialogue::first()->revision);
        $this->assertStringNotContainsString('personal@example.invalid', json_encode(TelegramReply::all()->toArray()));
    }

    public function test_retry_after_is_persisted_and_duplicate_worker_cannot_send_twice(): void
    {
        $this->deliver($this->message(1))->assertNoContent();
        $id = TelegramReply::first()->id;
        Http::fake(['https://api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 15]], 429)
            ->push(['ok' => true, 'result' => ['message_id' => 123]], 200)]);
        $delivery = app(ReplyDelivery::class); $transport = app(TelegramTransport::class);
        $delivery->process($id, $transport);
        $this->assertSame('pending', TelegramReply::find($id)->state);
        $this->assertSame(1, TelegramReply::find($id)->attempts);
        $delivery->process($id, $transport); Http::assertSentCount(1);
        $this->travel(15)->seconds();
        $delivery->process($id, $transport); $delivery->process($id, $transport);
        $this->assertSame('sent', TelegramReply::find($id)->state);
        $this->assertNull(TelegramReply::find($id)->parameters);
        Http::assertSentCount(2);
    }

    public function test_uncertain_send_and_expired_worker_are_not_resubmitted(): void
    {
        $this->deliver($this->message(1))->assertNoContent();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false], 503)]);
        $delivery = app(ReplyDelivery::class); $transport = app(TelegramTransport::class);
        $reply = TelegramReply::first();
        $delivery->process($reply->id, $transport); $delivery->process($reply->id, $transport);
        $this->assertSame('unknown', $reply->fresh()->state); Http::assertSentCount(1);
        $this->deliver($this->message(2, '/resume'))->assertNoContent();
        $reply = TelegramReply::latest('id')->first();
        $reply->update(['state' => 'sending', 'attempts' => 1, 'lease_until' => now()->subSecond()]);
        $delivery->process($reply->id, $transport);
        $this->assertSame('unknown', $reply->fresh()->state); Http::assertSentCount(1);
    }

    public function test_failure_rolls_back_update_dialogue_callback_and_reply_before_acknowledgement(): void
    {
        TelegramReply::creating(static function (): never { throw new \RuntimeException('synthetic failure'); });
        try { $this->deliver($this->message(19))->assertStatus(503); }
        finally { TelegramReply::flushEventListeners(); }
        $this->assertSame(0, TelegramUpdate::count());
        $this->assertSame(0, TelegramDialogue::count());
        $this->assertSame(0, TelegramCallback::count());
        $this->assertSame(0, TelegramReply::count());
        $this->deliver($this->message(19))->assertNoContent();
        $this->assertSame(1, TelegramReply::count());
        Http::assertNothingSent();
    }

    public function test_stale_reply_and_disabled_profile_do_not_reach_transport(): void
    {
        $this->deliver($this->message(1))->assertNoContent();
        $this->deliver($this->message(2, '/resume'))->assertNoContent();
        $delivery = app(ReplyDelivery::class); $transport = app(TelegramTransport::class);
        $old = TelegramReply::first();
        $delivery->process($old->id, $transport);
        $this->assertSame('skipped', $old->fresh()->state);
        $new = TelegramReply::latest('id')->first();
        config(['telegram.enabled' => false]);
        $delivery->process($new->id, $transport);
        $this->assertSame('pending', $new->fresh()->state);
        Http::assertNothingSent();
    }

    public function test_rate_limit_beyond_expiry_does_not_schedule_early_retry(): void
    {
        $this->deliver($this->message(1))->assertNoContent();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 3600]], 429)]);
        $reply = TelegramReply::first();
        $delivery = app(ReplyDelivery::class); $transport = app(TelegramTransport::class);
        $delivery->process($reply->id, $transport);
        $this->assertSame('failed', $reply->fresh()->state);
        $this->assertSame('retry_budget_exhausted', $reply->fresh()->reason);
        $this->assertNull($reply->fresh()->parameters);
        $delivery->process($reply->id, $transport); Http::assertSentCount(1);
    }

    public function test_recovery_and_bounded_retention_without_external_requests(): void
    {
        $this->deliver($this->message(1))->assertNoContent();
        $delivery = app(ReplyDelivery::class);
        $this->assertSame(1, $delivery->recover());
        Queue::assertPushed(DeliverTelegramReply::class);
        $this->travel(16)->minutes();
        config(['telegram.enabled' => false]);
        $delivery->prune();
        $this->assertNull(TelegramReply::first()->parameters);
        $this->assertSame(0, TelegramCallback::count());
        $this->travel(8)->days(); $delivery->prune();
        $this->assertSame(0, TelegramUpdate::count());
        $this->assertSame(0, TelegramDialogue::count());
        $this->assertSame(0, TelegramReply::count()); Http::assertNothingSent();
    }
}
