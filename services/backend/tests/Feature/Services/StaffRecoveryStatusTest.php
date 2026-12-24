<?php

namespace Tests\Feature\Services;

use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationOperationsAccess;
use App\Services\StaffNotifications\StaffNotificationRecoveryStatus;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StaffRecoveryStatusTest extends TestCase
{
    private const KEY = 'staff-notifications:last-recovery';
    protected function setUp(): void
    {
        parent::setUp();
        config(['activity_audit.enabled' => true, 'cache.default' => 'array', 'queue.default' => 'database', 'staff_notifications.recovery_enabled' => true]);
        Cache::forget(self::KEY);
        Queue::fake();
    }
    private function operator(): User
    {
        return User::factory()->create()->assignRole(Role::findOrCreate('viewer', 'web'))
            ->givePermissionTo(Permission::findByName(StaffNotificationOperationsAccess::RECOVER, 'web'));
    }
    private function pending(): StaffNotificationDelivery
    {
        $recipient = User::factory()->create();
        $event = StaffNotificationEvent::create([
            'event_key' => 'order.created:recovery-'.Str::uuid(), 'type' => 'order.created',
            'payload' => ['order_id' => 999999, 'private' => 'N06R_PRIVATE_CANARY'],
            'available_at' => now(), 'processed_at' => now(),
        ]);
        $notification = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $notification, 'type' => 'order.created', 'notifiable_type' => $recipient->getMorphClass(), 'notifiable_id' => $recipient->id,
            'staff_event_id' => $event->id, 'data' => json_encode(['title' => 'Тест'], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]);
        return StaffNotificationDelivery::create(['notification_id' => $notification, 'channel' => 'fixture', 'attempts' => 0, 'available_at' => now()]);
    }
    private function latest(): array
    {
        $latest = app(StaffNotificationRecoveryStatus::class)->latest();
        $this->assertIsArray($latest);
        return $latest;
    }
    private function audit(User $operator): object
    {
        $row = DB::table('activity_audit_events')->where('actor_id', $operator->id)->where('event_type', 'staff_notifications.recover_completed')->latest('id')->first();
        $this->assertNotNull($row);
        return $row;
    }
    public function test_manual_completed_and_scheduled_empty_recovery_report_correct_exit_snapshot_and_audit(): void
    {
        $operator = $this->operator();
        $delivery = $this->pending();
        $this->artisan('staff-notifications:recover', ['--actor' => $operator->id])->assertSuccessful();
        $latest = $this->latest();
        $this->assertSame('completed', $latest['result']);
        $this->assertSame(0, $latest['events_selected']);
        $this->assertSame(1, $latest['deliveries_selected']);
        $this->assertSame(1, $latest['dispatch_initiated']);
        $this->assertSame(0, $latest['dispatch_errors']);
        $this->assertSame(1, $latest['deliveries']);
        $this->assertNull($delivery->fresh()->sent_at);
        $audit = $this->audit($operator);
        $this->assertSame('success', $audit->result);
        $details = json_decode($audit->details, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('completed', $details['status']);
        $this->assertSame(1, $details['dispatch_initiated']);
        $this->assertSame(0, $details['dispatch_errors']);
        $this->assertStringNotContainsString('N06R_PRIVATE_CANARY', $audit->details);
        $delivery->update(['sent_at' => now()]);
        config(['queue.default' => 'sync']);
        $this->artisan('staff-notifications:recover', ['--scheduled' => true])->assertSuccessful();
        $empty = $this->latest();
        $this->assertSame('completed', $empty['result']);
        foreach (['events_selected', 'deliveries_selected', 'dispatch_initiated', 'dispatch_errors', 'skipped', 'quarantined', 'deferred'] as $key) {
            $this->assertSame(0, $empty[$key], $key);
        }
        $this->assertNull($empty['reason_code']);
        $this->assertSame(1, DB::table('activity_audit_events')->where('actor_id', $operator->id)->where('event_type', 'staff_notifications.recover_completed')->count());
    }
    public function test_partial_manual_and_scheduled_results_fail_exit_code_and_preserve_unstarted_delivery(): void
    {
        $operator = $this->operator();
        $delivery = $this->pending();
        config(['queue.default' => 'sync']);
        $this->artisan('staff-notifications:recover', ['--actor' => $operator->id])->expectsOutputToContain('Частично выполнено')->assertExitCode(1);
        $snapshot = $this->latest();
        $this->assertSame('partial', $snapshot['result']);
        $this->assertSame('queue_driver_unavailable', $snapshot['reason_code']);
        $this->assertSame(1, $snapshot['deliveries_selected']);
        $this->assertSame(0, $snapshot['dispatch_initiated']);
        $this->assertSame(0, $snapshot['dispatch_errors']);
        $this->assertSame(1, $snapshot['deferred']);
        $audit = $this->audit($operator);
        $this->assertSame('error', $audit->result);
        $details = json_decode($audit->details, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('partial', $details['status']);
        $this->assertSame('queue_driver_unavailable', $details['reason_code']);
        $this->assertSame(1, $details['deliveries_selected']);
        $this->assertSame(0, $details['dispatch_initiated']);
        $this->assertStringNotContainsString('N06R_PRIVATE_CANARY', $audit->details);
        $entry = \App\Models\ActivityAuditEvent::findOrFail($audit->id);
        $this->assertSame('Частично выполнено · Инициировано постановок: 0', \App\Filament\Resources\ActivityAudit\ActivityAuditPresentation::summary($entry));
        $presentation = \App\Filament\Resources\ActivityAudit\ActivityAuditPresentation::details($entry);
        $this->assertSame('Асинхронный драйвер недоступен', $presentation['Причина']);
        $this->assertSame('1', $presentation['Отложено без постановки']);
        $this->artisan('staff-notifications:recover', ['--scheduled' => true])->assertExitCode(1);
        $this->assertSame('partial', $this->latest()['result']);
        $this->assertSame(1, DB::table('activity_audit_events')->where('actor_id', $operator->id)->where('event_type', 'staff_notifications.recover_completed')->count());
        $fresh = $delivery->fresh();
        $this->assertSame(0, (int) $fresh->attempts);
        $this->assertNull($fresh->sent_at);
        $this->assertNull($fresh->skipped_at);
        $this->assertNull($fresh->failed_at);
    }
    public function test_critical_query_exception_reports_error_snapshot_without_false_counts_or_sensitive_exception(): void
    {
        $operator = $this->operator();
        $fired = false;
        DB::listen(static function (QueryExecuted $query) use (&$fired): void {
            if (! $fired && str_contains(strtolower($query->sql), 'staff_notification_events')) {
                $fired = true;
                throw new RuntimeException('N06R_PRIVATE_EXCEPTION_CANARY');
            }
        });
        $this->artisan('staff-notifications:recover', ['--actor' => $operator->id])->assertExitCode(1);
        $this->assertTrue($fired);
        $latest = $this->latest();
        $this->assertSame('error', $latest['result']);
        foreach (['events_selected', 'deliveries_selected', 'dispatch_initiated', 'dispatch_errors', 'skipped', 'quarantined', 'deferred'] as $key) {
            $this->assertNull($latest[$key], $key);
        }
        $audit = $this->audit($operator);
        $this->assertSame('error', $audit->result);
        $this->assertSame('error', json_decode($audit->details, true, flags: JSON_THROW_ON_ERROR)['status']);
        $this->assertStringNotContainsString('N06R_PRIVATE_EXCEPTION_CANARY', json_encode([$latest, $audit], JSON_THROW_ON_ERROR));
    }
    public function test_legacy_snapshot_is_unknown_without_inventing_new_counts(): void
    {
        Cache::put(self::KEY, ['finished_at' => '2026-12-22T01:00:00Z', 'result' => 'completed', 'events' => 3, 'deliveries' => 4], now()->addDay());
        $latest = $this->latest();
        $this->assertSame('unknown', $latest['result']);
        $this->assertSame('2026-12-22T01:00:00Z', $latest['finished_at']);
        $this->assertSame(3, $latest['events']);
        $this->assertSame(4, $latest['deliveries']);
        foreach (['events_selected', 'deliveries_selected', 'dispatch_initiated', 'dispatch_errors', 'skipped', 'quarantined', 'deferred'] as $key) {
            $this->assertNull($latest[$key], $key);
        }
    }
}
