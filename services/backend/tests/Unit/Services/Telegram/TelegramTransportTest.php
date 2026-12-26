<?php

namespace Tests\Unit\Services\Telegram;

use App\Services\Telegram\BotProfile;
use App\Services\Telegram\TelegramTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TelegramTransportTest extends TestCase
{
    private const TOKEN = '123456789:synthetic_test_token_not_valid';
    private const SECRET = 'synthetic_webhook_secret_never_real';
    private const URL = 'https://api.telegram.org/bot'.self::TOKEN.'/';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'telegram.enabled' => true,
            'telegram.bots.test' => ['id' => 123456789, 'token' => self::TOKEN, 'secret' => self::SECRET],
            'telegram.bots.production' => ['id' => null, 'token' => null, 'secret' => null],
        ]);
    }

    public function test_send_edit_callback_use_fixed_post_plain_text_and_secure_options(): void
    {
        Http::fake(function (Request $request, array $options) {
            self::assertTrue($options['verify']);
            self::assertFalse($options['allow_redirects']);
            self::assertFalse($options['debug']);
            self::assertSame(2, $options['connect_timeout']);
            self::assertSame(5, $options['timeout']);
            self::assertSame('POST', $request->method());
            self::assertTrue($request->hasHeader('Content-Type', 'application/json'));
            return match ($request->url()) {
                self::URL.'sendMessage', self::URL.'editMessageText' => Http::response(['ok' => true, 'result' => ['message_id' => 42, 'private_unneeded_data' => 'not propagated']]),
                self::URL.'answerCallbackQuery' => Http::response(['ok' => true, 'result' => true]),
                default => self::fail('Unexpected URL in fake request.'),
            };
        });
        $bot = BotProfile::fromConfig('test');
        $transport = app(TelegramTransport::class);
        $keyboard = ['inline_keyboard' => [[['text' => 'Каталог', 'callback_data' => 'opaque-v1']]]];
        $sent = $transport->sendMessage($bot, 123, '<b>literal</b> [текст]', $keyboard);
        $edit = $transport->editMessageText($bot, 123, 42, 'Следующий шаг', $keyboard);
        $answer = $transport->answerCallbackQuery($bot, 'abc-string-id');
        self::assertSame('sent', $sent->status);
        self::assertSame(42, $sent->messageId);
        self::assertSame('sent', $edit->status);
        self::assertSame(42, $edit->messageId);
        self::assertSame('sent', $answer->status);
        self::assertNull($answer->messageId);
        self::assertStringNotContainsString('private_unneeded_data', json_encode($sent));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->url() === self::URL.'sendMessage'
            && $request->data() === ['chat_id' => 123, 'text' => '<b>literal</b> [текст]', 'link_preview_options' => ['is_disabled' => true], 'reply_markup' => $keyboard]);
        Http::assertSent(fn (Request $request) => $request->url() === self::URL.'editMessageText' && $request['message_id'] === 42);
        Http::assertSent(fn (Request $request) => $request->url() === self::URL.'answerCallbackQuery' && $request->data() === ['callback_query_id' => 'abc-string-id']);
    }

    public static function responses(): array
    {
        return [
            'explicit rate limit' => [429, ['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 17]], 'retry', 'rate_limited', 17],
            'invalid rate limit' => [429, ['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 0]], 'ambiguous', 'invalid_retry_after', null],
            'absurd rate limit' => [429, ['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 90000]], 'ambiguous', 'invalid_retry_after', null],
            'forbidden' => [403, ['ok' => false, 'error_code' => 403, 'description' => self::TOKEN], 'rejected', 'forbidden', null],
            'bad request' => [400, ['ok' => false, 'error_code' => 400, 'description' => self::SECRET], 'rejected', 'bad_request', null],
            'server' => [502, ['ok' => false, 'error_code' => 502], 'ambiguous', 'unknown_outcome', null],
            'redirect' => [307, ['ok' => true, 'result' => ['message_id' => 42]], 'ambiguous', 'unknown_outcome', null],
            'bad json' => [200, '<html>synthetic</html>', 'ambiguous', 'invalid_response', null],
            'missing id' => [200, ['ok' => true, 'result' => []], 'ambiguous', 'invalid_response', null],
            'inconsistent status' => [403, ['ok' => false, 'error_code' => 400], 'ambiguous', 'unknown_outcome', null],
            'contradictory status' => [200, ['ok' => false, 'error_code' => 403], 'ambiguous', 'unknown_outcome', null],
        ];
    }

    #[DataProvider('responses')]
    public function test_classifies_single_attempt_without_exposing_provider_response(int $httpStatus, array|string $body, string $status, string $reason, ?int $retryAfter): void
    {
        Http::fake([self::URL.'sendMessage' => Http::response($body, $httpStatus, ['Location' => 'https://example.test/never-follow'])]);
        $result = app(TelegramTransport::class)->sendMessage(BotProfile::fromConfig('test'), 123, 'synthetic');
        self::assertSame($status, $result->status);
        self::assertSame($reason, $result->reason);
        self::assertSame($retryAfter, $result->retryAfter);
        self::assertNull($result->messageId);
        self::assertStringNotContainsString(self::TOKEN, json_encode($result));
        self::assertStringNotContainsString(self::SECRET, json_encode($result));
        Http::assertSentCount(1);
    }

    public function test_connection_failure_is_ambiguous_without_replaying_or_returning_exception(): void
    {
        $attempts = 0;
        Http::fake([self::URL.'sendMessage' => function (Request $request) use (&$attempts) {
            $attempts++;
            return Http::failedConnection('Synthetic timeout at '.self::URL)($request);
        }]);
        $result = app(TelegramTransport::class)->sendMessage(BotProfile::fromConfig('test'), 123, 'synthetic');
        self::assertSame(1, $attempts);
        self::assertSame('ambiguous', $result->status);
        self::assertSame('connection_failure', $result->reason);
        self::assertNull($result->retryAfter);
        self::assertStringNotContainsString(self::TOKEN, json_encode($result));
    }

    public function test_disable_or_rotation_rejects_stale_profile_and_serialization_is_forbidden(): void
    {
        $bot = BotProfile::fromConfig('test');
        self::assertSame('test', $bot->name);
        self::assertSame(123456789, $bot->botId);
        self::assertStringNotContainsString(self::TOKEN, print_r($bot, true));
        self::assertStringNotContainsString(self::SECRET, json_encode($bot));
        try {
            serialize($bot);
            self::fail('Serialization of credentials must be blocked.');
        } catch (LogicException $exception) {
            self::assertStringNotContainsString(self::TOKEN, $exception->getMessage());
        }
        $transport = app(TelegramTransport::class);
        config(['telegram.enabled' => false]);
        self::assertSame('profile_unavailable', $transport->sendMessage($bot, 123, 'synthetic')->reason);
        config(['telegram.enabled' => true, 'telegram.bots.test.secret' => str_repeat('r', 32)]);
        self::assertSame('profile_unavailable', $transport->sendMessage($bot, 123, 'synthetic')->reason);
        Http::assertNothingSent();
    }

    public function test_profiles_must_match_environment_and_use_distinct_complete_credentials(): void
    {
        $other = ['id' => 987654321, 'token' => '987654321:synthetic_production_not_valid', 'secret' => str_repeat('p', 32)];
        config(['telegram.bots.production' => $other]);
        foreach ([['test', ['telegram.bots.production.secret' => self::SECRET]], ['test', ['telegram.bots.production.token' => null]], ['test', ['telegram.bots.test.token' => '987654321:synthetic_wrong_bot_token']], ['production', []]] as [$name, $mutation]) {
            config(['telegram.bots.production' => $other, 'telegram.bots.test.token' => self::TOKEN] + $mutation);
            // Apply mutating dotted keys after resetting full profiles.
            config($mutation);
            try {
                BotProfile::fromConfig($name);
                self::fail('Misconfigured profile must be rejected.');
            } catch (LogicException $exception) {
                self::assertStringNotContainsString(self::TOKEN, $exception->getMessage());
                self::assertStringNotContainsString(self::SECRET, $exception->getMessage());
            }
        }
        config(['telegram.bots.test.token' => self::TOKEN]);
        self::assertSame('test', BotProfile::fromConfig('test')->name);
        app()->instance('env', 'production');
        try {
            self::assertSame('production', BotProfile::fromConfig('production')->name);
            try {
                BotProfile::fromConfig('test');
                self::fail('Production must not send using test profile.');
            } catch (LogicException $exception) {
                self::assertStringNotContainsString(self::SECRET, $exception->getMessage());
            }
        } finally {
            app()->instance('env', 'testing');
        }
        Http::assertNothingSent();
    }

    public function test_pure_webhook_settings_and_reject_unsafe_input_before_transport(): void
    {
        $bot = BotProfile::fromConfig('test');
        $transport = app(TelegramTransport::class);
        self::assertSame(['start', 'resume', 'help', 'cancel', 'catalog', 'search', 'region', 'cart', 'checkout', 'orders', 'notifications'], array_column($transport->commands(), 'command'));
        self::assertSame(['commands' => $transport->commands(), 'scope' => ['type' => 'all_private_chats']], $transport->commandSettings());
        self::assertSame([
            'url' => 'https://example.test/webhook/test', 'secret_token' => self::SECRET,
            'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => false, 'max_connections' => 10,
        ], $transport->webhookSettings($bot, 'https://example.test/webhook/test'));
        foreach ([
            fn () => $transport->webhookSettings($bot, 'http://example.test/webhook/test'),
            fn () => $transport->webhookSettings($bot, 'https://someone@example.test/webhook/test'),
            fn () => $transport->webhookSettings($bot, 'https://example.test/webhook/test?secret=unsafe'),
            fn () => $transport->webhookSettings($bot, 'https://example.test/webhook/test', ['channel_post']),
            fn () => $transport->sendMessage($bot, -123, 'group'),
            fn () => $transport->sendMessage($bot, 123, str_repeat('x', 4097)),
            fn () => $transport->sendMessage($bot, 123, 'bad', ['inline_keyboard' => [[['text' => 'bad', 'callback_data' => str_repeat('x', 65)]]]]),
            fn () => $transport->sendMessage($bot, 123, 'bad', ['inline_keyboard' => [[['text' => 'bad', 'url' => 'https://example.test']]]]),
            fn () => $transport->editMessageText($bot, 123, 0, 'bad'),
            fn () => $transport->answerCallbackQuery($bot, 'abc', str_repeat('x', 201)),
        ] as $call) {
            try {
                $call();
                self::fail('Invalid input must not reach transport.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringNotContainsString(self::TOKEN, $exception->getMessage());
            }
        }
        Http::assertNothingSent();
    }
}
