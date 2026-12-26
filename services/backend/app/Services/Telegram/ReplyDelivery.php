<?php
namespace App\Services\Telegram;

use App\Jobs\DeliverTelegramReply;
use App\Models\TelegramCallback;
use App\Models\TelegramDialogue;
use App\Models\TelegramReply;
use App\Models\TelegramUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Never hold a database lock during a Bot API call. A lost send result never triggers another send. */
final class ReplyDelivery
{
    private const MAX_ATTEMPTS = 4;
    private const LEASE_SECONDS = 45;

    public function dispatch(int $id): void
    {
        if (! config('telegram.enabled')) { return; }
        try {
            DeliverTelegramReply::dispatch($id)->onConnection(config('queue_workers.connection', 'database'));
        } catch (Throwable $e) {
            logger()->warning('telegram_reply_enqueue_failed', ['type' => $e::class]);
        }
    }

    public function recover(): int
    {
        if (! config('telegram.enabled')) { return 0; }
        $ids = TelegramReply::query()->whereIn('state', ['pending', 'sending'])
            ->where('available_at', '<=', now())->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->orderBy('id')->limit(100)->pluck('id');
        foreach ($ids as $id) { $this->dispatch((int) $id); }
        return $ids->count();
    }

    public function process(int $id, TelegramTransport $transport): void
    {
        if (! config('telegram.enabled')) { return; }
        $claim = DB::transaction(function () use ($id): ?array {
            $reply = TelegramReply::query()->whereKey($id)->lockForUpdate()->first();
            if (! $reply || ! in_array($reply->state, ['pending', 'sending'], true)
                || $reply->available_at->isFuture() || $reply->lease_until?->isFuture()) { return null; }
            if ($reply->state === 'sending' && in_array($reply->method, ['send', 'photo'], true)) {
                $this->finish($reply, 'unknown', 'lease_expired');
                return null;
            }
            if ($reply->expires_at->lte(now()) || $reply->attempts >= self::MAX_ATTEMPTS) {
                $this->finish($reply, 'failed', 'expired_or_exhausted');
                return null;
            }
            $dialogue = TelegramDialogue::query()->find($reply->dialogue_id);
            if (! $dialogue || ($reply->method !== 'ack' && $reply->revision !== $dialogue->revision)) {
                $this->finish($reply, 'skipped', 'dialogue_changed');
                return null;
            }
            try {
                $bot = BotProfile::fromConfig($dialogue->profile);
                $parameters = $reply->parameters;
            } catch (Throwable) {
                $this->finish($reply, 'failed', 'configuration_unavailable');
                return null;
            }
            if ($bot->botId !== $dialogue->bot_id || ! is_array($parameters)) {
                $this->finish($reply, 'skipped', 'profile_changed');
                return null;
            }
            $reply->state = 'sending';
            $reply->attempts++;
            $reply->lease_token = (string) Str::uuid();
            $reply->lease_until = now()->addSeconds(self::LEASE_SECONDS);
            $reply->save();
            // Return only data needed by the transport, with no request payload logging.
            return [$reply, $dialogue, $bot, $parameters];
        }, 3);
        if (! $claim) { return; }
        [$reply, $dialogue, $bot, $parameters] = $claim;
        try {
            $result = match ($reply->method) {
                'send' => $transport->sendMessage($bot, $dialogue->chat_id, $parameters['text'], $parameters['keyboard'] ?? null),
                'photo' => $transport->sendPhoto($bot, $dialogue->chat_id, $parameters['photo'], $parameters['text'], $parameters['keyboard'] ?? null),
                'edit' => $transport->editMessageText($bot, $dialogue->chat_id, $parameters['message_id'], $parameters['text'], $parameters['keyboard'] ?? null),
                'ack' => $transport->answerCallbackQuery($bot, $parameters['callback_id'], $parameters['text'] ?? null),
            };
        } catch (Throwable) {
            // Even an unexpected exception after the call boundary cannot prove non-delivery.
            $result = null;
        }
        DB::transaction(function () use ($reply, $result): void {
            $current = TelegramReply::query()->whereKey($reply->id)->lockForUpdate()->first();
            if (! $current || $current->state !== 'sending' || $current->lease_token !== $reply->lease_token) { return; }
            $status = $result?->status ?? 'ambiguous';
            if ($status === 'sent') {
                if ($current->method !== 'ack' && $result->messageId !== null) {
                    foreach ($current->parameters['keyboard']['inline_keyboard'] ?? [] as $row) {
                        foreach ($row as $button) {
                            $token = $button['callback_data'] ?? null;
                            if (is_string($token)) { TelegramCallback::query()->where('dialogue_id', $current->dialogue_id)->where('revision', $current->revision)
                                ->where('digest', hash('sha256', $token))->whereNull('message_id')->update(['message_id' => $result->messageId]); }
                        }
                    }
                }
                $this->finish($current, 'sent', null); return;
            }
            if ($status === 'rejected' && $current->method === 'photo' && $current->attempts < self::MAX_ATTEMPTS && $current->expires_at->gt(now())) {
                // Provider explicitly refused the photo: a text card is safe, unlike replay after an ambiguous send.
                $params = $current->parameters; unset($params['photo']);
                $current->update(['method' => 'send', 'parameters' => $params, 'state' => 'pending', 'reason' => 'photo_rejected', 'available_at' => now(), 'lease_until' => null, 'lease_token' => null]);
                return;
            }
            if ($status === 'rejected') { $this->finish($current, 'failed', 'transport_rejected'); return; }
            if ($status === 'ambiguous' && in_array($current->method, ['send', 'photo'], true)) {
                $this->finish($current, 'unknown', 'transport_uncertain'); return;
            }
            $delay = $status === 'retry' ? max(1, (int) $result->retryAfter) : min(60, 2 ** $current->attempts);
            if ($current->attempts >= self::MAX_ATTEMPTS || $delay > 900 || now()->addSeconds($delay)->gte($current->expires_at)) {
                $this->finish($current, $status === 'ambiguous' ? 'unknown' : 'failed', 'retry_budget_exhausted');
                return;
            }
            $current->update(['state' => 'pending', 'reason' => 'retry_pending', 'available_at' => now()->addSeconds($delay), 'lease_until' => null, 'lease_token' => null]);
        }, 3);
    }

