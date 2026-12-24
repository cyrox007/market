<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Session\OperatorCacheSessionHandler;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Throwable;

class AdminSessionRecoveryTest extends TestCase
{
    public function test_guests_cannot_prolong_a_session(): void
    {
        $this->getJson('/office/session-status')->assertUnauthorized();
    }

    public function test_customers_cannot_use_admin_heartbeat(): void
    {
        $this->actingAs(User::factory()->create(), 'web')
            ->getJson('/office/session-status')->assertForbidden();
    }

    public function test_operator_heartbeat_returns_current_token_without_rotating_it(): void
    {
        Role::findOrCreate('manager', 'web');
        $user = User::factory()->create();
        $user->assignRole('manager');
        $this->actingAs($user, 'web')->withSession(['_token' => 'current-token'])
            ->getJson('/office/session-status', ['X-CSRF-TOKEN' => 'current-token'])
            ->assertOk()->assertJsonPath('csrf_token', 'current-token')
            ->assertJsonPath('user_id', (string) $user->id)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSessionHas('_token', 'current-token');
        $this->actingAs($user, 'web')->withSession(['_token' => 'current-token'])
            ->getJson('/office/session-status', ['X-CSRF-TOKEN' => 'old-token'])
            ->assertOk()->assertJsonPath('csrf_token', 'current-token');
    }

    public function test_idle_operator_can_continue_after_two_hours_with_heartbeat(): void
    {
        Role::findOrCreate('manager', 'web');
        $user = User::factory()->create();
        $user->assignRole('manager');
        config(['session.driver' => 'database', 'session.lifetime' => 120]);
        \Illuminate\Support\Facades\Route::middleware('web')->post('/_test/operator-login', function () use ($user) {
            \Illuminate\Support\Facades\Auth::guard('web')->login($user);
            return response()->noContent();
        });
        $login = $this->post('/_test/operator-login')->assertNoContent();
        $this->withCookie(config('session.cookie'), $login->getCookie(config('session.cookie'))->getValue());
        $this->getJson('/office/session-status')->assertOk();
        for ($minute = 0; $minute < 180; $minute += 30) {
            $this->travel(30)->minutes();
            $this->getJson('/office/session-status')->assertOk();
        }
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_contended_write_does_not_run_or_change_session_and_can_be_retried(): void
    {
        config([
            'session.driver' => 'database',
            'session.block_store' => 'array',
            'http_diagnostics.enabled' => true,
            'operator_diagnostics.enabled' => true,
            'operator_diagnostics.until' => date(DATE_ATOM, time() + 300),
        ]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('manager', 'web'));
        Route::middleware('web')->post('/_test/operator-lock-login', static function () use ($user) {
            Auth::guard('web')->login($user);

            return response()->noContent();
        });
        Route::middleware(['web', EnforceCsrfDuringSessionTest::class])->post('/livewire/update', static function () {
            abort_unless(Auth::id() !== null, 401);
            session()->put('tested_write', session()->get('tested_write', 0) + 1);

            return response()->noContent();
        });
        $login = $this->post('/_test/operator-lock-login')->assertNoContent();
        $cookie = $login->getCookie(config('session.cookie'))->getValue();
        $id = session()->getId();
        $table = \Illuminate\Support\Facades\DB::table('sessions')->where('id', $id);
        $stored = $table->first();
        $this->assertNotNull($stored);
        $token = session()->token();

        // Запрос JSON в тестовом клиенте отправляет cookie только явно.
        $this->withCredentials();
        $lock = \Illuminate\Support\Facades\Cache::store('array')->lock('session:'.$id, 10);
        $this->assertTrue($lock->get());
        try {
            $this->withCookie(config('session.cookie'), $cookie)
                ->postJson('/livewire/update', [], ['X-CSRF-TOKEN' => $token])
                ->assertStatus(503)
                ->assertHeader('Retry-After', '1')
                ->assertHeader('X-Request-ID')
                ->assertHeader('X-Operator-Request-ID')
                ->assertCookieMissing(config('session.cookie'));
            $this->assertEquals($stored, $table->first());
        } finally {
            $lock->release();
        }
        $this->withCookie(config('session.cookie'), $cookie)
            ->postJson('/livewire/update', [], ['X-CSRF-TOKEN' => $token])
            ->assertNoContent()
            ->assertSessionHas('_token', $token)
            ->assertSessionHas('tested_write', 1);
        $this->withCookie(config('session.cookie'), $cookie)
            ->postJson('/livewire/update', [], ['X-CSRF-TOKEN' => 'wrong-token'])
            ->assertStatus(419);
    }

    public function test_drafts_are_cleared_only_after_successful_form_save(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user, 'web');
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin_sv'));
        $product = \App\Models\Product\Product::factory()->create();
        \Livewire\Livewire::test(\App\Filament\Resources\Products\Pages\EditProduct::class, ['record' => $product->id])
            ->fillForm(['name' => 'Сохранённый черновик'])->call('saveAndStay')
            ->assertHasNoFormErrors()->assertDispatched('admin-form-saved');
        \Livewire\Livewire::test(\App\Filament\Resources\Products\Pages\EditProduct::class, ['record' => $product->id])
            ->fillForm(['name' => ''])->call('saveAndStay')
            ->assertHasFormErrors(['name'])->assertNotDispatched('admin-form-saved');
    }

