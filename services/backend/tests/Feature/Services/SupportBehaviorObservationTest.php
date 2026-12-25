<?php

namespace Tests\Feature\Services;

use App\Jobs\ObserveSupportBehavior;
use App\Filament\Resources\SupportConversations\Pages\ViewConversation;
use App\Models\StaffNotificationEvent;
use App\Models\SupportBehaviorObservation;
use App\Models\SupportConversation;
use App\Models\User;
use App\Services\StaffNotifications\SupportNewEvent;
use App\Services\SupportChat\BehaviorObservation;
use App\Services\SupportChat\Conversations;
use App\Services\SupportChat\SpamClassifier;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SupportBehaviorObservationTest extends TestCase
{
    private function enable(): void
    {
        Http::preventStrayRequests();
        Queue::fake()->except([ObserveSupportBehavior::class]);
        config(['support_chat.behavior_shadow_enabled' => true, 'queue_workers.connection' => 'database', 'cache.default' => 'database']);
    }

    private function actor(bool $moderate = true): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('editor', 'web'));
        $user->givePermissionTo(['viewAny support_conversations', 'view support_conversations', 'update support_conversations']);
        if ($moderate) {
            $user->givePermissionTo('moderate support_conversations');
        }

        return $user;
    }

    private function drain(): void
    {
        // Реальная Laravel database queue, включая сериализацию и обработчик; остальные доставки fake.
        $queue = Queue::getFacadeRoot()->queue->connection('database');
        while ($job = $queue->pop('default')) {
            $job->fire();
        }
    }

    private function observation(SupportConversation $row): SupportBehaviorObservation
    {
        $this->drain();
        return SupportBehaviorObservation::query()->whereKey($row->id)->sole();
    }

    public function test_default_off_and_identical_shadow_for_guest_and_buyer_without_routing_change(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->assertFalse((bool) config('support_chat.behavior_shadow_enabled'));
        $chat = app(Conversations::class);
        $buyer = User::factory()->create();
        DB::enableQueryLog();
        try {
            $off = $chat->start(null, 'disabled-test', 'Вопрос о мебели', (string) Str::uuid());
            $disabledQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog(); DB::flushQueryLog();
        }
        $this->assertSame([], array_values(array_filter($disabledQueries, fn ($q) => str_contains($q['query'], 'support_behavior_observations') || str_contains($q['query'], 'recent_support_starts'))));
        $this->assertSame(0, SupportBehaviorObservation::count());
        Queue::assertNotPushed(ObserveSupportBehavior::class);
        $this->enable();

        // Только синтетика; одинаковые активности разных типов клиентов.
        $guest = $member = null;
        for ($i = 0; $i < 3; $i++) {
            $guest = $chat->start(null, 'guest-f02-fixture', 'Уточняю условия заказа '.$i, (string) Str::uuid(),
                ['first_name' => 'PRIVATE-FIXTURE', 'email' => 'guest-f02@example.test']);
            $member = $chat->start($buyer->id, 'unused', 'Уточняю условия заказа '.$i, (string) Str::uuid());
            $this->drain();
        }
        $this->assertSame('guest', $this->observation($guest)->source_type);
        $this->assertSame('buyer', $this->observation($member)->source_type);
        $this->assertSame(['conversation_activity'], $this->observation($guest)->signals);
        $this->assertSame($this->observation($guest)->signals, $this->observation($member)->signals);
        foreach ([$off, $guest, $member] as $row) {
            $this->assertSame('normal', $row->fresh()->moderation_state);
            $this->assertSame('new', $row->fresh()->state);
            $this->assertSame(1, StaffNotificationEvent::where('type', SupportNewEvent::CODE)
                ->where('payload->conversation_id', $row->id)->count());
        }
        $physical = (array) DB::table('support_behavior_observations')->where('conversation_id', $guest->id)->first();
        $expectedKeys = ['conversation_id', 'message_id', 'source_type', 'feature_version', 'signals', 'expires_at', 'created_at', 'updated_at'];
        $actualKeys = array_keys($physical);
        sort($expectedKeys); sort($actualKeys);
        $this->assertSame($expectedKeys, $actualKeys);
        foreach (['PRIVATE-FIXTURE', 'guest-f02@example.test', 'guest-f02-fixture', 'Уточняю'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($physical, JSON_UNESCAPED_UNICODE));
        }
        $this->assertArrayNotHasKey('signals', $this->observation($guest)->toArray());
    }

    public function test_frequency_and_repetition_remain_observations_and_match_f01_decisions_when_disabled(): void
    {
        $this->enable();
        $chat = app(Conversations::class);
        $on = $chat->start(null, 'synthetic-frequency-on', 'Первый вопрос', (string) Str::uuid());
        $this->drain();
        config(['support_chat.behavior_shadow_enabled' => false]);
        $off = $chat->start(null, 'synthetic-frequency-off', 'Первый вопрос', (string) Str::uuid());
        foreach (['Срок доставки?', 'Какие есть варианты?', 'Уточняю цвет', 'Уточняю цвет'] as $text) {
            config(['support_chat.behavior_shadow_enabled' => true]);
            $shadow = $chat->customerMessage($on->id, null, 'synthetic-frequency-on', $text, (string) Str::uuid());
            $this->drain();
            config(['support_chat.behavior_shadow_enabled' => false]);
            $baseline = $chat->customerMessage($off->id, null, 'synthetic-frequency-off', $text, (string) Str::uuid());
            $this->assertSame($baseline->risk_score, $shadow->risk_score);
            $this->assertSame($baseline->risk_reasons, $shadow->risk_reasons);
            $this->assertSame($off->fresh()->moderation_state, $on->fresh()->moderation_state);
            $this->assertSame($off->fresh()->review_required, $on->fresh()->review_required);
        }
        $this->assertSame(['message_activity', 'repetition_activity'], $this->observation($on)->signals);
        $this->assertFalse(SupportBehaviorObservation::whereKey($off->id)->exists());
        $this->assertSame('normal', $on->fresh()->moderation_state);
        $this->assertSame(5, $on->messages()->count());
        $this->assertSame(0, $on->moderationActions()->count());
    }

    public function test_customer_api_and_idempotent_updates_never_expose_observation(): void
    {
        $this->enable();
        $buyer = User::factory()->create();
        $this->withToken($buyer->createToken('test')->plainTextToken);
        $init = $this->postJson('/api/v1/support/session')->assertOk()->json();
        $this->withHeader('X-Support-CSRF', $init['csrf']);
        $data = ['body' => 'Когда привезут мебель?', 'nonce' => (string) Str::uuid()];
        $created = $this->postJson('/api/v1/support/conversations', $data)->assertCreated();
        $id = (int) $created->json('conversation.id');
        $this->postJson('/api/v1/support/conversations', $data)->assertOk();
        $row = SupportConversation::findOrFail($id);
        $first = $this->observation($row);
        $this->assertSame('buyer', $first->source_type);

        $append = ['body' => 'Уточняю дату доставки.', 'nonce' => (string) Str::uuid()];
        $this->postJson('/api/v1/support/conversations/'.$id.'/messages', $append)->assertSuccessful();
        $this->postJson('/api/v1/support/conversations/'.$id.'/messages', $append)->assertSuccessful();
        $latest = $this->observation($row);
        $this->assertNotSame($first->message_id, $latest->message_id);
        $this->assertSame($row->fresh()->last_customer_id, $latest->message_id);
        $this->assertSame(2, $row->messages()->count());

        // Запоздалое наблюдение не заменяет последнее.
        DB::transaction(fn () => app(BehaviorObservation::class)->afterCustomerMessage($row->id, $first->message_id, 12, 12, false));
        $this->assertSame($latest->message_id, $this->observation($row)->message_id);
        $this->assertSame(1, SupportBehaviorObservation::whereKey($row->id)->count());

        $history = $this->getJson('/api/v1/support/conversations/'.$id.'/messages?after=0&wait=0')->assertOk()->json();
        foreach (['signals', 'source_type', 'feature_version', 'support_behavior_observations', 'behaviorObservation'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($history));
        }
        $other = User::factory()->create();
        $this->withToken($other->createToken('test')->plainTextToken);
        $this->postJson('/api/v1/support/session')->assertOk();
        $this->getJson('/api/v1/support/conversations/'.$id.'/messages')->assertNotFound();
    }

    public function test_guest_api_contact_privacy_claim_and_new_source_type(): void
    {
        $this->enable();
        $init = $this->postJson('/api/v1/support/session')->assertOk()->json();
        preg_match('/(\d+) \+ (\d+)/', $init['challenge']['question'], $numbers);
        $this->withHeader('X-Support-CSRF', $init['csrf']);
        $id = (int) $this->postJson('/api/v1/support/conversations', [
            'body' => 'Тестовый вопрос о доставке', 'nonce' => (string) Str::uuid(),
            'challenge_id' => $init['challenge']['id'], 'answer' => (int) $numbers[1] + (int) $numbers[2],
            'guest_contact' => ['first_name' => 'Контакт F02', 'email' => 'guest-f02-api@example.test'],
        ])->assertCreated()->json('conversation.id');
        $row = SupportConversation::findOrFail($id);
        $this->assertSame('guest', $this->observation($row)->source_type);
        $this->assertSame([], $this->observation($row)->signals);

        $viewer = $this->getJson('/api/v1/support/conversations/'.$id.'/messages?after=0&wait=0')->assertOk()->json();
        foreach (['guest-f02-api@example.test', 'signals', 'source_type'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($viewer));
        }
        $buyer = User::factory()->create();
        app(Conversations::class)->claimGuest($buyer->id, $row->guest_digest);
        $this->assertSame('guest', $this->observation($row)->source_type); // История не переписывается при входе.
        $this->assertNull(app(BehaviorObservation::class)->moderatorSummary($row, $this->actor())); // Снимок прежнего контекста не отображается.
        app(Conversations::class)->customerMessage($row->id, $buyer->id, 'unused', 'Уточнение после входа', (string) Str::uuid());
        $this->assertSame('buyer', $this->observation($row)->source_type);
        $this->assertSame(1, SupportBehaviorObservation::whereKey($row->id)->count());
    }

    public function test_moderator_only_summary_expiration_and_bounded_prune_even_when_disabled(): void
    {
        $this->enable();
        $row = app(Conversations::class)->start(null, 'synthetic-expiry', 'Уточняю заказ', (string) Str::uuid());
        $other = app(Conversations::class)->start(null, 'synthetic-expiry-2', 'Уточняю заказ', (string) Str::uuid());
        $old = app(Conversations::class)->start(null, 'synthetic-expiry-old', 'Другой вопрос', (string) Str::uuid());
        $this->drain();
        $service = app(BehaviorObservation::class);
        $moderator = $this->actor();
        $ordinary = $this->actor(false);
        $this->assertNotNull($service->moderatorSummary($row, $moderator));
        $this->assertNull($service->moderatorSummary($row, $ordinary));
        $this->assertNull($service->moderatorSummary($row, User::factory()->create()));
        $this->observation($row)->update(['signals' => ['unknown-fixture']]);
        $this->assertNull($service->moderatorSummary($row, $moderator));
        $this->observation($row)->update(['signals' => []]);

        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->actingAs($moderator, 'web');
        Livewire::test(ViewConversation::class, ['record' => $row->id])
            ->assertSee('Поведенческое наблюдение')->assertSee('не влияет на маршрутизацию');
        $this->actingAs($ordinary, 'web');
        Livewire::test(ViewConversation::class, ['record' => $row->id])
            ->assertDontSee('Поведенческое наблюдение');

        $this->travel(6)->days();
        $this->assertNotNull($service->moderatorSummary($row, $moderator));
        $this->assertSame(0, $service->pruneExpired());
        // Свежее наблюдение второго диалога должно пережить очистку старого.
        app(Conversations::class)->customerMessage($other->id, null, 'synthetic-expiry-2', 'Повторный вопрос', (string) Str::uuid());
        $third = app(Conversations::class)->start(null, 'synthetic-expiry-3', 'Вопрос', (string) Str::uuid());
        $this->drain();
        $this->travel(1)->days();
        $this->assertNull($service->moderatorSummary($row, $moderator));
        $this->assertNotNull($service->moderatorSummary($other, $moderator));
        $this->assertSame(0, $row->fresh()->moderationActions()->count());
        config(['support_chat.behavior_shadow_enabled' => false]);
        $this->assertSame(1, $service->pruneExpired(1));
        $this->assertFalse(SupportBehaviorObservation::whereKey($row->id)->exists());
        $this->assertTrue(SupportBehaviorObservation::whereKey($old->id)->exists());
        $this->assertSame(1, $service->pruneExpired(1));
        $this->assertFalse(SupportBehaviorObservation::whereKey($old->id)->exists());
        $this->assertTrue(SupportBehaviorObservation::whereKey($other->id)->exists());
        $this->assertTrue(SupportBehaviorObservation::whereKey($third->id)->exists());
        $this->assertSame(1, $row->messages()->count());
        $this->assertSame('normal', $row->fresh()->moderation_state);
    }

    public function test_revocation_rollback_failure_and_confirmed_purge_do_not_change_moderation(): void
    {
        $this->enable();
        $chat = app(Conversations::class);
        $moderator = $this->actor();
        try {
            DB::transaction(function () use ($chat): void {
                $chat->start(null, 'synthetic-rolled-back', 'Новый вопрос', (string) Str::uuid());
                throw new \RuntimeException('synthetic rollback');
            });
        } catch (\RuntimeException $error) {
            $this->assertSame('synthetic rollback', $error->getMessage());
        }
        $this->assertSame(0, SupportBehaviorObservation::count());
        $this->assertSame(0, SupportConversation::count());

        $row = $chat->start(null, 'synthetic-purge', 'Вопрос', (string) Str::uuid());
        $this->drain();
        $this->assertNotNull(app(BehaviorObservation::class)->moderatorSummary($row, $moderator));
        $moderator->revokePermissionTo('moderate support_conversations');
        $this->assertNull(app(BehaviorObservation::class)->moderatorSummary($row, $moderator));
        // Отдельно проверяем штатную очистку переписки: FK убирает только её диагностический снимок.
        $moderator->givePermissionTo('moderate support_conversations');
        $classifier = app(SpamClassifier::class);
        $classifier->label($row->id, $moderator, true);
        $this->assertSame('quarantine', $row->fresh()->moderation_state);
        $this->travel(8)->days();
        $this->assertSame(1, $classifier->purge());
        $this->assertFalse(SupportBehaviorObservation::whereKey($row->id)->exists());
        $this->assertSame('quarantine', $row->fresh()->moderation_state);
        $this->assertNotNull($row->fresh()->trainingSample);

        // Сбой записи после коммита: изолируем и откатываем только наблюдение (без DDL в тестовой транзакции).
        Log::spy();
        $failWrite = true;
        DB::listen(static function ($query) use (&$failWrite): void {
            if ($failWrite && str_contains($query->sql, 'support_behavior_observations') && str_starts_with(strtolower($query->sql), 'insert')) {
                throw new \RuntimeException('synthetic observation storage failure');
            }
        });
        try {
            $failed = $chat->start(null, 'synthetic-store-unavailable', 'Уточняю доставку', (string) Str::uuid());
            $this->drain();
        } finally {
            $failWrite = false;
        }
        $this->assertFalse(SupportBehaviorObservation::whereKey($failed->id)->exists());
        Log::shouldHaveReceived('warning')->with('Поведенческое наблюдение обращений недоступно', ['failure_type' => \RuntimeException::class])->once();
        $this->assertSame(1, $failed->messages()->count());
        $this->assertSame('normal', $failed->fresh()->moderation_state);
        $this->assertSame(1, StaffNotificationEvent::where('type', SupportNewEvent::CODE)
            ->where('payload->conversation_id', $failed->id)->count());
    }

    public function test_async_queue_coalesces_pending_work_and_never_uses_sync_fallback(): void
    {
        $this->enable();
        $chat = app(Conversations::class);
        $row = $chat->start(null, 'synthetic-async-queue', 'Вопрос', (string) Str::uuid());
        $this->assertSame(0, SupportBehaviorObservation::count());
        $this->assertSame(1, DB::table('jobs')->count());
        $payload = (string) DB::table('jobs')->value('payload');
        $this->assertStringNotContainsString('synthetic-async-queue', $payload);
        $this->assertStringNotContainsString('Вопрос', $payload);
        $chat->customerMessage($row->id, null, 'synthetic-async-queue', 'Доставка?', (string) Str::uuid());
        $this->assertSame(1, DB::table('jobs')->count());
        $this->drain();
        $this->assertSame(0, SupportBehaviorObservation::count()); // Устаревший снимок не выдаём за текущий.
        $chat->customerMessage($row->id, null, 'synthetic-async-queue', 'Срок?', (string) Str::uuid());
        $this->drain();
        $this->assertSame($row->fresh()->last_customer_id, $this->observation($row)->message_id);
        config(['queue_workers.connection' => 'sync']);
        $chat->customerMessage($row->id, null, 'synthetic-async-queue', 'Спасибо', (string) Str::uuid());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNull(app(BehaviorObservation::class)->moderatorSummary($row, $this->actor()));
        $this->assertSame(4, $row->messages()->count());
    }

    public function test_optional_ingress_skips_full_existing_queue_without_changing_chat(): void
    {
        $this->enable();
        for ($i = 0; $i < BehaviorObservation::MAX_QUEUE_DEPTH; $i++) {
            DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0,
                'available_at' => now()->timestamp, 'created_at' => now()->timestamp]);
        }
        DB::enableQueryLog();
        try {
            $row = app(Conversations::class)->start(null, 'synthetic-overloaded-shadow', 'Вопрос', (string) Str::uuid());
            $queries = DB::getQueryLog();
        } finally { DB::disableQueryLog(); DB::flushQueryLog(); }
        $probe = array_values(array_filter($queries, fn ($q) => str_contains($q['query'], 'jobs') && str_starts_with(strtolower($q['query']), 'select')));
        $this->assertCount(1, $probe);
        $this->assertStringContainsString('limit', strtolower($probe[0]['query']));
        $this->assertStringNotContainsString('payload', strtolower($probe[0]['query']));
        $this->assertSame(0, SupportBehaviorObservation::count());
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%ObserveSupportBehavior%')->count());
        $this->assertSame('normal', $row->fresh()->moderation_state);
        $this->assertSame(1, $row->messages()->count());
        $this->assertSame(1, StaffNotificationEvent::where('type', SupportNewEvent::CODE)->where('payload->conversation_id', $row->id)->count());
    }

    public function test_queue_failure_and_unshared_cache_do_not_abort_messages(): void
    {
        $this->enable();
        $chat = app(Conversations::class);
        Log::spy();
        config(['queue.connections.database.table' => 'absent_synthetic_jobs']);
        $row = $chat->start(null, 'synthetic-queue-unavailable', 'Вопрос', (string) Str::uuid());
        $this->assertSame(1, $row->messages()->count());
        $this->assertSame('normal', $row->fresh()->moderation_state);
        $this->assertSame(0, SupportBehaviorObservation::count());
        Log::shouldHaveReceived('warning')->with('Поведенческое наблюдение обращений недоступно', ['failure_type' => \Illuminate\Database\QueryException::class])->once();
        config(['queue.connections.database.table' => 'jobs', 'cache.default' => 'array']);
        $chat->customerMessage($row->id, null, 'synthetic-queue-unavailable', 'Уточнение', (string) Str::uuid());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(2, $row->messages()->count());
    }

    public function test_expired_job_cannot_release_newer_lease_or_write_observation(): void
    {
        $this->enable();
        $chat = app(Conversations::class);
        $row = $chat->start(null, 'synthetic-async-expiry', 'Вопрос', (string) Str::uuid());
        $this->travel(BehaviorObservation::JOB_TTL_SECONDS + 1)->seconds();
        $chat->customerMessage($row->id, null, 'synthetic-async-expiry', 'Новый вопрос', (string) Str::uuid());
        $this->assertSame(2, DB::table('jobs')->count());
        $queue = Queue::getFacadeRoot()->queue->connection('database');
        $queue->pop('default')->fire();
        $this->assertSame(0, SupportBehaviorObservation::count());
        $chat->customerMessage($row->id, null, 'synthetic-async-expiry', 'Уточнение', (string) Str::uuid());
        $this->assertSame(1, DB::table('jobs')->count()); // Старое задание не сняло новую аренду.
        $this->drain();
        $this->assertSame(0, SupportBehaviorObservation::count());
        $chat->customerMessage($row->id, null, 'synthetic-async-expiry', 'Следующий вопрос', (string) Str::uuid());
        $this->assertSame($row->fresh()->last_customer_id, $this->observation($row)->message_id);
    }

    public function test_large_history_from_other_contexts_does_not_increase_observation_query_budget(): void
    {
        $this->enable();
        $buyer = User::factory()->create();
        $other = User::factory()->create();
        $now = now();
        for ($batch = 0; $batch < 10; $batch++) {
            $rows = [];
            for ($n = 0; $n < 100; $n++) {
                $old = $batch % 2 === 0;
                $rows[] = ['owner_id' => $old ? $buyer->id : $other->id,
                    'creation_key' => hash('sha256', 'f02-history-'.$batch.'-'.$n),
                    'created_at' => $old ? $now->copy()->subDays(30) : $now,
                    'updated_at' => $now, 'last_message_at' => $now];
            }
            SupportConversation::query()->insert($rows);
        }
        $this->assertSame(1000, SupportConversation::count());
        $chat = app(Conversations::class);
        DB::enableQueryLog();
        try {
            $row = $chat->start($buyer->id, 'unused', 'Тестовый запрос', (string) Str::uuid());
            $httpQueries = DB::getQueryLog();
            DB::flushQueryLog();
            $this->drain();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame([], $this->observation($row)->signals);
        $this->assertSame([], array_values(array_filter($httpQueries, fn ($q) => str_contains($q['query'], 'support_behavior_observations') || str_contains($q['query'], 'recent_support_starts'))));
        $specific = array_values(array_filter($queries, fn ($q) => str_contains($q['query'], 'recent_support_starts') || str_contains($q['query'], 'support_behavior_observations')));
        $this->assertCount(2, $specific);
        $reads = array_values(array_filter($queries, fn ($q) => str_starts_with(strtolower($q['query']), 'select')
            && str_contains($q['query'], 'support_conversations') && str_contains($q['query'], 'last_customer_id')
            && str_contains($q['query'], 'guest_digest')));
        $this->assertCount(1, $reads); // Итого: один короткий lock-read, один bounded count и один upsert.
        $this->assertStringContainsString('limit', strtolower($specific[0]['query']));
        $this->assertStringNotContainsString('body', $specific[0]['query']);
        $this->assertStringNotContainsString('guest_contact', $specific[0]['query']);
    }
}