    private function finish(TelegramReply $reply, string $state, ?string $reason): void
    {
        $reply->update(['state' => $state, 'reason' => $reason, 'parameters' => null, 'lease_until' => null, 'lease_token' => null]);
    }

    /** Bounded retention; accepted update ids outlive Telegram's 24-hour delivery window. */
    public function prune(): void
    {
        app(TelegramOrderChannel::class)->pruneOrphans();
        TelegramCallback::query()->where('expires_at', '<=', now())->orderBy('id')->limit(500)->pluck('id')->each(fn ($id) => TelegramCallback::query()->whereKey($id)->where('expires_at', '<=', now())->delete());
        TelegramUpdate::query()->where('received_at', '<', now()->subDays(7))->orderBy('id')->limit(500)->pluck('id')->each(fn ($id) => TelegramUpdate::query()->whereKey($id)->where('received_at', '<', now()->subDays(7))->delete());
        TelegramDialogue::query()->where('updated_at', '<', now()->subDays(7))->orderBy('id')->limit(500)->pluck('id')->each(function ($id): void {
            DB::transaction(function () use ($id): void {
                $dialogue = TelegramDialogue::query()->whereKey($id)->where('updated_at', '<', now()->subDays(7))->lockForUpdate()->first();
                if ($dialogue) { app(TelegramCart::class)->prune($dialogue); $dialogue->delete(); }
            }, 3);
        });
        TelegramDialogue::query()->where('checkout_expires_at', '<=', now())->orderBy('id')->limit(500)->pluck('id')->each(function ($id): void {
            DB::transaction(function () use ($id): void {
                $dialogue = TelegramDialogue::query()->whereKey($id)->where('checkout_expires_at', '<=', now())->lockForUpdate()->first();
                if ($dialogue) {
                    $wasCheckout = str_starts_with($dialogue->stage, 'checkout_');
                    app(CheckoutDialogue::class)->clear($dialogue);
                    if ($wasCheckout) { $dialogue->revision++; TelegramCallback::query()->where('dialogue_id', $id)->delete(); }
                    $dialogue->timestamps = false; $dialogue->save();
                }
            });
        });
        // Scrub expired encrypted parameters even when the adapter is later disabled.
        TelegramReply::query()->whereIn('state', ['pending', 'sending'])->where('expires_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->orderBy('id')->limit(500)->pluck('id')->each(function ($id): void {
                DB::transaction(function () use ($id): void {
                    $reply = TelegramReply::query()->whereKey($id)->lockForUpdate()->first();
                    if ($reply && in_array($reply->state, ['pending', 'sending'], true) && $reply->expires_at->lte(now()) && ! $reply->lease_until?->isFuture()) {
                        $this->finish($reply, $reply->state === 'sending' ? 'unknown' : 'failed', 'expired');
                    }
                });
            });
    }
}
