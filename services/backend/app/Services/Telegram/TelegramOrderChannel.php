<?php
namespace App\Services\Telegram;

use App\Models\CustomerNotificationDelivery;
use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\TelegramDialogue;
use App\Models\TelegramOrderSubject;
use App\Services\CustomerNotifications\Deliveries;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Guest ownership proof is the authenticated, server-owned dialogue at order creation. */
final class TelegramOrderChannel
{
    public function enabled(): bool
    {
        return config('telegram.enabled') === true && config('customer_notifications.telegram_enabled') === true;
    }

    private function digest(TelegramDialogue $dialogue): string
    {
        return $this->chatDigest($dialogue->profile, $dialogue->bot_id, $dialogue->chat_id);
    }

    private function chatDigest(string $profile, int $bot, int $chat): string
    {
        return hash_hmac('sha256', 'telegram-order:'.$profile.':'.$bot.':'.$chat, (string)config('app.key'));
    }

    public function subject(TelegramDialogue $dialogue, bool $lock = false): ?TelegramOrderSubject
    {
        $query = TelegramOrderSubject::query()->where('subject_digest',$this->digest($dialogue));
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public function bind(Order $order, TelegramDialogue $dialogue): void
    {
        if (DB::transactionLevel() === 0 || $order->source !== 'telegram' || $order->user_id !== null || ! $order->guest_checkout) {
            throw new LogicException('Missing guest Telegram ownership context.');
        }
        $digest = $this->digest($dialogue);
        TelegramOrderSubject::query()->upsert([['subject_digest'=>$digest,'bot_id'=>$dialogue->bot_id,'profile'=>$dialogue->profile,
            'state'=>'off','after_event_id'=>0,'created_at'=>now(),'updated_at'=>now()]],['subject_digest'],['subject_digest']);
        $subject = $this->subject($dialogue,true);
        DB::table('telegram_order_bindings')->insert(['order_id'=>$order->id,'subject_id'=>$subject->id]);
    }

    public function orders(TelegramDialogue $dialogue, int $page): array
    {
        $subject = $this->subject($dialogue);
        if (! $subject) { return ['orders'=>collect(),'more'=>false]; }
        $rows = Order::query()->join('telegram_order_bindings as b','b.order_id','=','orders.id')
            ->where('b.subject_id',$subject->id)->where('orders.source','telegram')->whereNull('orders.user_id')->where('orders.guest_checkout',true)
            ->orderByDesc('orders.id')->offset((max(1,min(100,$page))-1)*6)->limit(7)->get(['orders.id','orders.number','orders.status','orders.delivery_type']);
        return ['orders'=>$rows->take(6),'more'=>$rows->count()>6 && $page<100];
    }

    public function optIn(TelegramDialogue $dialogue): bool
    {
        if (! $this->enabled()) { return false; }
        $subject = $this->subject($dialogue,true);
        if (! $subject || ! Order::query()->join('telegram_order_bindings as b','b.order_id','=','orders.id')->where('b.subject_id',$subject->id)->where('orders.source','telegram')->whereNull('orders.user_id')->where('orders.guest_checkout',true)->exists()) { return false; }
        if ($subject->state === 'active') { return true; }
        $subject->update(['state'=>'active','destination'=>(string)$dialogue->chat_id,'generation'=>bin2hex(random_bytes(32)),
            'consented_at'=>now(),'after_event_id'=>(int)CustomerNotificationEvent::query()->max('id')]);
        return true;
    }

    public function optOut(TelegramDialogue $dialogue): void
    {
        $subject = $this->subject($dialogue,true);
        if ($subject) { $this->clear($subject,'off'); }
    }

    public function unlink(TelegramDialogue $dialogue): void
    {
        // Clear only the user's bot binding/consent, not legitimate order history or other channels.
        $this->subject($dialogue,true)?->delete();
        $dialogue->last_order_number = null;
    }

    private function clear(TelegramOrderSubject $subject, string $state): void
    {
        $subject->update(['state'=>$state,'destination'=>null,'generation'=>null,'consented_at'=>null,'after_event_id'=>0]);
    }

    public function lockedSubjectForOrder(Order $order): ?TelegramOrderSubject
    {
        if ($order->source !== 'telegram' || $order->user_id !== null || ! $order->guest_checkout) { return null; }
        $id = DB::table('telegram_order_bindings')->where('order_id',$order->id)->value('subject_id');
        return $id ? TelegramOrderSubject::query()->whereKey($id)->lockForUpdate()->first() : null;
    }

    private function deliveryDigest(TelegramOrderSubject $subject): ?string
    {
        return $subject->state === 'active' && $subject->generation && $subject->destination
            ? hash_hmac('sha256','telegram-delivery:'.$subject->subject_digest.':'.$subject->generation,(string)config('app.key')) : null;
    }

    public function register(CustomerNotificationEvent $event, ?TelegramOrderSubject $subject): void
    {
        if (! $this->enabled() || ! $subject || $event->id <= $subject->after_event_id || $event->owner_id !== null || ! str_starts_with($event->type,'order.')) { return; }
        $digest = $this->deliveryDigest($subject);
        if ($digest !== null) { app(Deliveries::class)->registerTelegram($event,$digest); }
    }

    /** Called under the same short lock transaction that marks transport start. */
    public function prepare(CustomerNotificationDelivery $claim): ?array
    {
        if (! $this->enabled()) { return null; }
        $event = $claim->event()->first();
        $order = $event?->order()->lockForUpdate()->first();
        if (! $event || ! $order || $event->owner_id !== null || ! str_starts_with($event->type,'order.')) { return null; }
        $subject = $this->lockedSubjectForOrder($order);
        $digest = $subject ? $this->deliveryDigest($subject) : null;
        if (! $digest || ! $claim->contact_digest || ! hash_equals($claim->contact_digest,$digest)
            || $event->id <= $subject->after_event_id || ! ctype_digit((string)$subject->destination)) { return null; }
        $chat = (int)$subject->destination;
        if ($chat <= 0 || ! hash_equals($subject->subject_digest,$this->chatDigest($subject->profile,$subject->bot_id,$chat))) { return null; }
        if ($event->type !== 'order.created' && ($event->type === 'order.preparing' ? ! in_array($order->status,['accepted','assembling'],true) : $event->new_status !== $order->status)) { return null; }
        try { $bot=BotProfile::fromConfig($subject->profile); } catch (LogicException) { return null; }
        if ($bot->botId !== $subject->bot_id) { return null; }
        // Existing fact title, not a duplicated order/status database or arbitrary personal payload.
        return ['bot'=>$bot,'chat'=>$chat,'text'=>$event->title.'. Номер заказа: '.$order->number.'.','subject_id'=>$subject->id,'generation'=>$subject->generation];
    }

    public function pruneOrphans(): void
    {
        TelegramOrderSubject::query()->whereNotExists(fn ($q) => $q->selectRaw('1')->from('telegram_order_bindings')->whereColumn('subject_id','telegram_order_subjects.id'))
            ->orderBy('id')->limit(500)->pluck('id')->each(function ($id): void {
                DB::transaction(function () use ($id): void {
                    $subject=TelegramOrderSubject::query()->whereKey($id)->lockForUpdate()->first();
                    if ($subject && ! DB::table('telegram_order_bindings')->where('subject_id',$id)->exists()) { $subject->delete(); }
                },3);
            });
    }

    public function blocked(int $id, string $generation): void
    {
        DB::transaction(function () use ($id,$generation): void {
            $subject=TelegramOrderSubject::query()->whereKey($id)->lockForUpdate()->first();
            if ($subject && $subject->state==='active' && $subject->generation && hash_equals($subject->generation,$generation)) { $this->clear($subject,'blocked'); }
        },3);
    }
}
