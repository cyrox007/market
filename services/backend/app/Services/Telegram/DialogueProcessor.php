<?php
namespace App\Services\Telegram;

use App\Models\TelegramCallback;
use App\Models\TelegramDialogue;
use App\Models\TelegramReply;
use App\Models\TelegramUpdate;
use Illuminate\Support\Facades\DB;

/** The entire state transition and outgoing intents are committed before acknowledging delivery. */
final class DialogueProcessor
{
    private const TEXT_STAGES = ['search', 'cart_quantity', 'checkout_name', 'checkout_phone', 'checkout_email', 'checkout_address', 'checkout_details'];
    public function receive(BotProfile $bot, IncomingUpdate $update): void
    {
        DB::transaction(function () use ($bot, $update): void {
            // Free text is accepted only in an explicit input stage, never a new guest record.
            if ($update->query !== null && $update->command === null && $update->callbackId === null
                && ! TelegramDialogue::query()->where('bot_id', $bot->botId)->where('chat_id', $update->chatId)->whereIn('stage', self::TEXT_STAGES)->exists()) { return; }
            $inserted = TelegramUpdate::query()->insertOrIgnore([
                'bot_id' => $bot->botId, 'update_id' => $update->id, 'received_at' => now(),
            ]);
            if (! $inserted) { return; }
            $record = TelegramUpdate::query()->where('bot_id', $bot->botId)->where('update_id', $update->id)->firstOrFail();
            TelegramDialogue::query()->insertOrIgnore([
                'bot_id' => $bot->botId, 'profile' => $bot->name, 'chat_id' => $update->chatId,
                'revision' => 0, 'last_update_id' => 0, 'stage' => 'idle', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $dialogue = TelegramDialogue::query()->where('bot_id', $bot->botId)->where('chat_id', $update->chatId)->lockForUpdate()->firstOrFail();
            if ($dialogue->profile !== $bot->name) { return; }
            // Telegram may choose a new random update id after a week without updates.
            $stale = $dialogue->revision > 0 && $dialogue->updated_at->gt(now()->subDays(7)) && $update->id <= $dialogue->last_update_id;
            if ($update->callbackId !== null) {
                $this->callback($record, $dialogue, $update, $stale);
                return;
            }
            if ($stale || ($update->command === null && (! in_array($dialogue->stage, self::TEXT_STAGES, true) || $update->query === null))) { return; }
            $dialogue->last_update_id = $update->id;
            $dialogue->revision++;
            TelegramCallback::query()->where('dialogue_id', $dialogue->id)->delete();
            $command = $update->command ?? 'query';
            if ($command === '/checkout' || ($command === '/resume' && $dialogue->checkout_context !== null)
                || ($command === 'query' && str_starts_with($dialogue->stage, 'checkout_'))) {
                $checkout = app(CheckoutDialogue::class);
                $screen = $command === 'query' ? $checkout->input($dialogue, $update->query) : $checkout->start($dialogue);
                $dialogue->save(); $this->render($record, $dialogue, $screen); return;
            }
            if (in_array($command, ['/orders','/notifications'],true)) {
                $screen=app(OrderDialogue::class)->command($dialogue,$command); $dialogue->save(); $this->render($record,$dialogue,$screen); return;
            }
            if ($command === 'query' && $dialogue->stage === 'cart_quantity') { $command = 'quantity'; }
            if (in_array($command, ['/catalog', '/search', '/region', '/cart', 'query', 'quantity'], true)) {
                $screen = app(CatalogDialogue::class)->command($dialogue, $command, $update->query);
                $dialogue->save();
                $this->render($record, $dialogue, $screen);
                return;
            }
            if ($command === '/cancel') { app(CheckoutDialogue::class)->clear($dialogue); }
            $dialogue->stage = $command === '/cancel' ? 'idle' : 'ready';
            $dialogue->context = null;
            $dialogue->save();
            $text = match ($command) {
                '/cancel' => 'Диалог завершён. Начать снова: /start.',
                '/help' => 'Команды: /start, /resume, /catalog, /search, /region, /cart, /checkout, /orders, /notifications, /cancel.',
                default => 'Диалог с магазином готов. Каталог: /catalog, поиск: /search, регион: /region, корзина: /cart, оформление: /checkout, заказы: /orders, уведомления: /notifications.',
            };
            $this->render($record, $dialogue, ['text' => $text, 'photo' => null, 'buttons' => $dialogue->stage === 'ready' ? [['Продолжить', 'resume', []]] : []]);
        }, 3);
    }

    private function callback(TelegramUpdate $record, TelegramDialogue $dialogue, IncomingUpdate $update, bool $stale): void
    {
        $callback = (! $stale && $update->callbackData !== null && $update->messageId !== null)
            ? TelegramCallback::query()->where('dialogue_id', $dialogue->id)
                ->where('digest', hash('sha256', $update->callbackData))->where('revision', $dialogue->revision)
                ->where('message_id', $update->messageId)
                ->where('expires_at', '>', now())->first()
            : null;
        $valid = $callback && ($callback->action === 'resume' ? $dialogue->stage === 'ready' : (in_array($dialogue->stage, ['catalog', 'search', 'cart_quantity', 'orders'], true) || str_starts_with($dialogue->stage, 'checkout_')));
        if (! $valid) {
            $this->reply($record, $dialogue, 'ack', ['callback_id' => $update->callbackId, 'text' => 'Кнопка устарела. Используйте /resume.']);
            return;
        }
        TelegramCallback::query()->where('dialogue_id', $dialogue->id)->delete();
        $dialogue->revision++;
        $dialogue->last_update_id = $update->id;
        if ($callback->action === 'resume') {
            $dialogue->save();
            $this->reply($record, $dialogue, 'ack', ['callback_id' => $update->callbackId, 'text' => 'Диалог восстановлен.']);
            $this->reply($record, $dialogue, 'edit', ['message_id' => $update->messageId, 'text' => 'Диалог восстановлен. Каталог: /catalog, поиск: /search, регион: /region, корзина: /cart, оформление: /checkout, заказы: /orders, уведомления: /notifications.', 'keyboard' => ['inline_keyboard' => []]]);
            return;
        }
        // Persist the consumed callback revision inside the same outer transaction before shared checkout validates its subject.
        $dialogue->save();
        $screen = match (true) {
            str_starts_with($callback->action, 'co_') => app(CheckoutDialogue::class)->action($dialogue,$callback->action,$callback->arguments??[]),
            str_starts_with($callback->action, 'ord_') => app(OrderDialogue::class)->action($dialogue,$callback->action,$callback->arguments??[]),
            default => app(CatalogDialogue::class)->action($dialogue,$callback->action,$callback->arguments??[]),
        };
        $dialogue->save();
        $this->reply($record, $dialogue, 'ack', ['callback_id' => $update->callbackId]);
        $this->render($record, $dialogue, $screen, $update->photoMessage ? null : $update->messageId);
    }

    private function render(TelegramUpdate $record, TelegramDialogue $dialogue, array $screen, ?int $editMessageId = null): void
    {
        $parameters = ['text' => $screen['text']];
        $keyboard = [];
        foreach ($screen['buttons'] as [$label, $action, $arguments]) {
            $token = bin2hex(random_bytes(16));
            TelegramCallback::query()->create([
                'dialogue_id' => $dialogue->id, 'digest' => hash('sha256', $token), 'revision' => $dialogue->revision,
                'action' => $action, 'arguments' => $arguments, 'expires_at' => now()->addMinutes(15),
            ]);
            $keyboard[] = [['text' => $label, 'callback_data' => $token]];
        }
        if ($keyboard !== [] || $editMessageId !== null) { $parameters['keyboard'] = ['inline_keyboard' => $keyboard]; }
        if ($screen['photo']) { $parameters['photo'] = $screen['photo']; $this->reply($record, $dialogue, 'photo', $parameters); }
        elseif ($editMessageId !== null) { $parameters['message_id'] = $editMessageId; $this->reply($record, $dialogue, 'edit', $parameters); }
        else { $this->reply($record, $dialogue, 'send', $parameters); }
    }

    private function reply(TelegramUpdate $record, TelegramDialogue $dialogue, string $method, array $parameters): void
    {
        $reply = TelegramReply::query()->create([
            'dialogue_id' => $dialogue->id, 'update_record_id' => $record->id, 'revision' => $dialogue->revision,
            'method' => $method, 'parameters' => $parameters, 'state' => 'pending', 'available_at' => now(),
            'expires_at' => now()->addSeconds($method === 'ack' ? 45 : 900),
        ]);
        DB::afterCommit(fn () => app(ReplyDelivery::class)->dispatch((int) $reply->id));
    }
}
