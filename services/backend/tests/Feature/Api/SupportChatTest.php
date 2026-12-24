<?php

namespace Tests\Feature\Api;

use App\Models\SupportClassifierState;
use App\Models\SupportConversation;
use App\Models\SupportTrainingSample;
use App\Models\User;
use App\Services\SupportChat\Conversations;
use App\Services\SupportChat\SpamClassifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupportChatTest extends TestCase
{
    private function manager(): User
    {
        $actor = User::factory()->create();
        $actor->assignRole(Role::findOrCreate('manager', 'web'));
        $actor->givePermissionTo(['viewAny support_conversations', 'view support_conversations', 'update support_conversations', 'moderate support_conversations']);
        return $actor;
    }

    public function test_guest_challenge_messages_retry_manager_reply_and_learning_before_cleanup(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $init = $this->postJson('/api/v1/support/session')->assertOk()->json();
        preg_match('/(\d+) \+ (\d+)/', $init['challenge']['question'], $numbers);
        $data = ['body' => 'Подскажите, когда привезут шкаф ORD20261224000002?', 'nonce' => (string) Str::uuid(), 'challenge_id' => $init['challenge']['id'], 'answer' => (int) $numbers[1] + (int) $numbers[2], 'guest_contact' => ['first_name'=>'Тестовый гость','email'=>'guest-support@example.test']];
        $this->postJson('/api/v1/support/conversations', $data)->assertForbidden();
        $this->withHeader('X-Support-CSRF', $init['csrf']);
        $id = $this->postJson('/api/v1/support/conversations', $data)->assertCreated()->json('conversation.id');
        $this->postJson('/api/v1/support/conversations', $data)->assertOk()->assertJsonPath('conversation.id', $id);
        $this->assertSame(1, SupportConversation::count());
        $manager = $this->manager();
        $nonce = (string) Str::uuid();
        $reply = app(Conversations::class)->managerMessage((int) $id, $manager, 'Уточню дату доставки.', $nonce);
        $this->assertSame($reply->id, app(Conversations::class)->managerMessage((int) $id, $manager, 'Уточню дату доставки.', $nonce)->id);
        $this->getJson('/api/v1/support/conversations/'.$id.'/messages?after=0&wait=0')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.body', 'Уточню дату доставки.');
        $this->postJson('/api/v1/support/conversations/'.$id.'/read', ['cursor' => $reply->id])->assertOk();
        $this->getJson('/api/v1/support/conversations')->assertJsonPath('data.0.unread', false);
        $classifier = app(SpamClassifier::class);
        $classifier->label((int) $id, $manager, true);
        $classifier->label((int) $id, $manager, true);
        $this->assertSame(1, SupportClassifierState::find(1)->statistics['spam']['total']);
        $this->assertSame(1, SupportTrainingSample::count());
        $this->assertSame(0, $classifier->purge());
        $classifier->label((int) $id, $manager, false);
        $this->assertSame(0, SupportClassifierState::find(1)->statistics['spam']['total']);
        $this->assertSame(1, SupportClassifierState::find(1)->statistics['ham']['total']);
        $classifier->label((int) $id, $manager, true);
        $this->travel(8)->days();
        $this->assertSame(1, $classifier->purge());
        $this->assertSame(0, SupportConversation::find($id)->messages()->count());
        $this->assertNull(SupportConversation::find($id)->guest_contact);
        $this->assertNotNull(SupportTrainingSample::find($id)->trained_at);
    }

    public function test_guest_contact_is_required_private_and_idempotent_but_legacy_guest_still_works(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $init = $this->postJson('/api/v1/support/session')->assertOk()->json();
        preg_match('/(\d+) \+ (\d+)/', $init['challenge']['question'], $numbers);
        $this->withHeader('X-Support-CSRF', $init['csrf']);
        $data = ['body'=>'Синтетическое обращение', 'nonce'=>(string)Str::uuid(), 'challenge_id'=>$init['challenge']['id'], 'answer'=>(int)$numbers[1]+(int)$numbers[2]];
        $this->postJson('/api/v1/support/conversations', $data)->assertUnprocessable()->assertJsonValidationErrors('guest_contact');
        $this->postJson('/api/v1/support/conversations', $data + ['guest_contact'=>['first_name'=>'Имя','email'=>'invalid']])->assertUnprocessable()->assertJsonValidationErrors('guest_contact.email');
        $this->postJson('/api/v1/support/conversations', $data + ['guest_contact'=>['email'=>'guest-contact@example.test']])->assertUnprocessable()->assertJsonValidationErrors('guest_contact.first_name');
        $response = $this->postJson('/api/v1/support/conversations', $data + ['guest_contact'=>['first_name'=>'Имя','email'=>'guest-contact@example.test']])->assertCreated();
        $id = $response->json('conversation.id');
        $this->assertStringNotContainsString('guest-contact@example.test', $response->getContent());
        $row = SupportConversation::findOrFail($id);
        $this->assertSame(['first_name'=>'Имя','last_name'=>null,'patronymic'=>null,'email'=>'guest-contact@example.test'], $row->guest_contact);
        $this->assertStringNotContainsString('guest-contact@example.test', $row->getRawOriginal('guest_contact'));
        $this->assertArrayNotHasKey('guest_contact', $row->toArray());
        $this->postJson('/api/v1/support/conversations', $data + ['guest_contact'=>['first_name'=>'Другое','email'=>'other@example.test']])->assertOk()->assertJsonPath('conversation.id', $id);
        $this->assertSame('Имя', $row->fresh()->guest_contact['first_name']);
        $this->getJson('/api/v1/support/conversations/'.$id.'/messages')->assertOk()->assertJsonMissingPath('conversation.guest_contact');
        $legacy = app(Conversations::class)->start(null, $row->guest_digest, 'Прежнее обращение', (string)Str::uuid());
        $this->assertNull($legacy->guest_contact);
        $this->getJson('/api/v1/support/conversations/'.$legacy->id.'/messages')->assertOk()->assertJsonPath('data.0.body', 'Прежнее обращение');
    }

    public function test_buyer_uses_account_without_guest_contact_and_claim_minimizes_contact(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $buyer = User::factory()->create(['email'=>'guest-claim@example.test']);
        $init = $this->postJson('/api/v1/support/session')->assertOk()->json();
        preg_match('/(\d+) \+ (\d+)/', $init['challenge']['question'], $numbers);
        $this->withHeader('X-Support-CSRF', $init['csrf']);
        $id = $this->postJson('/api/v1/support/conversations', ['body'=>'Тестовое обращение', 'nonce'=>(string)Str::uuid(), 'challenge_id'=>$init['challenge']['id'], 'answer'=>(int)$numbers[1]+(int)$numbers[2], 'guest_contact'=>['first_name'=>'Имя','last_name'=>'Фамилия','patronymic'=>'Отчество','email'=>$buyer->email]])->assertCreated()->json('conversation.id');
        $row = SupportConversation::findOrFail($id);
        $this->assertNull($row->owner_id);
        $this->assertSame('Гость',$row->customerType());
        $this->assertSame('Фамилия',$row->guest_contact['last_name']);
        $this->assertSame('Отчество',$row->guest_contact['patronymic']);
        $secret = session()->get('support_secret');
        $csrf = session()->get('support_csrf');
        $this->withToken($buyer->createToken('test')->plainTextToken);
        $this->withSession(['support_secret'=>str_repeat('x',64)]);
        $this->postJson('/api/v1/support/session')->assertOk();
        $this->assertNull($row->fresh()->owner_id);
        $this->withSession(['support_secret'=>$secret,'support_csrf'=>$csrf]);
        $this->postJson('/api/v1/support/session')->assertOk();
        $this->getJson('/api/v1/support/conversations/'.$id.'/messages')->assertOk();
        $this->assertSame($buyer->id,$row->fresh()->owner_id);
        $this->assertNull($row->fresh()->guest_contact);
        $this->assertNull($row->messages()->sole()->sender_id);
        $next = $this->postJson('/api/v1/support/conversations', ['body'=>'Новый вопрос покупателя','nonce'=>(string)Str::uuid()])->assertCreated()->json('conversation.id');
        $this->assertSame('Покупатель',SupportConversation::findOrFail($next)->customerType());
        $this->assertNull(SupportConversation::findOrFail($next)->guest_contact);
    }

    public function test_auth_customer_reply_in_inbox_and_foreign_conversation_denied(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $buyer = User::factory()->create();
        $other = User::factory()->create();
        $this->withToken($buyer->createToken('test')->plainTextToken);
        $init = $this->postJson('/api/v1/support/session')->assertOk()->json();
        $this->withHeader('X-Support-CSRF', $init['csrf']);
        $id = $this->postJson('/api/v1/support/conversations', ['body' => 'Когда будет заказ?', 'nonce' => (string) Str::uuid()])->assertCreated()->json('conversation.id');
        $manager = $this->manager();
        app(Conversations::class)->managerMessage((int) $id, $manager, 'Сегодня уточним.', (string) Str::uuid());
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.0.type', 'support.reply')->assertJsonPath('data.0.target.id', $id);
        $this->withToken($other->createToken('test')->plainTextToken);
        $this->postJson('/api/v1/support/session')->assertOk();
        $this->getJson('/api/v1/support/conversations/'.$id.'/messages')->assertNotFound();
        $this->getJson('/api/v1/notifications')->assertJsonCount(0, 'data');
    }
    public function test_exact_owned_history_outside_first_page_and_foreign_history(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $buyer = User::factory()->create(); $other = User::factory()->create();
        $older = null;
        for ($i=0; $i<32; $i++) {
            $row = app(Conversations::class)->start($buyer->id, 'synthetic', 'Тестовое обращение '.$i, (string) Str::uuid());
            $older ??= $row;
        }
        $hidden = app(Conversations::class)->start($other->id, 'synthetic', 'Другое обращение', (string) Str::uuid());
        $this->withToken($buyer->createToken('test')->plainTextToken);
        $this->postJson('/api/v1/support/session')->assertOk();
        $list = $this->getJson('/api/v1/support/conversations')->assertOk()->assertJsonCount(30, 'data')->json('data');
        $this->assertNotContains((string) $older->id, array_column($list, 'id'));
        $this->getJson('/api/v1/support/conversations/'.$older->id.'/messages')->assertOk()->assertJsonPath('conversation.id', (string) $older->id)->assertJsonPath('data.0.body', 'Тестовое обращение 0');
        $this->getJson('/api/v1/support/conversations/'.$hidden->id.'/messages')->assertNotFound();
        $this->getJson('/api/v1/support/conversations/999999/messages')->assertNotFound();
        config(['support_chat.long_poll_store' => 'array']);
        $cursor = (string) $older->messages()->sole()->id;
        $this->getJson('/api/v1/support/conversations/'.$older->id.'/messages?after='.$cursor.'&state=new&wait=5')->assertOk()->assertJsonPath('poll_after_ms', 5000)->assertJsonCount(0, 'data');
    }

    public function test_shared_wait_slots_are_bounded_released_and_expire_without_releasing_another_owner(): void
    {
        $service = app(\App\Services\SupportChat\WaitAdmission::class);
        config(['support_chat.long_poll_store' => 'database', 'support_chat.long_poll_max_waiters' => 3, 'support_chat.long_poll_worker_budget' => 4]);
        $first = $service->acquire('synthetic-a', 5);
        $this->assertNotNull($first);
        $this->assertNull($service->acquire('synthetic-a', 5)); // не второй wait той же сессии даже при свободном глобальном месте
        $second = $service->acquire('synthetic-b', 5);
        $this->assertNotNull($second);
        $this->assertNull($service->acquire('synthetic-c', 5)); // бюджет четырёх workers оставляет два обычным запросам
        $second->release();
        $next = $service->acquire('synthetic-c', 5);
        $this->assertNotNull($next);
        $next->release();
        $this->travel(16)->seconds();
        $reused = $service->acquire('synthetic-a', 5);
        $this->assertNotNull($reused);
        $first->release(); // старая аренда не снимает новую
        $this->assertNull($service->acquire('synthetic-a', 5));
        $reused->release();
        config(['support_chat.long_poll_store' => 'array']);
        $this->assertNull($service->acquire('synthetic-a', 5));
        config(['support_chat.long_poll_store' => 'database', 'support_chat.long_poll_worker_budget' => 2]);
        $this->assertNull($service->acquire('synthetic-a', 5));
    }

    public function test_guest_limit_and_second_manager_claim_are_bounded(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $init = $this->postJson('/api/v1/support/session')->assertOk()->json();
        preg_match('/(\d+) \+ (\d+)/', $init['challenge']['question'], $numbers);
        $this->withHeader('X-Support-CSRF', $init['csrf']);
        $id = $this->postJson('/api/v1/support/conversations', ['body'=>'Где товар?', 'nonce'=>(string)Str::uuid(), 'challenge_id'=>$init['challenge']['id'], 'answer'=>(int)$numbers[1]+(int)$numbers[2], 'guest_contact'=>['first_name'=>'Тестовый гость','email'=>'guest-limit@example.test']])->assertCreated()->json('conversation.id');
        foreach (range(1,6) as $i) { $this->postJson('/api/v1/support/conversations/'.$id.'/messages', ['body'=>'Вопрос '.$i,'nonce'=>(string)Str::uuid()])->assertOk(); }
        $this->postJson('/api/v1/support/conversations/'.$id.'/messages', ['body'=>'Следующее сообщение','nonce'=>(string)Str::uuid()])->assertStatus(429)->assertHeader('Retry-After');
        $manager = $this->manager(); $other = $this->manager();
        app(Conversations::class)->managerState((int)$id,$manager,'in_progress');
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(Conversations::class)->managerMessage((int)$id,$other,'Другой ответ',(string)Str::uuid());
    }

    public function test_labelled_classifier_becomes_trained_and_legitimate_order_number_url_remains_safe(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $manager = $this->manager(); $classifier = app(SpamClassifier::class);
        $this->assertFalse($classifier->evaluate('Обычный вопрос',0,0)['trained']);
        foreach ([true,false] as $spam) {
            for ($i=0;$i<20;$i++) {
                $row = app(Conversations::class)->start(null, 'test-guest', $spam?'Реклама заработок предложение продвижение розыгрыш https://example.test/offer':'Подскажите сроки доставки шкафа', (string)Str::uuid());
                $classifier->label($row->id,$manager,$spam);
            }
        }
        $normal = $classifier->evaluate('Заказ ORD20261224000002, товар https://example.test/catalog/chair',0,0);
        $this->assertTrue($normal['trained']);
        $this->assertLessThan(35,$normal['score']);
        $learned = $classifier->evaluate('Реклама заработок предложение продвижение розыгрыш https://example.test/offer',0,0);
        $this->assertContains('learned_risk', $learned['reasons']);
        $this->assertSame(20,SupportClassifierState::find(1)->statistics['spam']['total']);
        $this->assertSame(20,SupportClassifierState::find(1)->statistics['ham']['total']);
    }

    public function test_failed_training_rolls_back_label_and_never_purges_raw_message(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $conversation = app(Conversations::class)->start(null,'synthetic-guest','Обычное сообщение',(string)Str::uuid());
        SupportClassifierState::updating(function () { throw new \RuntimeException('synthetic training failure'); });
        try {
            app(SpamClassifier::class)->label($conversation->id,$this->manager(),true);
            $this->fail('Expected failure');
        } catch (\RuntimeException) {
            $this->assertSame('new',$conversation->fresh()->state);
            $this->assertNull(SupportTrainingSample::find($conversation->id));
            $this->travel(8)->days();
            $this->assertSame(0,app(SpamClassifier::class)->purge());
            $this->assertSame(1,$conversation->messages()->count());
        } finally { SupportClassifierState::flushEventListeners(); }
    }

}
