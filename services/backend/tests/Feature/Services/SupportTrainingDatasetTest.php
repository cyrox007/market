<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\SupportConversations\Pages\ViewConversation;
use App\Jobs\ObserveSupportBehavior;
use App\Models\SupportClassifierState;
use App\Models\SupportBehaviorObservation;
use App\Models\SupportConversation;
use App\Models\SupportDatasetSample;
use App\Models\SupportModerationAction;
use App\Models\User;
use App\Services\SupportChat\BehaviorObservation;
use App\Services\SupportChat\Conversations;
use App\Services\SupportChat\SpamClassifier;
use App\Services\SupportChat\TrainingDataset;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SupportTrainingDatasetTest extends TestCase
{
    private function enable(): void
    {
        Http::preventStrayRequests();
        Queue::fake()->except([ObserveSupportBehavior::class]);
        config(['support_chat.dataset_labeling_enabled' => true, 'support_chat.behavior_shadow_enabled' => true,
            'queue_workers.connection' => 'database', 'cache.default' => 'database']);
    }

    private function actor(bool $moderate = true): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('editor', 'web'));
        $user->givePermissionTo(['viewAny support_conversations', 'view support_conversations', 'update support_conversations']);
        if ($moderate) { $user->givePermissionTo('moderate support_conversations'); }
        return $user;
    }

    private function drainShadowQueue(): void
    {
        // The F02 worker really executes the optional database job in the fixture; all other traffic remains fake.
        $queue = Queue::getFacadeRoot()->queue->connection('database');
        while ($job = $queue->pop('default')) { $job->fire(); }
    }

    private function conversation(?User $buyer = null, bool $drain = true): SupportConversation
    {
        $row = app(Conversations::class)->start($buyer?->id, 'synthetic-only', 'Синтетический вопрос', (string) Str::uuid(),
            ['first_name' => 'PRIVATE-FIXTURE', 'email' => 'dataset@example.test'])->fresh();
        if ($drain && config('support_chat.behavior_shadow_enabled')) { $this->drainShadowQueue(); }
        return $row;
    }

    private function label(SupportConversation $row, User $actor, string $purpose = 'product', string $safety = 'ordinary', int $revision = 0): void
    {
        app(TrainingDataset::class)->label($row->id, $actor, $purpose, $safety, 'reviewed_context', $revision, max($row->last_customer_id, $row->last_manager_id));
    }

    public function test_manual_livewire_labels_do_not_change_legacy_decisions_or_expose_private_data(): void
    {
        $this->enable();
        $row = $this->conversation();
        $moderator = $this->actor();
        $manager = $this->actor(false);
        $before = $row->getRawOriginal();
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->actingAs($moderator, 'web');
        $page = Livewire::test(ViewConversation::class, ['record' => $row->id])
            ->assertSee('Ручная разметка выборки')
            ->set('datasetPurpose', 'product')->set('datasetSafety', 'spam')->set('datasetReason', 'reviewed_context')
            ->call('saveDataset')->assertHasNoErrors()->assertSee('Метка версии 1');
        $created = SupportDatasetSample::whereKey($row->id)->sole();
        $this->assertSame('spam', $created->safety);
        $this->assertSame([], $created->signals);
        $this->assertSame([], $created->toArray());
        $this->assertSame($before['moderation_state'], $row->fresh()->moderation_state);
        $this->assertSame($before['state'], $row->fresh()->state);
        $this->assertNull($row->fresh()->assigned_to);
        $this->assertNull($row->trainingSample()->first());
        $this->assertNull(SupportClassifierState::find(1));
        $page->call('saveDataset')->assertHasNoErrors();
        $this->assertSame(1, SupportDatasetSample::count());
        $this->assertSame(1, SupportModerationAction::where('action','dataset_label')->count());
        $page->set('datasetSafety', 'ordinary')->call('saveDataset')->assertHasNoErrors()->assertSee('Метка версии 2');
        $this->assertSame('ordinary', $created->fresh()->safety);
        $this->assertSame(2, SupportModerationAction::where('action','dataset_label')->count());
        $this->assertSame($moderator->id, SupportModerationAction::where('action','dataset_label')->latest('id')->first()->actor_id);
        $serialized = json_encode([$created->fresh()->getRawOriginal(), SupportModerationAction::where('action','dataset_label')->get()->toArray()], JSON_UNESCAPED_UNICODE);
        foreach (['PRIVATE-FIXTURE','dataset@example.test','synthetic-only','Синтетический вопрос'] as $private) {
            $this->assertStringNotContainsString($private, $serialized);
        }
        $this->actingAs($manager,'web');
        Livewire::test(ViewConversation::class, ['record' => $row->id])->assertDontSee('Ручная разметка выборки')
            ->call('saveDataset')->assertForbidden();
        $this->assertNull(app(TrainingDataset::class)->summary($row, $manager));
    }

    public function test_time_partition_is_frozen_per_group_and_stale_corrections_do_not_overwrite(): void
    {
        $this->enable();
        $this->travelTo(now()->utc()->startOfDay());
        $actor = $this->actor();
        $first = $this->conversation();
        $this->label($first, $actor);
        $policy = SupportClassifierState::findOrFail(2)->statistics;
        $fixed = SupportDatasetSample::whereKey($first->id)->firstOrFail();
        $this->assertSame('train', $fixed->partition);
        $this->travel(15)->days();
        $second = $this->conversation(User::factory()->create());
        $this->label($second, $actor, 'order', 'flood');
        $this->assertSame('validation', SupportDatasetSample::whereKey($second->id)->firstOrFail()->partition);
        $this->label($first, $actor, 'return', 'ordinary', 1);
        $this->assertSame('train', $fixed->fresh()->partition);
        $this->assertEquals($fixed->expires_at, $fixed->fresh()->expires_at);
        $this->assertSame($policy, SupportClassifierState::findOrFail(2)->statistics);
        try {
            $this->label($first, $actor, 'delivery', 'ordinary', 1);
            $this->fail('Stale correction accepted');
        } catch (ValidationException $e) { $this->assertArrayHasKey('dataset', $e->errors()); }
        $this->assertSame('return', $fixed->fresh()->purpose);
        $report = app(TrainingDataset::class)->report();
        $this->assertSame(0, $report['train']['total']);
        $this->assertSame(1, $report['validation']['total']);
        $this->assertSame(1, $report['excluded_temporal']);
        $this->assertSame(0, $report['train']['purpose']['return']);
        $this->assertSame(0, $report['train']['safety']['spam']);
        $this->assertSame(1, $report['validation']['safety']['flood']);
        $this->artisan('support-chat:dataset-report')->assertExitCode(0);
    }

    public function test_temporal_group_excludes_late_messages_and_relabels_at_the_half_open_boundary(): void
    {
        $this->enable();
        $this->travelTo(now()->utc()->startOfDay());
        $actor = $this->actor();
        $buyer = User::factory()->create();
        $crossing = $this->conversation($buyer);
        $this->label($crossing, $actor);
        $original = $crossing->datasetSample()->firstOrFail();
        $cutoff = SupportClassifierState::findOrFail(2)->statistics;
        $this->travel(13)->days();
        $this->label($crossing->fresh(), $actor, 'delivery', 'ordinary', 1);
        $initialReport = app(TrainingDataset::class)->report();
        $this->assertSame(1, $initialReport['train']['total']);
        $this->assertSame(0, $initialReport['excluded_temporal']);
        $isolated = $this->conversation(User::factory()->create());
        $this->label($isolated, $actor);
        $managerCrossing = $this->conversation(User::factory()->create());
        $this->label($managerCrossing, $actor);
        $lateFirstLabel = $this->conversation(User::factory()->create());
        $this->travel(1)->days(); // Exactly cutoff at UTC midnight: validation is half-open.
        $validation = $this->conversation(User::factory()->create());
        $this->label($validation, $actor, 'order', 'ordinary');
        $this->assertSame('validation', $validation->datasetSample()->firstOrFail()->partition);
        $this->label($lateFirstLabel, $actor);
        $this->assertSame('train', $lateFirstLabel->datasetSample()->firstOrFail()->partition);
        $this->assertSame(3, app(TrainingDataset::class)->report()['train']['total']);
        $this->assertSame(1, app(TrainingDataset::class)->report()['excluded_temporal']);

        $message = app(Conversations::class)->customerMessage($crossing->id, $buyer->id, 'unused',
            'SYNTHETIC-LATE-MESSAGE', (string) Str::uuid());
        $this->drainShadowQueue();
        // Exclude immediately, even before a moderator has updated the label.
        $report = app(TrainingDataset::class)->report();
        $this->assertSame(2, $report['train']['total']);
        $this->assertSame(2, $report['excluded_temporal']);
        $this->assertSame(1, $report['validation']['total']);
        $this->assertTrue(app(TrainingDataset::class)->summary($crossing->fresh(), $actor)['time_excluded']);
        $observation = SupportBehaviorObservation::findOrFail($crossing->id)->getRawOriginal();
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->actingAs($actor, 'web');
        $page = Livewire::test(ViewConversation::class, ['record' => $crossing->id])
            ->assertSee('Исключено из сводной выборки');
        // Opening the existing card marks messages as read; label itself must not change conversation.
        $before = $crossing->fresh()->getRawOriginal();
        $page->set('datasetPurpose', 'return')->set('datasetSafety', 'spam')->set('datasetReason', 'reviewed_context')
            ->call('saveDataset')->assertHasNoErrors()->assertSee('Исключено из сводной выборки');
        $label = $crossing->datasetSample()->firstOrFail();
        $this->assertSame(3, $label->revision);
        $this->assertSame($message->id, $label->source_message_id);
        $this->assertSame('train', $label->partition);
        $this->assertEquals($original->expires_at, $label->expires_at);
        $this->assertSame($before, $crossing->fresh()->getRawOriginal());
        $this->assertSame($observation, SupportBehaviorObservation::findOrFail($crossing->id)->getRawOriginal());
        $this->assertNull(SupportClassifierState::find(1));
        $this->assertSame($cutoff, SupportClassifierState::findOrFail(2)->statistics);
        $page->call('saveDataset')->assertHasNoErrors(); // Exact repeat doesn't make a new version.
        $this->assertSame(3, $crossing->datasetSample()->firstOrFail()->revision);
        app(Conversations::class)->managerMessage($managerCrossing->id,$actor,'SYNTHETIC-LATE-REPLY',(string)Str::uuid());
        $report = app(TrainingDataset::class)->report();
        $this->assertSame(1, $report['train']['total']); // Isolated pre-cutoff group unaffected.
        $this->assertSame(1, $report['validation']['total']);
        $this->assertSame(3, $report['excluded_temporal']);
        $this->assertSame(3, $report['excluded']);
        $this->assertSame(0, $report['train']['safety']['spam']);
        $this->assertSame(0, $report['validation']['purpose']['return']);
        $encoded = json_encode($report, JSON_THROW_ON_ERROR);
        foreach (['SYNTHETIC-LATE-MESSAGE','SYNTHETIC-LATE-REPLY','dataset@example.test','PRIVATE-FIXTURE','source_message_id'] as $private) {
            $this->assertStringNotContainsString($private, $encoded);
        }
        $this->withToken($buyer->createToken('test')->plainTextToken);
        $session=$this->postJson('/api/v1/support/session')->assertOk()->json();
        $this->withHeader('X-Support-CSRF',$session['csrf']);
        $response=$this->getJson('/api/v1/support/conversations/'.$crossing->id.'/messages?after=0&wait=0')->assertOk()->getContent();
        foreach (['excluded_temporal','time_excluded','dataset_label','partition','reviewed_context'] as $private) {
            $this->assertStringNotContainsString($private,$response);
        }
        $actor->revokePermissionTo('moderate support_conversations');
        $this->assertNull(app(TrainingDataset::class)->summary($crossing,$actor));
        $this->travel(31)->days();
        $expired = app(TrainingDataset::class)->report();
        $this->assertSame(0,$expired['excluded_temporal']);
        $this->assertSame(0,$expired['train']['total']);
        $this->assertSame(0,$expired['validation']['total']);
        $this->assertGreaterThan(0,app(TrainingDataset::class)->pruneExpired());
        $this->assertSame(0,SupportDatasetSample::count());
    }

    public function test_missing_or_malformed_policy_never_claims_an_eligible_split(): void
    {
        $this->enable();
        $row = $this->conversation();
        $actor = $this->actor();
        $dataset = app(TrainingDataset::class);
        $this->assertSame(['status'=>'policy_unavailable'],$dataset->report());
        $this->label($row,$actor);
        $policy = SupportClassifierState::findOrFail(2);
        foreach ([['version'=>1,'cutoff_utc'=>'invalid'], ['version'=>1,'cutoff_utc'=>'2026-01-02T00:00:00+03:00'], ['version'=>2,'cutoff_utc'=>'2026-01-02T00:00:00+00:00']] as $invalid) {
            $policy->update(['statistics'=>$invalid]);
            $this->assertSame(['status'=>'policy_unavailable'],$dataset->report());
            $this->assertTrue($dataset->summary($row,$actor)['time_excluded']);
        }
        $policy->delete();
        $this->assertSame(['status'=>'policy_unavailable'],$dataset->report());
        $this->artisan('support-chat:dataset-report')->assertExitCode(1);
        $another = $this->conversation(User::factory()->create());
        foreach ([[$row,1],[$another,0]] as [$group,$revision]) {
            try { $this->label($group,$actor,'delivery','ordinary',$revision); $this->fail('Missing policy recreated or correction accepted'); }
            catch (ValidationException $e) { $this->assertArrayHasKey('dataset',$e->errors()); }
        }
        $this->assertNull(SupportClassifierState::find(2));
        $this->assertSame(1,$row->datasetSample()->firstOrFail()->revision);
        $this->assertNull($another->datasetSample()->first());
    }

    public function test_expiry_purge_and_restore_are_independent_of_existing_binary_training(): void
    {
        $this->enable();
        $actor = $this->actor();
        $row = $this->conversation();
        $this->label($row, $actor);
        $classifier = app(SpamClassifier::class);
        $classifier->label($row->id,$actor,true);
        $classifier->label($row->id,$actor,false);
        $this->assertSame('ordinary', $row->datasetSample()->firstOrFail()->safety);
        $classifier->label($row->id,$actor,true);
        $this->travel(8)->days();
        $this->assertSame(1, $classifier->purge());
        $this->assertNull($row->datasetSample()->first());
        $this->assertSame(0, $row->moderationActions()->where('action','dataset_label')->count());
        $this->assertTrue($row->trainingSample()->firstOrFail()->spam);
        $classifier->label($row->id,$actor,false);
        $this->assertFalse($row->trainingSample()->firstOrFail()->spam);
        $fresh = $this->conversation();
        $this->label($fresh,$actor);
        $this->travel(31)->days();
        $this->assertNull(app(TrainingDataset::class)->summary($fresh,$actor));
        $this->assertSame(0, app(TrainingDataset::class)->report()['train']['total']);
        config(['support_chat.dataset_labeling_enabled'=>false]);
        $this->assertSame(1, app(TrainingDataset::class)->pruneExpired(1));
        $this->assertSame(0, SupportDatasetSample::count());
        $this->assertSame(0, $fresh->moderationActions()->where('action','dataset_label')->count());
        $this->assertSame(1, $fresh->messages()->count());
        config(['support_chat.dataset_labeling_enabled'=>true]);
        $another = $this->conversation();
        $this->label($another,$actor);
        $another->delete();
        $this->assertSame(0, SupportDatasetSample::count());
    }

    public function test_rollback_new_message_context_and_customer_api_never_expose_annotation(): void
    {
        $this->enable();
        $buyer = User::factory()->create();
        $actor = $this->actor();
        $row = $this->conversation($buyer);
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($row,$actor): void {
                $this->label($row,$actor);
                throw new \RuntimeException('synthetic rollback');
            });
            $this->fail('Rollback not raised');
        } catch (\RuntimeException $e) { $this->assertSame('synthetic rollback',$e->getMessage()); }
        $this->assertNull($row->datasetSample()->first());
        $this->assertNull(SupportClassifierState::find(2));
        $this->assertSame(0,$row->moderationActions()->where('action','dataset_label')->count());
        $this->label($row,$actor);
        $message = app(Conversations::class)->customerMessage($row->id,$buyer->id,'unused','Синтетическое уточнение',(string)Str::uuid());
        $this->drainShadowQueue();
        try { $this->label($row,$actor,'delivery','ordinary',1); $this->fail('Stale message accepted'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('dataset',$e->errors()); }
        $this->label($row->fresh(),$actor,'product','ordinary',1);
        $sample=$row->datasetSample()->firstOrFail();
        $this->assertSame(2,$sample->revision);
        $this->assertSame($message->id,$sample->source_message_id);
        $this->withToken($buyer->createToken('test')->plainTextToken);
        $session=$this->postJson('/api/v1/support/session')->assertOk()->json();
        $this->withHeader('X-Support-CSRF',$session['csrf']);
        $response=$this->getJson('/api/v1/support/conversations/'.$row->id.'/messages?after=0&wait=0')->assertOk()->getContent();
        foreach (['dataset_label','dataset_version','source_message_id','reviewed_context','partition','synthetic-v1-'] as $private) {
            $this->assertStringNotContainsString($private,$response);
        }
    }

    public function test_livewire_rejects_manager_reply_after_annotation_form_opened(): void
    {
        $this->enable();
        $moderator = $this->actor();
        $manager = $this->actor(false);
        $row = $this->conversation(User::factory()->create());
        $this->label($row, $moderator);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->actingAs($moderator, 'web');
        $page = Livewire::test(ViewConversation::class, ['record' => $row->id]);
        $reply = app(Conversations::class)->managerMessage($row->id, $manager, 'Новый синтетический ответ', (string) Str::uuid());
        // Even a replay of the same labels cannot bypass the stale conversation context.
        $page->call('saveDataset')->assertHasErrors(['dataset'])->assertSee('Переписка или метка изменились');
        $page->set('datasetPurpose', 'delivery')->call('saveDataset')->assertHasErrors(['dataset']);
        $this->assertSame(1, $row->datasetSample()->firstOrFail()->revision);
        $this->assertSame(1, $row->moderationActions()->where('action','dataset_label')->count());
        $page->call('reloadDataset')->set('datasetPurpose', 'delivery')->call('saveDataset')->assertHasNoErrors();
        $sample = $row->datasetSample()->firstOrFail();
        $this->assertSame(2, $sample->revision);
        $this->assertSame($reply->id, $sample->source_message_id);
        $this->assertSame(2, $row->moderationActions()->where('action','dataset_label')->count());
        $page->call('saveDataset')->assertHasNoErrors();
        $this->assertSame(2, $row->moderationActions()->where('action','dataset_label')->count());
    }

    public function test_async_shadow_pending_does_not_invent_or_update_a_confirmed_sample(): void
    {
        $this->enable();
        $row=$this->conversation(User::factory()->create(),drain:false);
        $actor=$this->actor();
        $this->assertNull(SupportBehaviorObservation::find($row->id));
        $this->label($row,$actor);
        $this->assertNull($row->datasetSample()->firstOrFail()->signals);
        $this->assertSame(1,app(TrainingDataset::class)->report()['excluded']);
        $this->drainShadowQueue();
        $this->assertNotNull(SupportBehaviorObservation::find($row->id));
        $this->assertNull($row->datasetSample()->firstOrFail()->signals);
        $this->label($row,$actor,'order','ordinary',1);
        $this->assertNull($row->datasetSample()->firstOrFail()->signals);
        $this->assertSame(1,app(TrainingDataset::class)->report()['excluded']);
        $this->assertSame(0,app(TrainingDataset::class)->report()['train']['total']);
        $message=app(Conversations::class)->customerMessage($row->id,$row->owner_id,'unused','Новый синтетический контекст',(string)Str::uuid());
        $this->drainShadowQueue();
        $this->label($row->fresh(),$actor,'order','ordinary',2);
        $this->assertSame($message->id,$row->datasetSample()->firstOrFail()->source_message_id);
        $this->assertIsArray($row->datasetSample()->firstOrFail()->signals);
        $this->assertSame(1,app(TrainingDataset::class)->report()['train']['total']);
    }

    public function test_guest_claim_rejects_stale_unvalidated_observation_but_preserves_confirmed_snapshot(): void
    {
        $this->enable();
        $actor = $this->actor();
        $conversations = app(Conversations::class);
        $behavior = app(BehaviorObservation::class);
        $validated = $this->conversation();
        $unvalidated = $this->conversation();
        foreach ([$validated, $unvalidated] as $row) {
            $conversations->customerMessage($row->id, null, $row->guest_digest, 'Синтетический вопрос', (string) Str::uuid());
            $this->drainShadowQueue();
            $observation = SupportBehaviorObservation::findOrFail($row->id);
            $this->assertSame('guest', $observation->source_type);
            $this->assertContains('repetition_activity', $observation->signals);
            $this->assertNotNull($behavior->moderatorSummary($row, $actor));
        }
        $validated->refresh();
        $unvalidated->refresh();
        $this->label($validated, $actor);
        $confirmed = $validated->datasetSample()->firstOrFail();
        $stale = SupportBehaviorObservation::findOrFail($unvalidated->id)->getRawOriginal();
        $buyer = User::factory()->create();
        // The real claim operation transfers both synthetic guest conversations in one transaction.
        DB::transaction(fn () => $conversations->claimGuest($buyer->id, $unvalidated->guest_digest));
        $validated->refresh();
        $unvalidated->refresh();
        $this->assertSame($buyer->id, $validated->owner_id);
        $this->assertSame($buyer->id, $unvalidated->owner_id);
        $this->assertNull($unvalidated->guest_digest);
        $this->assertSame($stale, SupportBehaviorObservation::findOrFail($unvalidated->id)->getRawOriginal());
        $this->assertNull($behavior->moderatorSummary($unvalidated, $actor));

        // The last customer message is unchanged, but its guest observation no longer belongs to the current buyer context.
        $this->assertSame($stale['message_id'], $unvalidated->last_customer_id);
        $this->label($unvalidated, $actor);
        $this->assertNull($unvalidated->datasetSample()->firstOrFail()->signals);
        $this->assertSame(1, app(TrainingDataset::class)->report()['excluded']);
        $this->assertSame(1, app(TrainingDataset::class)->report()['train']['total']);
        // Already confirmed snapshots are immutable for the same message context, even after the claim.
        $this->label($validated, $actor, 'order', 'ordinary', 1);
        $relabelled = $validated->datasetSample()->firstOrFail();
        $this->assertSame($confirmed->signals, $relabelled->signals);
        $this->assertSame($confirmed->source_message_id, $relabelled->source_message_id);
        $this->assertEquals($confirmed->expires_at, $relabelled->expires_at);

        $message = $conversations->customerMessage($unvalidated->id, $buyer->id, 'unused', 'Уточнение после входа', (string) Str::uuid());
        $this->drainShadowQueue();
        $fresh = SupportBehaviorObservation::findOrFail($unvalidated->id);
        $this->assertSame('buyer', $fresh->source_type);
        $this->assertSame($message->id, $fresh->message_id);
        $this->assertNotNull($behavior->moderatorSummary($unvalidated, $actor));
        $this->label($unvalidated->fresh(), $actor, 'order', 'ordinary', 1);
        $this->assertSame($fresh->signals, $unvalidated->datasetSample()->firstOrFail()->signals);
        $this->assertSame(0, app(TrainingDataset::class)->report()['excluded']);
        $this->assertSame(2, app(TrainingDataset::class)->report()['train']['total']);
    }

    public function test_disabled_revoked_invalid_and_bounded_quality_report(): void
    {
        Http::preventStrayRequests(); Queue::fake();
        $row = $this->conversation();
        $actor = $this->actor();
        $this->assertFalse(app(TrainingDataset::class)->enabled());
        $indexes = \Illuminate\Support\Facades\Schema::getIndexes('support_dataset_samples');
        $this->assertContains('support_dataset_partition_expiry_idx',array_column($indexes,'name'));
        foreach ($indexes as $index) { $this->assertLessThanOrEqual(64,strlen($index['name'])); }
        $this->assertNull(app(TrainingDataset::class)->summary($row,$actor));
        try { $this->label($row,$actor); $this->fail('Disabled annotation accepted'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('dataset',$e->errors()); }
        $this->enable();
        try { $this->label($row,$actor,'PRIVATE-FIXTURE'); $this->fail('Free text accepted'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('dataset',$e->errors()); }
        $this->label($row,$actor);
        $this->assertSame(1,app(TrainingDataset::class)->report()['excluded']); // No F02 snapshot when created.
        $actor->revokePermissionTo('moderate support_conversations');
        $this->assertNull(app(TrainingDataset::class)->summary($row,$actor));
        try { $this->label($row,$actor,'order','ordinary',1); $this->fail('Revoked actor accepted'); }
        catch (\Illuminate\Auth\Access\AuthorizationException) { $this->assertTrue(true); }
        $this->assertSame(1,$row->datasetSample()->firstOrFail()->revision);
        // Synthetic aggregate-only fixture, no messages, contacts or owners. Bounded chunks work on SQLite and MySQL.
        for ($offset=0; $offset<1000; $offset+=100) {
            $conversations=[];
            for ($n=$offset; $n<$offset+100; $n++) {
                $conversations[]=['creation_key'=>hash('sha256','dataset-fixture-'.$n),'state'=>'new','last_message_at'=>now(),'created_at'=>now(),'updated_at'=>now()];
            }
            \Illuminate\Support\Facades\DB::table('support_conversations')->insert($conversations);
            $keys=array_column($conversations,'creation_key');
            $rows=SupportConversation::whereIn('creation_key',$keys)->pluck('id')->map(fn($id)=>[
                'conversation_id'=>$id,'purpose'=>'product','safety'=>'ordinary','reason'=>'reviewed_context',
                'partition'=>'train','dataset_version'=>1,'revision'=>1,'source_message_id'=>0,'signals'=>'[]','expires_at'=>now()->addDay(),
                'created_at'=>now(),'updated_at'=>now(),
            ])->all();
            \Illuminate\Support\Facades\DB::table('support_dataset_samples')->insert($rows);
        }
        $this->assertSame(['status'=>'limit_exceeded','limit'=>1000], app(TrainingDataset::class)->report());
        $this->artisan('support-chat:dataset-report')->assertExitCode(1);
    }

    public function test_migration_identifiers_and_full_f03_rollback_reapply_preserve_legacy(): void
    {
        $this->enable();
        $row=$this->conversation();
        $actor=$this->actor();
        app(SpamClassifier::class)->label($row->id,$actor,false);
        $legacy=SupportClassifierState::findOrFail(1)->statistics;
        $this->label($row,$actor);
        $schema=\Illuminate\Support\Facades\Schema::getFacadeRoot();
        // Full migrated schema: database identifiers generated on SQLite must also fit MySQL's limit.
        foreach ($schema->getTables() as $table) {
            foreach ($schema->getIndexes($table['name']) as $index) {
                $this->assertLessThanOrEqual(64,strlen($index['name']), $table['name'].':'.$index['name']);
            }
        }
        // MySQL DDL implicitly commits; the existing real-service race fixture exercises
        // down/up outside RefreshDatabase's transaction, after verifying concurrent labels.
        if (\Illuminate\Support\Facades\DB::connection()->getDriverName() === 'mysql') { return; }
        $migration=require database_path('migrations/2026_12_25_090000_create_support_dataset_samples.php');
        $migration->down();
        $this->assertFalse($schema->hasTable('support_dataset_samples'));
        $this->assertNull(SupportClassifierState::find(2));
        $this->assertSame($legacy,SupportClassifierState::findOrFail(1)->statistics);
        $this->assertFalse($row->trainingSample()->firstOrFail()->spam);
        $this->assertSame(1,$row->moderationActions()->where('action','not_spam')->count());
        $this->assertSame(0,$row->moderationActions()->where('action','dataset_label')->count());
        $migration->up();
        $this->assertTrue($schema->hasTable('support_dataset_samples'));
        $this->assertSame(0,SupportDatasetSample::count());
        $this->assertContains('support_dataset_partition_expiry_idx',array_column($schema->getIndexes('support_dataset_samples'),'name'));
    }

    public function test_synthetic_holdout_is_pinned_and_never_part_of_runtime_selection(): void
    {
        $this->enable();
        $file = base_path('tests/Fixtures/support/holdout-v1.json');
        $this->assertSame('d7f2c9a6552c3c9e92997794ee60d4c0e076ae95c2e014573941bf6a4a79ecaf', hash_file('sha256',$file));
        $holdout = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(count($holdout), array_unique(array_column($holdout,'group')));
        foreach ($holdout as $example) {
            $this->assertSame('holdout',$example['partition']);
            $this->assertStringStartsWith('synthetic-v1-', $example['group']);
        }
        $this->label($this->conversation(),$this->actor());
        $this->assertSame(1, SupportDatasetSample::count());
        $this->assertSame(0, SupportDatasetSample::where('partition','holdout')->count());
        $this->assertArrayNotHasKey('holdout',app(TrainingDataset::class)->report());
    }
}
