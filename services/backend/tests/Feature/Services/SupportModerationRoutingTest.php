<?php

namespace Tests\Feature\Services;

use App\Models\StaffNotificationEvent;
use App\Models\SupportClassifierState;
use App\Models\SupportConversation;
use App\Models\SupportTrainingSample;
use App\Models\User;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\SupportNewEvent;
use App\Services\StaffNotifications\SupportMessageEvent;
use App\Services\StaffNotifications\SupportReviewEvent;
use App\Services\StaffNotifications\SupportReviewOverdueEvent;
use App\Services\SupportChat\Conversations;
use App\Services\SupportChat\ModerationRouting;
use App\Services\SupportChat\SpamClassifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupportModerationRoutingTest extends TestCase
{
    private function actor(bool $moderate = false): User
    {
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate($moderate ? 'manager' : 'editor','web'));
        $user->givePermissionTo(['viewAny support_conversations','view support_conversations','update support_conversations']);
        if ($moderate) { $user->givePermissionTo('moderate support_conversations'); }
        return $user;
    }
    private function isolate(): void { Http::preventStrayRequests(); Queue::fake(); }
    private function event(string $type,SupportConversation $row)
    {
        return StaffNotificationEvent::query()->where('type',$type)->where('payload->conversation_id',$row->id);
    }

    public function test_normal_warning_review_and_recipient_separation(): void
    {
        $this->isolate();
        $manager=$this->actor(); $moderator=$this->actor(true); $buyer=User::factory()->create();
        $chat=app(Conversations::class);
        $normal=$chat->start($buyer->id,'synthetic','Когда доставят шкаф?',(string)Str::uuid());
        $warning=$chat->start($buyer->id,'synthetic','Покупателю прислали требование код из смс; прошу проверить.',(string)Str::uuid());
        $review=$chat->start(null,'synthetic-guest','Реклама https://example.test/a https://example.test/b https://example.test/c',(string)Str::uuid(),['first_name'=>'Имя','email'=>'guest-review@example.test']);
        $this->assertSame('normal',$normal->fresh()->moderation_state);
        $this->assertSame('warning',$warning->fresh()->moderation_state);
        $this->assertSame('review',$review->fresh()->moderation_state);
        $this->assertNotEmpty($review->fresh()->moderation_reason_codes);
        $this->assertSame($review->fresh()->moderation_reason_codes,$review->moderationActions()->where('action','review')->sole()->reason_codes);
        $this->assertArrayNotHasKey('moderation_reason_codes',$review->fresh()->toArray());
        $this->assertSame('new',$review->fresh()->state);
        $this->assertSame(1,$review->messages()->count());
        $this->assertSame(0,$this->event(SupportNewEvent::CODE,$review)->count());
        $this->assertSame(1,$this->event(SupportNewEvent::CODE,$warning)->count());
        $event=$this->event(SupportReviewEvent::CODE,$review)->sole();
        // JSON-объекты MySQL и SQLite могут иметь разный порядок ключей; набор полей и типы должны совпадать строго.
        $payload=$event->payload; ksort($payload);
        $this->assertSame(['conversation_id'=>$review->id,'generation'=>1],$payload);
        app(StaffNotifications::class)->processEvent($event->id);
        $this->assertSame(0,$manager->notifications()->count());
        $this->assertSame(1,$moderator->notifications()->count());
        $this->assertStringNotContainsString('guest-review@example.test',json_encode($moderator->notifications()->first()->data,JSON_UNESCAPED_UNICODE));
        $this->assertFalse(Gate::forUser($manager)->allows('view',$review->fresh()));
        $this->assertTrue(Gate::forUser($moderator)->allows('view',$review->fresh()));
        $this->assertFalse(Gate::forUser($moderator)->allows('update',$review->fresh()));
        $this->assertFalse(Gate::forUser($manager)->allows('moderate',$review->fresh()));
    }

    public function test_review_cycle_sla_restore_idempotency_existing_assignment_and_unread(): void
    {
        $this->isolate(); config(['support_chat.review_sla_minutes'=>20]);
        $manager=$this->actor(); $moderator=$this->actor(true); $buyer=User::factory()->create();
        $chat=app(Conversations::class); $routing=app(ModerationRouting::class); $classifier=app(SpamClassifier::class);
        $row=$chat->start($buyer->id,'synthetic','Где мой заказ?',(string)Str::uuid());
        $chat->managerState($row->id,$manager,'in_progress');
        $old=$this->event(SupportNewEvent::CODE,$row)->sole();
        $routing->requestReview($row->id,$moderator); $routing->requestReview($row->id,$moderator);
        $this->assertSame(1,$this->event(SupportReviewEvent::CODE,$row)->count());
        $this->assertSame(1,$row->moderationActions()->where('action','review')->count());
        $this->assertSame('in_progress',$row->fresh()->state);
        $this->assertSame($manager->id,$row->fresh()->assigned_to);
        $this->assertFalse(app(SupportNewEvent::class)->allows($manager,$old->payload));
        $message=$chat->customerMessage($row->id,$buyer->id,'synthetic','Уточняю номер заказа.',(string)Str::uuid());
        $chat->markManagerRead($row->id,$moderator,$message->id);
        $this->assertSame(0,$row->fresh()->manager_read_id);
        $this->assertSame(0,$this->event(SupportMessageEvent::CODE,$row)->count());
        $this->assertSame(0,$routing->escalateOverdue());
        $this->travel(21)->minutes();
        $this->assertSame(1,$routing->escalateOverdue());
        $this->assertSame(0,$routing->escalateOverdue());
        $this->assertSame(1,$this->event(SupportReviewOverdueEvent::CODE,$row)->count());
        $classifier->label($row->id,$moderator,false); $classifier->label($row->id,$moderator,false);
        $this->assertSame('normal',$row->fresh()->moderation_state);
        $this->assertSame('in_progress',$row->fresh()->state);
        $this->assertSame($manager->id,$row->fresh()->assigned_to);
        $this->assertSame(2,$row->messages()->count());
        $this->assertSame(2,$this->event(SupportNewEvent::CODE,$row)->count());
        $this->assertSame(1,$row->moderationActions()->where('action','not_spam')->count());
        $this->assertFalse(app(SupportNewEvent::class)->allows($manager,$old->payload)); // старый цикл не догоняет восстановление
        $restore=$this->event(SupportNewEvent::CODE,$row)->where('event_key','like','support.new:restored-%')->sole();
        $this->assertTrue(app(SupportNewEvent::class)->allows($manager,$restore->payload));
        $review=$this->event(SupportReviewEvent::CODE,$row)->sole();
        $this->assertFalse(app(SupportReviewEvent::class)->allows($moderator,$review->payload));
        $chat->managerMessage($row->id,$manager,'Уточнил, заказ готов.',(string)Str::uuid());
        $this->assertSame(3,$row->messages()->count());
        // После нового цикла старая метка «не спам» не препятствует восстановлению, а события не дублируются.
        $routing->requestReview($row->id,$moderator); $classifier->label($row->id,$moderator,false);
        $this->assertSame('normal',$row->fresh()->moderation_state);
        $this->assertSame(2,$row->fresh()->moderation_generation);
        $this->assertSame(1,SupportTrainingSample::where('conversation_id',$row->id)->count());
        $this->assertSame(3,$this->event(SupportNewEvent::CODE,$row)->count());
    }

    public function test_quarantine_and_training_share_one_decision_second_across_boundary(): void
    {
        $this->isolate();
        config(['support_chat.quarantine_days' => 7]);
        $actor = $this->actor(true);
        $row = app(Conversations::class)->start(null, 'clock-fixture', 'Синтетическое обращение', (string) Str::uuid());
        $decision = now()->startOfSecond();
        $this->travelTo($decision);
        // Force a real DB write callback to cross the second boundary before routing.
        SupportTrainingSample::saved(function () use ($decision): void {
            $this->travelTo($decision->copy()->addSecond());
        });
        $classifier = app(SpamClassifier::class);
        $classifier->label($row->id, $actor, true);
        $this->assertEquals($decision, $row->fresh()->spam_at);
        $this->assertEquals($row->fresh()->spam_at, $row->trainingSample()->firstOrFail()->trained_at);
        $this->travelTo($decision->copy()->addDays(7)->subSecond());
        $this->assertSame(0, $classifier->purge());
        $this->assertSame(1, $row->messages()->count());
        $this->travelTo($decision->copy()->addDays(7));
        $this->assertSame(1, $classifier->purge());
        $this->assertSame(0, $row->messages()->count());
        $this->assertSame(0, $classifier->purge());
    }

    public function test_quarantine_is_human_confirmed_guest_claim_restore_and_closed_preserved(): void
    {
        $this->isolate(); $moderator=$this->actor(true); $buyer=User::factory()->create();
        $chat=app(Conversations::class); $classifier=app(SpamClassifier::class);
        $row=$chat->start(null,'guest-test','Реклама https://example.test/a https://example.test/b https://example.test/c',(string)Str::uuid(),['first_name'=>'Имя','email'=>'guest@example.test']);
        $this->assertSame(0,$classifier->purge());
        $classifier->label($row->id,$moderator,true);
        $this->assertSame('quarantine',$row->fresh()->moderation_state);
        $this->assertSame('new',$row->fresh()->state);
        $this->assertSame('closed',$row->fresh()->customerState());
        $this->assertNotNull(SupportTrainingSample::find($row->id)->trained_at);
        $this->assertSame(1,$row->messages()->count());
        $chat->claimGuest($buyer->id,'guest-test');
        $this->assertSame($buyer->id,$row->fresh()->owner_id);
        $this->assertNull($row->fresh()->guest_contact);
        $classifier->label($row->id,$moderator,false);
        $this->assertSame('new',$row->fresh()->state);
        $this->assertSame('normal',$row->fresh()->moderation_state);
        $this->assertSame(1,$row->messages()->count());
        $chat->managerState($row->id,$moderator,'closed');
        $classifier->label($row->id,$moderator,true);
        $this->assertSame('closed',$row->fresh()->state);
        $classifier->label($row->id,$moderator,false);
        $this->assertSame('closed',$row->fresh()->state);
        $this->assertSame('normal',$row->fresh()->moderation_state);
        $this->assertSame(1,$this->event(SupportNewEvent::CODE,$row)->count());
        $classifier->label($row->id,$moderator,true); $this->travel(8)->days();
        $this->assertSame(1,$classifier->purge());
        $this->assertNotNull($row->fresh()->purged_at);
        $this->assertNull($row->fresh()->owner_id);
        $this->assertSame(0,$row->messages()->count());
    }

    public function test_classifier_failure_preserves_message_and_rules_and_outbox_rollback(): void
    {
        $this->isolate();
        SupportClassifierState::create(['id'=>1,'statistics'=>['spam'=>['total'=>0,'buckets'=>[]],'ham'=>['total'=>0,'buckets'=>[]]],'version'=>0]);
        SupportClassifierState::retrieved(fn () => throw new \RuntimeException('synthetic unavailable model'));
        $chat=app(Conversations::class);
        try {
            $ordinary=$chat->start(null,'synthetic','Вопрос о доставке',(string)Str::uuid());
            $this->assertSame('warning',$ordinary->fresh()->moderation_state);
            $this->assertContains('classifier_unavailable',$ordinary->messages()->sole()->risk_reasons);
            $this->assertSame(1,$this->event(SupportNewEvent::CODE,$ordinary)->count());
            $review=$chat->start(null,'synthetic','Реклама https://example.test/a https://example.test/b https://example.test/c',(string)Str::uuid());
            $this->assertSame('review',$review->fresh()->moderation_state);
            $this->assertSame(1,$review->messages()->count());
            $this->assertSame(1,$this->event(SupportReviewEvent::CODE,$review)->count());
        } finally { SupportClassifierState::flushEventListeners(); }
        $before=SupportConversation::count(); $events=StaffNotificationEvent::count();
        try { DB::transaction(function () use ($chat): void {
            $chat->start(null,'rollback','Синтетическое обращение',(string)Str::uuid());
            throw new \RuntimeException('rollback fixture');
        }); } catch (\RuntimeException $e) { $this->assertSame('rollback fixture',$e->getMessage()); }
        $this->assertSame($before,SupportConversation::count());
        $this->assertSame($events,StaffNotificationEvent::count());
    }

    public function test_queue_failure_keeps_message_and_recovery_delivers_separate_event(): void
    {
        Http::preventStrayRequests(); $moderator=$this->actor(true);
        config(['queue.default'=>'f01-unavailable-db','queue.connections.f01-unavailable-db'=>[
            'driver'=>'database','connection'=>null,'table'=>'f01_unavailable_jobs','queue'=>'default','retry_after'=>90,'after_commit'=>false,
        ]]);
        $row=app(Conversations::class)->start(null,'synthetic-queue','Реклама https://example.test/a https://example.test/b https://example.test/c',(string)Str::uuid());
        $event=$this->event(SupportReviewEvent::CODE,$row)->sole();
        $this->assertSame(1,$row->messages()->count());
        $this->assertSame('review',$row->fresh()->moderation_state);
        $this->assertNull($event->processed_at);
        $this->assertSame('queue_dispatch_failed',$event->reason_code);
        config(['queue.default'=>'sync']);
        app(StaffNotifications::class)->recover();
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame(1,$moderator->notifications()->count());
        $this->assertSame(1,$row->messages()->count());
    }

    public function test_public_projection_does_not_disclose_moderation_and_restores_state(): void
    {
        $this->isolate(); $buyer=User::factory()->create(); $moderator=$this->actor(true);
        $chat=app(Conversations::class); $classifier=app(SpamClassifier::class);
        $row=$chat->start($buyer->id,'synthetic','Где мой заказ?',(string)Str::uuid());
        app(ModerationRouting::class)->requestReview($row->id,$moderator);
        $this->withToken($buyer->createToken('test')->plainTextToken);
        $init=$this->postJson('/api/v1/support/session')->assertOk()->json();
        $this->withHeader('X-Support-CSRF',$init['csrf']);
        $this->getJson('/api/v1/support/conversations/'.$row->id.'/messages')->assertOk()
            ->assertJsonPath('conversation.state','new')->assertJsonMissingPath('conversation.moderation_state');
        $this->postJson('/api/v1/support/conversations/'.$row->id.'/messages',['body'=>'Уточнение вопроса','nonce'=>(string)Str::uuid()])->assertOk();
        $classifier->label($row->id,$moderator,true);
        $this->getJson('/api/v1/support/conversations/'.$row->id.'/messages')->assertOk()->assertJsonPath('conversation.state','closed');
        $this->postJson('/api/v1/support/conversations/'.$row->id.'/messages',['body'=>'Следующее сообщение','nonce'=>(string)Str::uuid()])->assertUnprocessable();
        $classifier->label($row->id,$moderator,false);
        $this->getJson('/api/v1/support/conversations/'.$row->id.'/messages')->assertOk()->assertJsonPath('conversation.state','new')->assertJsonCount(2,'data');
    }

    public function test_ordinary_manager_cannot_moderate_or_reply_to_restricted(): void
    {
        $this->isolate(); $manager=$this->actor(); $moderator=$this->actor(true);
        $chat=app(Conversations::class); $routing=app(ModerationRouting::class);
        $row=$chat->start(null,'synthetic','Обычный вопрос',(string)Str::uuid());
        $routing->requestReview($row->id,$moderator);
        foreach ([
            fn()=>app(SpamClassifier::class)->label($row->id,$manager,true),
            fn()=>$chat->managerMessage($row->id,$manager,'Ответ',(string)Str::uuid()),
            fn()=>$chat->managerState($row->id,$manager,'closed'),
        ] as $action) {
            try { $action(); $this->fail('ACL must reject'); }
            catch (AuthorizationException) { $this->assertTrue(true); }
        }
        $this->assertSame('review',$row->fresh()->moderation_state);
        $this->assertSame('new',$row->fresh()->state);
        $this->assertSame(1,$row->messages()->count());
    }
}
