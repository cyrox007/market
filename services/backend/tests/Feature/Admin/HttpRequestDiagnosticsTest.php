<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\TraceHttpRequests;
use App\Models\User;
use App\Services\Diagnostics\HttpRequestTrace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Mockery;
use Psr\Log\LoggerInterface;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class HttpRequestDiagnosticsTest extends TestCase
{
    private array $entries = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['http_diagnostics.enabled' => true, 'http_diagnostics.slow_sql_ms' => 0]);
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->andReturnUsing(function ($message, $context): void {
            $this->entries[] = [$message, $context];
        });
        Log::shouldReceive('channel')->with('http_diagnostics')->andReturn($logger);
    }

    public function test_request_logs_route_sql_http_and_correlation_without_values(): void
    {
        Http::fake(['example.test/*' => Http::response([], 200)]);
        Route::get('/api/diagnostic-test/{id}', function () {
            DB::select('select ? as value', ['private-binding']);
            Http::get('https://example.test/secret-path?token=private-token');

            return response()->json(['ok' => true]);
        })->name('diagnostic.test');
        $id = (string) Str::uuid();
        $response = $this->withHeader('X-Operator-Client-Request-ID', $id)->get('/api/diagnostic-test/123?secret=private-query');
        $response->assertOk()->assertHeader('X-Request-ID');
        $entries = collect($this->entries);
        $started = $entries->firstWhere('0', 'request_started')[1];
        $finished = $entries->firstWhere('0', 'request_finished')[1];
        $this->assertSame($id, $started['client_request_id']);
        $this->assertSame($response->headers->get('X-Request-ID'), $finished['request_id']);
        $this->assertSame('api/diagnostic-test/{id}', $finished['route']);
        $this->assertGreaterThanOrEqual(1, $finished['sql_count']);
        $this->assertNotNull($entries->firstWhere('0', 'slow_sql'));
        $this->assertSame('example.test', $entries->firstWhere('0', 'external_http_started')[1]['host']);
        $this->assertSame(200, $entries->firstWhere('0', 'external_http_finished')[1]['status']);
        $json = json_encode($this->entries);
        foreach (['private-binding', 'private-query', 'private-token', 'secret-path'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_unfinished_livewire_request_has_safe_component_and_pending_query(): void
    {
        $request = Request::create('/livewire/update', 'POST', ['components' => [[
            'snapshot' => json_encode(['memo' => ['name' => 'app.filament.resources.products.pages.list-products'], 'data' => ['secret' => 'private-snapshot']]),
            'calls' => [['method' => 'callMountedAction', 'params' => ['private-params']]],
            'updates' => ['tableSearch' => 'private-search'],
        ]]]);
        $trace = new HttpRequestTrace($request);
        $trace->queryStarted("select * from products where name = 'private-sql'");
        $trace->shutdown();
        $entries = collect($this->entries);
        $aborted = $entries->firstWhere('0', 'request_aborted')[1];
        $this->assertSame('sql', $aborted['stage']);
        $this->assertSame(['products'], $aborted['pending_query']['tables']);
        $this->assertSame(['callMountedAction'], $aborted['livewire'][0]['calls']);
        $this->assertStringNotContainsString('private-', json_encode($this->entries));
        $this->assertNull($entries->firstWhere('0', 'request_finished'));
    }

    public function test_browser_reports_gateway_timeout_without_response_id(): void
    {
        config(['operator_diagnostics.enabled' => false]);
        $user = User::factory()->create()->assignRole(Role::findOrCreate('manager', 'web'));
        $id = (string) Str::uuid();
        $this->actingAs($user, 'web')->postJson('/office/operator-diagnostics', ['events' => [[
            'id' => (string) Str::uuid(), 'event' => 'mutation_http', 'time' => 1793100000000,
            'status' => 504, 'duration_ms' => 60000, 'client_request_id' => $id,
            'request_id' => null, 'components' => [['component' => 'app.filament.resources.products.pages.list-products', 'calls' => ['save']]], 'payload' => 'private-payload',
        ]]])->assertNoContent();
        $event = collect($this->entries)->firstWhere('0', 'operator_browser')[1];
        $this->assertSame(504, $event['status']);
        $this->assertSame($id, $event['client_request_id']);
        $this->assertSame(['save'], $event['components'][0]['calls']);
        $this->assertStringNotContainsString('private-payload', json_encode($this->entries));
    }
}
