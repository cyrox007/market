<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\StaffNotificationDiagnostics;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\ActivityAudit\ActivityAuditPresentation;
use App\Filament\Resources\ActivityAudit\ActivityAuditResource;
use App\Models\ActivityAuditEvent;
use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationOperationsAccess;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StaffNotificationDiagnosticsTest extends TestCase
{
    private const PAGE = '/office/staff-notification-diagnostics';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // PHP feature tests run before actual browser asset build.
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
    }

    private function staff(array $permissions = [], string $role = 'viewer'): User
    {
        $user = User::factory()->create()->assignRole(Role::findOrCreate($role, 'web'));
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findByName($permission, 'web'));
        }

        return $user;
    }

    private function delivery(User $recipient, bool $uncertain = false): StaffNotificationDelivery
    {
        $event = StaffNotificationEvent::create([
            'event_key' => 'order.created:diag-'.Str::uuid(), 'type' => 'order.created',
            'payload' => ['order_id' => 999999, 'contact_email' => 'private-n06-canary@example.test', 'token' => 'private-n06-secret'],
            'available_at' => now(), 'processed_at' => now(),
        ]);
        $notification = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $notification, 'type' => 'order.created',
            'notifiable_type' => $recipient->getMorphClass(), 'notifiable_id' => $recipient->id,
            'staff_event_id' => $event->id,
            'data' => json_encode(['title' => 'private-n06-title', 'body' => 'private-n06-body'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return StaffNotificationDelivery::create([
            'notification_id' => $notification, 'channel' => 'mail', 'attempts' => 1,
            'available_at' => now(),
            'sent_at' => $uncertain ? null : now(),
            'failed_at' => $uncertain ? now() : null,
            'uncertain_at' => $uncertain ? now() : null,
        ]);
    }

    public function test_explicit_diagnostic_permission_not_order_or_recovery_grant_controls_route(): void
    {
        $this->get(self::PAGE)->assertRedirect('/office/login');
        $buyer = User::factory()->create();
        $buyer->givePermissionTo(Permission::findByName(StaffNotificationOperationsAccess::DIAGNOSE, 'web'));
        $this->actingAs($buyer, 'web')->get(self::PAGE)->assertForbidden();

        $manager = $this->staff([], 'manager');
        foreach (['viewAny orders', 'view orders', 'update orders'] as $name) {
            $manager->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($manager, 'web')->get(self::PAGE)->assertForbidden();
        $recoveryOnly = $this->staff([StaffNotificationOperationsAccess::RECOVER, StaffNotificationOperationsAccess::QUARANTINE]);
        $this->actingAs($recoveryOnly, 'web')->get(self::PAGE)->assertForbidden();

        $operator = $this->staff([StaffNotificationOperationsAccess::DIAGNOSE]);
        $this->assertFalse($operator->can('view orders'));
        $this->assertFalse(app(StaffNotificationOperationsAccess::class)->canRecover($operator));
        $this->assertFalse(app(StaffNotificationOperationsAccess::class)->canViewQuarantine($operator));
        $this->actingAs($operator, 'web')->get(self::PAGE)->assertOk()
            ->assertSee('Эксплуатация служебных уведомлений')->assertSee('Данные отражают сохранённые события');
        $this->actingAs($operator, 'web')->get(OrderResource::getUrl('index', panel: 'admin_sv'))->assertForbidden();
    }

    public function test_diagnostics_safe_rows_filters_details_and_quarantine_permission(): void
    {
        $operator = $this->staff([StaffNotificationOperationsAccess::DIAGNOSE]);
        $recipient = User::factory()->create();
        $sent = $this->delivery($recipient);
        $uncertain = $this->delivery($recipient, true);
        $eventId = (int) DB::table('notifications')->where('id', $sent->notification_id)->value('staff_event_id');
        $this->actingAs($operator, 'web');
        $page = Livewire::test(StaffNotificationDiagnostics::class)
            ->assertSee('staff-diagnostics-deliveries-row-'.$sent->id)
            ->assertDontSee('staff-diagnostics-deliveries-row-'.$uncertain->id)
            ->assertDontSee('private-n06-canary')
            ->assertDontSee('private-n06-secret')
            ->assertDontSee('private-n06-title')
            ->assertDontSee('private-n06-body');
        $page->set('draft.event_id', (string) $eventId)->call('applyFilters')->assertSuccessful()
            ->assertSee('staff-diagnostics-events-row-'.$eventId)
            ->assertSee('staff-diagnostics-deliveries-row-'.$sent->id)
            ->call('showDelivery', $sent->id)->assertSuccessful()
            ->assertSee('staff-diagnostics-detail')->assertSee('ID уведомления')
            ->assertDontSee('private-n06');
        $page->call('closeDetail')->assertSuccessful()->assertDontSee('staff-diagnostics-detail');
        Livewire::test(StaffNotificationDiagnostics::class)->call('showDelivery', $uncertain->id)->assertStatus(404);
        Livewire::test(StaffNotificationDiagnostics::class)->call('showDelivery', ['id' => $sent->id])->assertStatus(422);

        $operator->givePermissionTo(StaffNotificationOperationsAccess::QUARANTINE);
        $this->actingAs($operator->fresh(), 'web');
        $withQuarantine = Livewire::test(StaffNotificationDiagnostics::class)
            ->assertSee('staff-diagnostics-deliveries-row-'.$uncertain->id)
            ->call('showDelivery', $uncertain->id)->assertSuccessful()
            ->assertSee('staff-diagnostics-detail')->assertDontSee('private-n06');
        $operator->revokePermissionTo(StaffNotificationOperationsAccess::QUARANTINE);
        $this->actingAs($operator->fresh(), 'web');
        $withQuarantine->call('$refresh')->assertSuccessful()
            ->assertDontSee('staff-diagnostics-detail')
            ->assertDontSee('staff-diagnostics-deliveries-row-'.$uncertain->id);
        $operator->revokePermissionTo(StaffNotificationOperationsAccess::DIAGNOSE);
        $this->actingAs($operator->fresh(), 'web');
        $withQuarantine->call('$refresh')->assertStatus(403);
        $this->assertSame(1, (int) $sent->fresh()->attempts);
        $this->assertNotNull($uncertain->fresh()->uncertain_at);
    }

    public function test_customer_deliveries_are_visible_on_same_page_with_existing_quarantine_and_no_pii(): void
    {
        $operator = $this->staff([StaffNotificationOperationsAccess::DIAGNOSE]);
        $buyer = User::factory()->create(['email'=>'private-buyer@example.test']);
        $make = function (string $type, string $state, array $extra = []) use ($buyer) {
            $event = \App\Models\CustomerNotificationEvent::create(['event_key'=>'synthetic:'.Str::uuid(), 'type'=>$type,
                'owner_id'=>$buyer->id, 'title'=>'private-customer-title', 'body'=>'private-customer-body', 'occurred_at'=>now()]);
            return \App\Models\CustomerNotificationDelivery::create($extra + ['event_id'=>$event->id, 'channel'=>'mail',
                'state'=>$state, 'available_at'=>now(), 'contact_digest'=>'private-customer-contact', 'reason'=>'private-unknown-code']);
        };
        $pending = $make('order.created', 'pending');
        $failed = $make('order.cancelled', 'failed', ['reason'=>'prepare_error']);
        $uncertain = $make('order.created', 'uncertain', ['reason'=>'transport_outcome_unknown']);
        $expired = $make('order.cancelled', 'processing', ['lease_until'=>now()->subMinute(), 'attempt_started_at'=>now()->subMinutes(2), 'lease_token'=>(string)Str::uuid()]);
        $sent = $make('order.created', 'sent', ['sent_at'=>now()]);
        $skipped = $make('order.preparing', 'skipped', ['reason'=>'recipient_changed']);
        $service = app(\App\Services\StaffNotifications\StaffNotificationDiagnostics::class);
        $summary = $service->customerDeliverySummary();
        $this->assertSame(4, $summary['mandatory_attention']);
        $this->assertSame(2, $summary['uncertain']);
        $this->assertSame(1, $summary['failed']);
        $this->assertSame(1, $summary['sent']);
        $this->assertSame(3, $service->customerDeliveries('attention')->total());
        $this->assertSame(5, $service->customerDeliveries('attention', includeQuarantine:true)->total());
        $this->actingAs($operator, 'web');
        $page = Livewire::test(StaffNotificationDiagnostics::class)
            ->assertSee('Покупательские доставки')->assertSee('customer-diagnostics-count-mandatory_attention')
            ->assertSee('customer-diagnostics-row-'.$pending->id)->assertSee('customer-diagnostics-row-'.$failed->id)
            ->assertSee('customer-diagnostics-row-'.$skipped->id)->assertDontSee('customer-diagnostics-row-'.$uncertain->id)
            ->assertDontSee('customer-diagnostics-row-'.$expired->id)->assertDontSee('customer-diagnostics-row-'.$sent->id)
            ->assertDontSee('private-customer')->assertDontSee('private-buyer')->assertDontSee('private-unknown-code');
        $page->call('setCustomerState','all')->assertSuccessful()->assertSee('customer-diagnostics-row-'.$sent->id);
        $page->call('setCustomerState','uncertain')->assertSuccessful()->assertDontSee('customer-diagnostics-row-'.$uncertain->id);
        $operator->givePermissionTo(StaffNotificationOperationsAccess::QUARANTINE);
        $this->actingAs($operator->fresh(), 'web');
        $page->call('$refresh')->assertSuccessful()->assertSee('customer-diagnostics-row-'.$uncertain->id)->assertSee('customer-diagnostics-row-'.$expired->id)->assertDontSee('private-customer');
        $operator->revokePermissionTo(StaffNotificationOperationsAccess::QUARANTINE);
        $this->actingAs($operator->fresh(), 'web');
        $page->call('$refresh')->assertSuccessful()->assertDontSee('customer-diagnostics-row-'.$uncertain->id)->assertDontSee('customer-diagnostics-row-'.$expired->id);
        $operator->revokePermissionTo(StaffNotificationOperationsAccess::DIAGNOSE);
        $this->actingAs($operator->fresh(), 'web');
        $page->call('$refresh')->assertStatus(403);
        $this->assertSame('uncertain', $uncertain->fresh()->state);
        $this->assertSame('processing', $expired->fresh()->state);
    }

    public function test_default_roles_are_not_granted_diagnostics_and_delegated_grants_survive_reseed(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        foreach (['admin', 'manager', 'editor', 'viewer'] as $name) {
            $role = Role::findByName($name, 'web');
            foreach (StaffNotificationOperationsAccess::PERMISSIONS as $permission) {
                $this->assertFalse($role->hasPermissionTo($permission));
            }
            $role->givePermissionTo(StaffNotificationOperationsAccess::DIAGNOSE);
        }
        $this->seed(RolesAndPermissionsSeeder::class);
        foreach (['admin', 'manager', 'editor', 'viewer'] as $name) {
            $role = Role::findByName($name, 'web');
            $this->assertTrue($role->hasPermissionTo(StaffNotificationOperationsAccess::DIAGNOSE));
            $this->assertFalse($role->hasPermissionTo(StaffNotificationOperationsAccess::RECOVER));
            $this->assertFalse($role->hasPermissionTo(StaffNotificationOperationsAccess::QUARANTINE));
        }
    }

    public function test_operations_are_presented_in_existing_audit_without_object_links(): void
    {
        $actor = $this->staff([], 'super_admin');
        config(['activity_audit.enabled' => true]);
        $audit = app(\App\Services\Audit\ActivityAudit::class);
        $audit->record('admin', 'staff_notifications.reopen_delivery', 'staff_notification_delivery', 135,
            details: ['confirmed_not_sent' => true, 'worker_stopped' => true, 'previous_reason_code' => 'transport_uncertain'],
            context: $audit->context($actor));
        $record = ActivityAuditEvent::query()->where('event_type', 'staff_notifications.reopen_delivery')->where('subject_id', 135)->sole();
        $this->actingAs($actor, 'web')->get(ActivityAuditResource::getUrl('index', panel: 'admin_sv'))
            ->assertOk()->assertSee('Вернули служебную доставку в обработку')->assertSee('Служебная доставка #135');
        $this->assertSame([
            'Подтверждено отсутствие принятия' => 'Да',
            'Воркер остановлен' => 'Да',
            'Предыдущая причина' => 'transport_uncertain',
        ], ActivityAuditPresentation::details($record));
    }


    public function test_summary_and_all_filters_use_only_safe_persisted_diagnostic_facts(): void
    {
        $recipient = User::factory()->create();
        $rows = [];
        foreach (['pending', 'deferred', 'active_lease', 'expired_lease', 'failed', 'skipped', 'sent', 'uncertain'] as $state) {
            $delivery = $this->delivery($recipient);
            $delivery->update([
                'sent_at' => $state === 'sent' ? now() : null,
                'skipped_at' => $state === 'skipped' ? now() : null,
                'failed_at' => in_array($state, ['failed', 'uncertain'], true) ? now() : null,
                'uncertain_at' => $state === 'uncertain' ? now() : null,
                'lease_until' => $state === 'active_lease' ? now()->addMinute() : ($state === 'expired_lease' ? now()->subMinute() : null),
                'available_at' => $state === 'deferred' ? now()->addMinute() : now(),
                'attempts' => $state === 'failed' ? 5 : 1,
                'reason_code' => $state === 'failed' ? 'transport_retryable' : null,
                'reason_at' => $state === 'failed' ? now() : null,
            ]);
            $rows[$state] = $delivery;
        }
        $events = StaffNotificationEvent::query()->orderBy('id')->get();
        $events[0]->update(['processed_at' => null]);
        $events[1]->update(['processed_at' => null, 'available_at' => now()->addMinute()]);
        $events[2]->update(['processed_at' => null, 'failed_at' => now(), 'attempts' => 5, 'reason_code' => 'event_processing_failed', 'reason_at' => now()]);
        $service = app(\App\Services\StaffNotifications\StaffNotificationDiagnostics::class);
        $summary = $service->summary();
        foreach (['pending', 'deferred', 'active_lease', 'expired_lease', 'failed', 'skipped', 'sent', 'uncertain', 'exhausted', 'sent_24h'] as $key) {
            self::assertSame(1, $summary['deliveries_'.$key], $key);
        }
        self::assertSame(1, $summary['events_pending']);
        self::assertSame(1, $summary['events_deferred']);
        self::assertSame(1, $summary['events_failed']);
        self::assertSame(5, $summary['events_processed']);
        self::assertNotNull($summary['oldest_pending_seconds']);
        $failed = $rows['failed'];
        $eventId = (int) DB::table('notifications')->where('id', $failed->notification_id)->value('staff_event_id');
        $filters = ['from' => now()->toDateString(), 'to' => now()->toDateString(), 'type' => 'order.created',
            'channel' => 'mail', 'status' => 'exhausted', 'reason' => 'transport_retryable',
            'event_id' => $eventId, 'delivery_id' => $failed->id];
        $found = $service->deliveries($filters)->items();
        self::assertCount(1, $found);
        self::assertSame($failed->id, $found[0]['id']);
        self::assertSame('transport_retryable', $found[0]['reason']);
        self::assertSame(0, $service->deliveries(array_replace($filters, ['channel' => 'fixture']))->total());
        self::assertSame(1, $service->events(['channel' => 'mail', 'delivery_id' => $failed->id, 'event_id' => $eventId])->total());
        self::assertSame(0, $service->events(['delivery_id' => $rows['uncertain']->id])->total());
        self::assertSame(1, $service->events(['delivery_id' => $rows['uncertain']->id], 25, 1, true)->total());
        $detail = $service->deliveryDetail($failed->id);
        self::assertSame($failed->notification_id, $detail['notification_id']);
        self::assertArrayNotHasKey('lease_token', $detail);
        self::assertArrayNotHasKey('notifiable_id', $detail);
        self::assertStringNotContainsString('private-n06', json_encode($service->eventDetail($eventId)));
        $config = $service->configuration();
        self::assertSame('UNKNOWN', $config['worker_state']);
        self::assertSame('UNKNOWN', $config['scheduler_state']);
        self::assertSame(60, $config['delivery_timeout']);
        self::assertSame(90, $config['lease_seconds']);
        self::assertSame(5, $config['attempt_limit']);
    }

    public function test_recovery_snapshot_displays_partial_error_completed_and_legacy_unknown_without_false_counts(): void
    {
        config(['cache.default' => 'array']);
        $operator = $this->staff([StaffNotificationOperationsAccess::DIAGNOSE]);
        $this->actingAs($operator, 'web');
        $service = app(\App\Services\StaffNotifications\StaffNotificationRecoveryStatus::class);
        $counts = ['events' => 2, 'deliveries' => 3, 'events_selected' => 2, 'deliveries_selected' => 8,
            'dispatch_initiated' => 4, 'dispatch_errors' => 1, 'skipped' => 1, 'quarantined' => 1,
            'deferred' => 2, 'reason_code' => 'queue_dispatch_failed'];
        $service->record('partial', $counts);
        $page = Livewire::test(StaffNotificationDiagnostics::class)
            ->assertSee('Частично выполнено')->assertSee('Необработанные доставки сохранены')
            ->assertSee('Инициированные постановки не гарантируют создание новых заданий');
        $html = $page->html();
        foreach (['dispatch_initiated' => '4', 'dispatch_errors' => '1', 'deliveries_selected' => '8'] as $key => $value) {
            $this->assertMatchesRegularExpression('/data-testid="staff-diagnostics-recovery-'.$key.'">\s*'.$value.'\s*</', $html);
        }
        $this->assertStringNotContainsString('Фактически поставлено', $html);
        $service->record('completed', array_replace($counts, ['dispatch_errors' => 0, 'reason_code' => null]));
        Livewire::test(StaffNotificationDiagnostics::class)->assertSee('Штатно завершён');
        $service->record('error');
        Livewire::test(StaffNotificationDiagnostics::class)->assertSee('Ошибка цикла')
            ->assertSeeHtml('data-testid="staff-diagnostics-recovery-dispatch_initiated">Неизвестно');
        \Illuminate\Support\Facades\Cache::put('staff-notifications:last-recovery', [
            'finished_at' => '2026-12-22T01:00:00Z', 'result' => 'completed', 'events' => 3, 'deliveries' => 4,
        ], now()->addDay());
        Livewire::test(StaffNotificationDiagnostics::class)->assertSee('Нет достоверных данных')
            ->assertSeeHtml('data-testid="staff-diagnostics-recovery-dispatch_initiated">Неизвестно')
            ->assertSee('Старый формат: инициировано постановок без зафиксированного исключения');
        \Illuminate\Support\Facades\Cache::forget('staff-notifications:last-recovery');
        Livewire::test(StaffNotificationDiagnostics::class)->assertSee('Нет достоверных данных');
    }

    public function test_optimized_delivery_pagination_preserves_count_scope_event_type_and_legacy_exclusion(): void
    {
        $recipient = User::factory()->create();
        $rows = [];
        for ($n = 0; $n < 7; $n++) {
            $delivery = $this->delivery($recipient, $n === 5);
            $eventId = (int) DB::table('notifications')->where('id', $delivery->notification_id)->value('staff_event_id');
            DB::table('staff_notification_events')->where('id', $eventId)
                ->update(['type' => $n < 5 ? 'n06.major' : 'n06.minor']);
            // Истинный тип — у связанного события, не у копии уведомления.
            DB::table('notifications')->where('id', $delivery->notification_id)->update(['type' => 'n06.mismatch']);
            $rows[] = $delivery;
        }
        $second = StaffNotificationDelivery::create([
            'notification_id' => $rows[0]->notification_id, 'channel' => 'fixture', 'attempts' => 1,
            'available_at' => now(), 'sent_at' => now(),
        ]);
        $legacy = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $legacy, 'type' => 'n06.major', 'notifiable_type' => $recipient->getMorphClass(),
            'notifiable_id' => $recipient->id, 'staff_event_id' => null, 'data' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $legacyDelivery = StaffNotificationDelivery::create([
            'notification_id' => $legacy, 'channel' => 'mail', 'attempts' => 0,
            'available_at' => now(), 'sent_at' => now(),
        ]);
        $service = app(\App\Services\StaffNotifications\StaffNotificationDiagnostics::class);

        $read = static function (array $filters, int $page, bool $quarantine) use ($service): array {
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $result = $service->deliveries($filters, 2, $page, $quarantine);
                $sql = count(DB::getQueryLog());
                return [$result->total(), array_column($result->items(), 'id'), $sql];
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        };
        // Новый ID legacy больше всех, но не попадает ни в total, ни в OFFSET.
        self::assertSame([8, [$second->id, $rows[6]->id], 2], $read([], 1, true));
        self::assertSame([8, [$rows[5]->id, $rows[4]->id], 2], $read([], 2, true));
        self::assertSame([8, [$rows[1]->id, $rows[0]->id], 2], $read([], 4, true));
        self::assertSame([8, [], 1], $read([], 5, true));
        self::assertSame([7, [$rows[4]->id, $rows[3]->id], 2], $read([], 2, false));
        // На MySQL проверяются обе ветви широкого type count: дополнение
        // и положительный count, в том числе без разрешения на карантин.
        self::assertSame([6, [$second->id, $rows[4]->id], 2], $read(['type' => 'n06.major'], 1, true));
        self::assertSame([2, [$rows[6]->id, $rows[5]->id], 2], $read(['type' => 'n06.minor'], 1, true));
        self::assertSame([1, [$rows[6]->id], 2], $read(['type' => 'n06.minor'], 1, false));
        self::assertSame([0, [], 1], $read(['type' => 'n06.mismatch'], 1, true));
        self::assertSame([0, [], 1], $read(['delivery_id' => $legacyDelivery->id], 1, true));
        self::assertSame([1, [$second->id], 2], $read(['channel' => 'fixture', 'status' => 'sent'], 1, true));
        self::assertSame([1, [$second->id], 2], $read(['type' => 'n06.major', 'channel' => 'fixture'], 1, false));
        $eventId = (int) DB::table('notifications')->where('id', $rows[0]->notification_id)->value('staff_event_id');
        self::assertSame([2, [$second->id, $rows[0]->id], 2], $read(['event_id' => $eventId], 1, true));
        self::assertNull($service->deliveryDetail($legacyDelivery->id, true));
        // Поддерживаемая схема исключает dangling non-null FK каскадным удалением.
        DB::table('staff_notification_events')->where('id', $eventId)->delete();
        $this->assertDatabaseMissing('notifications', ['id' => $rows[0]->notification_id]);
        $this->assertDatabaseMissing('staff_notification_deliveries', ['id' => $second->id]);
        self::assertSame([6, [$rows[6]->id, $rows[5]->id], 2], $read([], 1, true));
    }

    public function test_ordinary_order_list_never_queries_diagnostics_storage(): void
    {
        $staff = $this->staff([StaffNotificationOperationsAccess::DIAGNOSE]);
        $staff->givePermissionTo(Permission::findOrCreate('viewAny orders', 'web'));
        $staff->givePermissionTo(Permission::findOrCreate('view orders', 'web'));
        $this->actingAs($staff, 'web');
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->get(OrderResource::getUrl('index', panel: 'admin_sv'))->assertOk()
                ->assertDontSee('staff-diagnostics-count');
            $reads = array_filter(DB::getQueryLog(), static fn (array $query): bool =>
                str_contains(strtolower($query['query']), 'staff_notification_deliveries')
                || str_contains(strtolower($query['query']), 'staff_notification_events'));
            $this->assertSame([], array_values($reads), 'Обычная страница не загружает эксплуатационную диагностику.');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
