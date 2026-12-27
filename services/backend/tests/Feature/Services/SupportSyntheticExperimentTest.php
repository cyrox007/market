<?php

namespace Tests\Feature\Services;

use App\Filament\Pages\ServiceToolsPage;
use App\Models\SupportClassifierState;
use App\Models\SupportConversation;
use App\Models\User;
use App\Services\SupportChat\SyntheticExperimentEvaluator;
use App\Services\SupportChat\SyntheticExperimentRegistry as Registry;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SupportSyntheticExperimentTest extends TestCase
{
    private function actor(array $permissions): User
    {
        \Spatie\Permission\Models\Permission::findOrCreate("viewAny service_tools", "web");
        $user=User::factory()->create(); $user->assignRole(Role::findOrCreate('editor','web'));
        $user->givePermissionTo(['viewAny service_tools',...$permissions]);
        return $user;
    }

    public function test_fixed_evaluation_via_admin_queue_and_atomic_control(): void
    {
        Http::preventStrayRequests();
        config(['support_chat.synthetic_experiment_enabled'=>true]);
        $trainer=$this->actor([Registry::TRAIN]); $switcher=$this->actor([Registry::SWITCH]);
        $manager=$this->actor([]);
        $registry=app(Registry::class);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $this->actingAs($manager,'web');
        Livewire::test(ServiceToolsPage::class)->assertDontSee('Лаборатория обращений')->call('requestExperiment',0)->assertForbidden();
        $this->actingAs($trainer,'web');
        $page=Livewire::test(ServiceToolsPage::class)->assertSee('Лаборатория обращений')->set('experimentCandidate','pa_word')->call('requestExperiment',0)->assertHasNoErrors();
        $this->assertSame(1,Queue::connection('database')->size('support-experiment'));
        $page->call('requestExperiment',1)->assertHasErrors('experiment');
        $job=Queue::connection('database')->pop('support-experiment'); $this->assertNotNull($job); $job->fire();
        $summary=$registry->summary($trainer);
        $this->assertNull($summary['active']); $this->assertFalse($summary['pending']);
        $this->assertArrayHasKey('pa_word',$summary['versions']);
        $report=$summary['versions']['pa_word'];
        $this->assertSame('synthetic-only',$report['origin']); $this->assertNull($report['real_quality']);
        foreach (['guest','buyer'] as $source) { $this->assertSame(20,$report['metrics']['safety']['candidate'][$source]['n']); $this->assertNull($report['metrics']['safety']['candidate'][$source]['actual_false_isolation']); }
        $this->assertNull(SupportClassifierState::find(1)); $this->assertNull(SupportClassifierState::find(2)); $this->assertSame(0,SupportConversation::count());
        $page->call('switchExperiment','pa_word',$summary['revision'])->assertForbidden();
        $this->actingAs($switcher,'web');
        Livewire::test(ServiceToolsPage::class)->call('switchExperiment','pa_word',$summary['revision'])->assertHasNoErrors();
        $active=$registry->summary($switcher); $this->assertTrue($active['usable']); $this->assertSame('pa_word',$active['active']);
        try { $registry->switch($switcher,null,$summary['revision']); $this->fail('Stale switch permitted'); } catch (ValidationException) {}
        $registry->switch($switcher,null,$active['revision'],true);
        $rolled=$registry->summary($switcher); $this->assertNull($rolled['active']); $this->assertSame('pa_word',$rolled['previous']);
        $registry->switch($switcher,null,$rolled['revision'],true);
        $this->assertSame('pa_word',$registry->summary($switcher)['active']);
        // Missing/invalid artifact must not clear historical selection or touch chat state.
        $fake=new class extends SyntheticExperimentEvaluator { public function fingerprint(string $candidate): string { throw new \RuntimeException('missing'); } };
        $broken=new Registry($fake); $this->assertFalse($broken->summary($switcher)['usable']);
        $this->assertSame('pa_word',$broken->summary($switcher)['active']);
        config(['support_chat.synthetic_experiment_enabled'=>false]);
        $this->assertNull($registry->summary($switcher));
        config(['support_chat.synthetic_experiment_enabled'=>true]);
        $this->app->detectEnvironment(fn()=> 'production');
        $this->assertNull($registry->summary($switcher));
    }

    public function test_revoked_permission_and_failed_fit_never_activate_and_stale_jobs_are_ignored(): void
    {
        Http::preventStrayRequests(); config(['support_chat.synthetic_experiment_enabled'=>true]);
        $actor=$this->actor([Registry::TRAIN,Registry::SWITCH]); $registry=app(Registry::class);
        $registry->request($actor,'nb_word',0); $actor->revokePermissionTo(Registry::TRAIN);
        $job=Queue::connection('database')->pop('support-experiment'); $job->fire();
        $s=$registry->summary($actor); $this->assertSame([],$s['versions']); $this->assertNull($s['active']); $this->assertFalse($s['pending']);
        $actor->givePermissionTo(Registry::TRAIN);
        $fake=new class extends SyntheticExperimentEvaluator { public function evaluate(string $candidate): array { throw new \RuntimeException('training_failed'); } };
        $broken=new Registry($fake); $broken->request($actor,'nb_word',$s['revision']);
        $queued=Queue::connection('database')->pop('support-experiment');
        $broken->process($s['revision']+1); $queued->delete();
        $end=$broken->summary($actor); $this->assertSame([],$end['versions']); $this->assertFalse($end['pending']);
        $broken->process($s['revision']+1); $this->assertSame($end,$broken->summary($actor));
        $this->assertSame('failed',end($end['history'])['action']);
    }

    public function test_expired_pending_is_fixed_bound_and_migration_rolls_back_only_f05(): void
    {
        Http::preventStrayRequests(); config(['support_chat.synthetic_experiment_enabled'=>true]);
        $actor=$this->actor([Registry::TRAIN,Registry::SWITCH]); $registry=app(Registry::class);
        SupportClassifierState::create(['id'=>1,'statistics'=>['legacy'=>true],'version'=>8]);
        SupportClassifierState::create(['id'=>2,'statistics'=>['dataset'=>true],'version'=>9]);
        $registry->request($actor,'nb_word',0);
        $this->travel(121)->seconds();
        $s=$registry->summary($actor); $this->assertFalse($s['pending']);
        try { $registry->request($actor,'pa_char',$s['revision']); $this->fail('Stale undrained job allowed queue growth'); } catch (ValidationException) {}
        $this->assertSame(1,Queue::connection('database')->size('support-experiment'));
        Queue::connection('database')->pop('support-experiment')->fire();
        $s=$registry->summary($actor); $this->assertSame([],$s['versions']);
        $registry->request($actor,'pa_char',$s['revision']);
        Queue::connection('database')->pop('support-experiment')->delete();
        $migration=require database_path('migrations/2026_12_25_100000_add_support_experiment_permissions.php');
        $migration->down();
        $this->assertNull(SupportClassifierState::find(3));
        $this->assertSame(['legacy'=>true],SupportClassifierState::find(1)->statistics);
        $this->assertSame(['dataset'=>true],SupportClassifierState::find(2)->statistics);
        $migration->up();
        $this->assertSame(2,\Spatie\Permission\Models\Permission::whereIn('name',[Registry::TRAIN,Registry::SWITCH])->count());
        $this->travelBack();
    }

}
