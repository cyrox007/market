<?php

namespace App\Services\SupportChat;

use App\Models\CustomerNotificationEvent;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class Conversations
{
    public function __construct(private SpamClassifier $classifier, private ModerationRouting $routing, private BehaviorObservation $behavior) {}

    public function creationKey(?int $owner, string $guest, string $nonce): string
    {
        return hash_hmac('sha256', ($owner === null ? 'guest:'.$guest : 'owner:'.$owner).':'.$nonce, (string) config('app.key'));
    }

    public function claimGuest(int $owner, string $guest): void
    {
        // Сессия сохраняет случайный ключ при штатной регенерации после входа.
        SupportConversation::query()->customer(null, $guest)->update(['owner_id' => $owner, 'guest_digest' => null, 'guest_contact' => null]);
    }

    public function start(?int $owner, string $guest, string $body, string $nonce, ?array $guestContact = null): SupportConversation
    {
        return DB::transaction(function () use ($owner, $guest, $body, $nonce, $guestContact): SupportConversation {
            $prior = SupportConversation::query()->customer($owner, $guest)->whereHas('messages', fn ($query) => $query->where('nonce', $nonce)->where('author', 'customer'))->lockForUpdate()->first();
            if ($prior) { $this->sameMessage($prior, $nonce, 'customer', $body); return $prior; }
            $key = $this->creationKey($owner, $guest, $nonce);
            $conversation = SupportConversation::query()->firstOrCreate(['creation_key' => $key], [
                'owner_id' => $owner, 'guest_digest' => $owner === null ? $guest : null, 'guest_contact' => $owner === null ? $guestContact : null, 'last_message_at' => now(),
            ]);
            $conversation = SupportConversation::query()->customer($owner, $guest)->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            if ($conversation->last_customer_id) {
                $this->sameMessage($conversation, $nonce, 'customer', $body);
                return $conversation;
            }
            $this->appendCustomer($conversation, $owner, $body, $nonce, true);
            return $conversation;
        }, 3);
    }

    public function customerMessage(int $id, ?int $owner, string $guest, string $body, string $nonce): SupportMessage
    {
        return DB::transaction(function () use ($id, $owner, $guest, $body, $nonce): SupportMessage {
            $conversation = SupportConversation::query()->customer($owner, $guest)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($previous = $this->sameMessage($conversation, $nonce, 'customer', $body)) { return $previous; }
            if (! in_array($conversation->state, ['new', 'in_progress'], true) || $conversation->moderation_state === SupportConversation::MODERATION_QUARANTINE) {
                throw ValidationException::withMessages(['body' => 'Обращение обработано. При необходимости создайте новое.']);
            }
            return $this->appendCustomer($conversation, $owner, $body, $nonce, false);
        });
    }

    private function appendCustomer(SupportConversation $conversation, ?int $owner, string $body, string $nonce, bool $isNew): SupportMessage
    {
        $recent = $conversation->messages()->where('author', 'customer')->where('created_at', '>=', now()->subMinute())->latest('id')->limit(12)->get(['body', 'created_at']);
        $normalized = $this->normalize($body);
        $repeats = $recent->filter(fn ($row) => $this->normalize($row->body) === $normalized)->count();
        $risk = $this->classifier->evaluate($body, $recent->count(), $repeats);
        if ($risk['score'] >= 35 && $risk['score'] < 50 && ($repeats >= 2 || $recent->count() >= 8)
            && $recent->first()?->created_at?->gt(now()->subSeconds(5))) {
            abort(response()->json(['message' => 'Подождите несколько секунд перед повтором сообщения.'], 429, ['Retry-After' => '5', 'Cache-Control' => 'private, no-store']));
        }
        $message = $conversation->messages()->create(['author' => 'customer', 'sender_id' => $owner, 'nonce' => $nonce, 'body' => $body,
            'risk_score' => $risk['score'], 'risk_reasons' => $risk['reasons'], 'features' => $risk['features']]);
        $conversation->update(['last_customer_id' => $message->id, 'last_message_at' => now()]);
        $this->routing->customerMessage($conversation,$message,$risk,$isNew);
        $this->behavior->afterCustomerMessage($conversation->id, $message->id, $recent->count(), $repeats, $owner === null);
        return $message;
    }

    public function managerMessage(int $id, User $manager, string $body, string $nonce): SupportMessage
    {
        return DB::transaction(function () use ($id, $manager, $body, $nonce): SupportMessage {
            $conversation = SupportConversation::query()->lockForUpdate()->findOrFail($id);
            Gate::forUser($manager->fresh())->authorize('update', $conversation);
            if ($previous = $this->sameMessage($conversation, $nonce, 'manager', $body, $manager->id)) { return $previous; }
            $this->assertAssignable($conversation, $manager);
            if (! in_array($conversation->state, ['new', 'in_progress'], true) || $conversation->isRestricted()) {
                throw ValidationException::withMessages(['body' => 'Обращение закрыто или находится в карантине.']);
            }
            $message = $conversation->messages()->create(['author' => 'manager', 'sender_id' => $manager->id, 'body' => $body, 'nonce' => $nonce]);
            $conversation->update(['last_manager_id' => $message->id, 'last_message_at' => now(), 'assigned_to' => $manager->id, 'state' => 'in_progress']);
            if ($conversation->owner_id !== null || (config('customer_notifications.mail.support_reply') && filled($conversation->guest_contact['email'] ?? null))) {
                $now = now();
                CustomerNotificationEvent::query()->upsert([[
                    'event_key' => 'support.reply:'.$message->id, 'type' => 'support.reply', 'schema_version' => 1,
                    'owner_id' => $conversation->owner_id, 'support_conversation_id' => $id,
                    'title' => 'Менеджер ответил на обращение', 'body' => 'В переписке с магазином есть новый ответ.',
                    'occurred_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]], ['event_key'], ['event_key']);
                if (config('customer_notifications.mail.support_reply')) {
                    $event = CustomerNotificationEvent::query()->where('event_key', 'support.reply:'.$message->id)->firstOrFail();
                    app(\App\Services\CustomerNotifications\Deliveries::class)->registerSupportMail($event);
                }
            }
            return $message;
        });
    }

    public function managerState(int $id, User $manager, string $state): void
    {
        DB::transaction(function () use ($id, $manager, $state): void {
            $conversation = SupportConversation::query()->lockForUpdate()->findOrFail($id);
            Gate::forUser($manager->fresh())->authorize('update', $conversation);
            $this->assertAssignable($conversation, $manager);
            if (! in_array($state, ['in_progress', 'closed'], true) || ! in_array($conversation->state, ['new', 'in_progress'], true)) {
                throw ValidationException::withMessages(['state' => 'Недоступное действие для обращения.']);
            }
            $conversation->update(['state' => $state, 'assigned_to' => $manager->id]);
        });
    }

    public function markCustomerRead(int $id, ?int $owner, string $guest, int $cursor): void
    {
        DB::transaction(function () use ($id, $owner, $guest, $cursor): void {
            $conversation = SupportConversation::query()->customer($owner, $guest)->whereKey($id)->lockForUpdate()->firstOrFail();
            $target = $conversation->messages()->where('author', 'manager')->where('id', '<=', $cursor)->max('id');
            if ($target && $target > $conversation->customer_read_id) { $conversation->update(['customer_read_id' => $target]); }
        });
    }

    public function markManagerRead(int $id, User $manager, int $cursor): void
    {
        DB::transaction(function () use ($id, $manager, $cursor): void {
            $conversation = SupportConversation::query()->lockForUpdate()->findOrFail($id);
            Gate::forUser($manager->fresh())->authorize('view', $conversation);
            // Прочтение модератором не поглощает непрочитанное для обычной очереди.
            if ($conversation->isRestricted()) { return; }
            $target = $conversation->messages()->where('author', 'customer')->where('id', '<=', $cursor)->max('id');
            if ($target && $target > $conversation->manager_read_id) { $conversation->update(['manager_read_id' => $target]); }
        });
    }

    private function assertAssignable(SupportConversation $conversation, User $manager): void
    {
        if ($conversation->assigned_to && $conversation->assigned_to !== $manager->id) {
            $assigned = User::find($conversation->assigned_to);
            if ($assigned && Gate::forUser($assigned)->allows('update', $conversation)) {
                throw ValidationException::withMessages(['state' => 'Обращение уже взял другой менеджер.']);
            }
        }
    }

    private function sameMessage(SupportConversation $conversation, string $nonce, string $author, string $body, ?int $sender = null): ?SupportMessage
    {
        $existing = $conversation->messages()->where('nonce', $nonce)->first();
        if ($existing && ($existing->author !== $author || $existing->body !== $body || ($sender !== null && $existing->sender_id !== $sender))) {
            throw ValidationException::withMessages(['nonce' => 'Ключ повтора уже использован для другого сообщения.']);
        }
        return $existing;
    }

    private function normalize(string $body): string { return trim(preg_replace('/\s+/u', ' ', mb_strtolower($body)) ?? ''); }
}
