<?php
namespace App\Http\Controllers\Api;

use App\Services\Telegram\BotProfile;
use App\Services\Telegram\DialogueProcessor;
use App\Services\Telegram\IncomingUpdate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class TelegramWebhookController
{
    public function __invoke(Request $request, string $telegramProfile, DialogueProcessor $processor): Response
    {
        try { $bot = BotProfile::fromConfig($telegramProfile); }
        catch (Throwable) { return response('', 404); }
        $actual = $request->headers->all('x-telegram-bot-api-secret-token');
        if (count($actual) !== 1 || ! is_string($actual[0]) || strlen($actual[0]) > 256 || ! hash_equals($bot->webhookSecret(), $actual[0])) {
            return response('', 404);
        }
        if (! $request->isJson()) { return response('', 415); }
        $body = $request->getContent();
        if (strlen($body) > 65536) { return response('', 413); }
        try {
            $raw = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($raw)) { return response('', 400); }
            $update = IncomingUpdate::parse($raw);
        } catch (JsonException|InvalidArgumentException) { return response('', 400); }
        try {
            if ($update) { $processor->receive($bot, $update); }
        } catch (Throwable $e) {
            // No exception message: database and HTTP errors may contain private data.
            logger()->warning('telegram_update_failed', ['type' => $e::class]);
            return response('', 503);
        }
        return response('', 204)->header('Cache-Control', 'no-store');
    }
}