    public function test_expired_page_has_clear_russian_instructions(): void
    {
        $html = view('errors.419')->render();
        $this->assertStringContainsString('Сеанс работы завершён', $html);
        $this->assertStringNotContainsString('PAGE EXPIRED', $html);
    }

    public function test_sleeping_operators_have_twelve_hours_but_public_sessions_do_not(): void
    {
        Role::findOrCreate('manager', 'web');
        $operator = User::factory()->create();
        $operator->assignRole('manager');
        $buyer = User::factory()->create();
        config(['session.operator_lifetime' => 720]);
        $db = \Illuminate\Support\Facades\DB::connection();
        $handler = new \App\Session\OperatorDatabaseSessionHandler($db, 'sessions', 120, app());
        foreach (['operator' => $operator, 'buyer' => $buyer] as $id => $user) {
            $db->table('sessions')->insert(['id' => $id, 'user_id' => $user->id,
                'last_activity' => now()->subHours(3)->timestamp, 'payload' => base64_encode('saved-session')]);
        }
        $this->assertSame('saved-session', $handler->read('operator'));
        $this->assertSame('', $handler->read('buyer'));
        $handler->gc(120 * 60);
        $this->assertSame('saved-session', $handler->read('operator'));
        $operator->removeRole('manager');
        $this->assertSame('', $handler->read('operator'));
        $operator->assignRole('manager');
        $this->travel(10)->hours();
        $this->assertSame('', $handler->read('operator'));
    }

    public function test_cache_sessions_keep_operators_for_twelve_hours(): void
    {
        Role::findOrCreate('manager', 'web');
        $operator = User::factory()->create();
        $operator->assignRole('manager');
        $buyer = User::factory()->create();
        config(['session.lifetime' => 120, 'session.operator_lifetime' => 720]);
        $handler = new OperatorCacheSessionHandler(new Repository(new ArrayStore), 120);

        $this->actingAs($operator, 'web');
        $handler->write('operator', 'operator-session');
        $this->actingAs($buyer, 'web');
        $handler->write('buyer', 'buyer-session');
        Auth::guard('web')->forgetUser();
        $handler->write('guest', 'guest-session');

        $this->travel(3)->hours();
        $this->assertSame('operator-session', $handler->read('operator'));
        $this->assertSame('', $handler->read('buyer'));
        $this->assertSame('', $handler->read('guest'));
        $this->travel(10)->hours();
        $this->assertSame('', $handler->read('operator'));
    }

    public function test_redis_sessions_of_operators_live_twelve_hours_after_write_and_touch(): void
    {
        try {
            Redis::connection()->ping();
        } catch (Throwable) {
            $this->markTestSkipped('Redis недоступен');
        }
        Role::findOrCreate('manager', 'web');
        $operator = User::factory()->create();
        $operator->assignRole('manager');
        $buyer = User::factory()->create();
        config([
            'session.driver' => 'redis', 'session.lifetime' => 120, 'session.operator_lifetime' => 720,
            'cache.prefix' => 'test-session-'.Str::random(8).'-',
        ]);
        $store = app('session')->driver()->getHandler()->getCache()->getStore();
        $ttl = fn (string $id) => $store->connection()->ttl($store->getPrefix().$id);
        $ids = [];

        try {
            foreach ([[$operator, 720], [$buyer, 120]] as [$user, $minutes]) {
                Route::middleware('web')->post('/_test/login/'.$user->id, function () use ($user) {
                    Auth::guard('web')->login($user);

                    return response()->noContent();
                });
                $id = $ids[] = $this->post('/_test/login/'.$user->id)->assertNoContent()
                    ->getCookie(config('session.cookie'))->getValue();
                $this->assertEqualsWithDelta($minutes * 60, $ttl($id), 5);

                $store->connection()->expire($store->getPrefix().$id, 60);
                $this->withCredentials()->withCookie(config('session.cookie'), $id)->getJson('/office/session-status');
                $this->assertEqualsWithDelta($minutes * 60, $ttl($id), 5);
                Auth::guard('web')->forgetUser();
            }
        } finally {
            foreach ($ids as $id) {
                $store->forget($id);
            }
        }
    }

    public function test_email_change_logs_operator_out_of_admin(): void
    {
        Role::findOrCreate('manager', 'web');
        $operator = User::factory()->create();
        $operator->assignRole('manager');
        $this->actingAs($operator, 'web')->withSession(['auth_email_version' => 0]);
        $this->getJson('/office/session-status')->assertOk();

        $operator->update(['email' => 'changed-'.$operator->email]);

        $this->get('/office')->assertRedirect('/office/login');
        $this->assertGuest('web');
        $this->actingAs($operator->fresh(), 'web')->withSession(['auth_email_version' => 0]);
        $this->getJson('/office/session-status')->assertUnauthorized();
    }

    public function test_workspace_script_and_per_user_encryption_config_render(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'web');
        $html = view('filament.session-recovery')->render();
        $this->assertStringContainsString('adminWorkspaceConfig', $html);
        $this->assertStringContainsString('/js/admin-workspace.js', $html);
        $this->assertStringNotContainsString((string) config('app.key'), $html);
    }
}


/** Laravel обычно пропускает CSRF в feature-тестах; здесь проверяем настоящий контракт. */
final class EnforceCsrfDuringSessionTest extends \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
