<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\StaffNotificationPreferences;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\StaffNotificationPreference;
use App\Models\User;
use App\Services\StaffNotifications\ConfiguresStaffNotificationPreferences;
use App\Services\StaffNotifications\DeliveryChannel;
use App\Services\StaffNotifications\DescribesStaffNotificationChannel;
use App\Services\StaffNotifications\EventType;
use App\Services\StaffNotifications\NewOrderEvent;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StaffNotificationPreferencesTest extends TestCase
{
    private const PAGE = '/office/staff-notification-preferences';

    protected function setUp(): void
    {
        parent::setUp();
        // Серверные HTTP/Livewire проверки не собирают frontend; реальные
        // ассеты и поведение браузера проверяет отдельный Chromium этап.
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        config(['staff_notifications.mail_enabled' => false, 'staff_notifications.mail_activation_id' => null]);
    }

    private function staff(string $role = 'editor'): User
    {
        $rights = ['view orders', 'update orders', 'viewAny orders'];
        foreach ($rights as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        return User::factory()->create(['email_order_notifications' => false])
            ->assignRole(Role::findOrCreate($role, 'web'))->givePermissionTo($rights);
    }

    private function preference(User $user, string $channel, string $event = NewOrderEvent::CODE): ?StaffNotificationPreference
    {
        return StaffNotificationPreference::query()->where('user_id', $user->id)
            ->where('event_type', $event)->where('channel', $channel)->first();
    }

    private function element(string $html, string $testId): DOMElement
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $nodes = (new DOMXPath($document))->query('//*[@data-testid="'.$testId.'"]');
        $this->assertSame(1, $nodes->length, 'Не найден единственный элемент '.$testId);
        $element = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $element);

        return $element;
    }

    private function assertSwitch(string $html, string $testId, bool $enabled, bool $disabled = false): void
    {
        $element = $this->element($html, $testId);
        $this->assertSame($enabled ? 'true' : 'false', $element->getAttribute('aria-checked'));
        $this->assertSame($disabled, $element->hasAttribute('disabled'));
    }

    public function test_staff_page_defaults_without_any_preferences_rows_and_guest_buyer_cannot_enter(): void
    {
        $this->get(self::PAGE)->assertRedirect('/office/login');
        $buyer = User::factory()->create();
        $this->actingAs($buyer, 'web')->get(self::PAGE)->assertForbidden();
        $staff = $this->staff('viewer');
        $page = $this->actingAs($staff, 'web')->get(self::PAGE)->assertOk()
            ->assertSee('Настройки уведомлений')->assertSee('Новый заказ');
        $html = $page->getContent();
        $this->assertSwitch($html, 'staff-preferences-event-order.created', true);
        $this->assertSwitch($html, 'staff-preferences-channel-order.created-database', true);
        $this->assertSwitch($html, 'staff-preferences-channel-order.created-mail', true);
        // Фактический DOM: Blade должен скомпилировать параметры компонента,
        // а не передать literal @js в обработчик Livewire.
        $this->assertSame("setEvent('order.created', false)",
            $this->element($html, 'staff-preferences-event-order.created')->getAttribute('wire:click'));
        $this->assertSame("setChannel('order.created', 'mail', false)",
            $this->element($html, 'staff-preferences-channel-order.created-mail')->getAttribute('wire:click'));
        $page->assertSee('Канал выключен системой. Ваша настройка сохранится.');
        $this->assertDatabaseCount('staff_notification_preferences', 0);
    }

    public function test_current_owner_only_and_independent_changes_in_two_livewire_instances(): void
    {
        $staff = $this->staff();
        $other = $this->staff('manager');
        $this->actingAs($staff, 'web');
        $left = Livewire::test(StaffNotificationPreferences::class);
        $right = Livewire::test(StaffNotificationPreferences::class);

        $left->call('setChannel', NewOrderEvent::CODE, 'mail', false)->assertSuccessful();
        $right->call('setChannel', NewOrderEvent::CODE, 'database', false)->assertSuccessful();
        // Вторая вкладка открывалась до изменения Email, но отправила только
        // собственный изменяемый параметр, а не устаревшие поля всей формы.
        $this->assertFalse($this->preference($staff, 'mail')->enabled);
        $this->assertFalse($this->preference($staff, 'database')->enabled);
        $this->assertSame(0, StaffNotificationPreference::query()->where('user_id', $other->id)->count());
        $left->call('setChannel', NewOrderEvent::CODE, 'mail', false)->assertSuccessful();
        $this->assertSame(2, StaffNotificationPreference::query()->where('user_id', $staff->id)->count());

        $left->call('setEvent', NewOrderEvent::CODE, false)->assertSuccessful();
        $html = $left->html();
        $this->assertSwitch($html, 'staff-preferences-event-order.created', false);
        $this->assertSwitch($html, 'staff-preferences-channel-order.created-mail', false, true);
        $this->assertSwitch($html, 'staff-preferences-channel-order.created-database', false, true);
        $left->call('setEvent', NewOrderEvent::CODE, true)->assertSuccessful();
        $this->assertFalse($this->preference($staff, 'mail')->enabled);
        $this->assertFalse($this->preference($staff, 'database')->enabled);
        $this->assertFalse($staff->fresh()->email_order_notifications);
        $this->assertFalse($other->fresh()->email_order_notifications);

        $this->actingAs($other, 'web');
        $colleague = Livewire::test(StaffNotificationPreferences::class);
        $this->assertSwitch($colleague->html(), 'staff-preferences-event-order.created', true);
        $this->assertSwitch($colleague->html(), 'staff-preferences-channel-order.created-mail', true);
        $this->assertSwitch($colleague->html(), 'staff-preferences-channel-order.created-database', true);
    }

    public function test_system_email_switch_does_not_change_personal_preference(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff, 'web');
        Livewire::test(StaffNotificationPreferences::class)
            ->assertSee('Канал выключен системой. Ваша настройка сохранится.')
            ->call('setChannel', NewOrderEvent::CODE, 'mail', false)->assertSuccessful();
        $this->assertFalse($this->preference($staff, 'mail')->enabled);

        config(['staff_notifications.mail_enabled' => true, 'staff_notifications.mail_activation_id' => '123e4567-e89b-42d3-a456-426614174000']);
        $page = Livewire::test(StaffNotificationPreferences::class);
        $this->assertSwitch($page->html(), 'staff-preferences-channel-order.created-mail', false);
        $page->call('setChannel', NewOrderEvent::CODE, 'mail', true)->assertSuccessful();
        config(['staff_notifications.mail_enabled' => false]);
        $disabledAgain = Livewire::test(StaffNotificationPreferences::class)->assertSee('Канал выключен системой. Ваша настройка сохранится.');
        $this->assertSwitch($disabledAgain->html(), 'staff-preferences-channel-order.created-mail', true);
        $this->assertTrue($this->preference($staff, 'mail')->enabled);
    }

    public function test_revocation_after_opening_blocks_actions_and_restoring_rights_restores_preferences(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff, 'web');
        $page = Livewire::test(StaffNotificationPreferences::class)
            ->call('setChannel', NewOrderEvent::CODE, 'mail', false)->assertSuccessful();

        $staff->revokePermissionTo('update orders');
        $page->call('setChannel', NewOrderEvent::CODE, 'mail', true)->assertStatus(403);
        Livewire::test(StaffNotificationPreferences::class)->assertDontSee('staff-preferences-event-order.created');
        $this->assertFalse($this->preference($staff, 'mail')->enabled);
        $staff->givePermissionTo('update orders');
        $restored = Livewire::test(StaffNotificationPreferences::class);
        $this->assertSwitch($restored->html(), 'staff-preferences-channel-order.created-mail', false);

        $staff->removeRole('editor');
        $this->actingAs($staff->fresh(), 'web');
        $restored->call('setEvent', NewOrderEvent::CODE, false)->assertStatus(403);
        $this->assertNull($this->preference($staff, '*'));
    }

    public function test_unknown_registry_parameters_and_forged_owner_payload_are_rejected(): void
    {
        $staff = $this->staff();
        $foreign = $this->staff('manager');
        $this->actingAs($staff, 'web');
        Livewire::test(StaffNotificationPreferences::class)->call('setEvent', 'unregistered', false)->assertStatus(404);
        Livewire::test(StaffNotificationPreferences::class)->call('setChannel', NewOrderEvent::CODE, 'unregistered', false)->assertStatus(404);
        Livewire::test(StaffNotificationPreferences::class)->call('setChannel', NewOrderEvent::CODE, '*', false)->assertStatus(404);
        Livewire::test(StaffNotificationPreferences::class)->call('setEvent', NewOrderEvent::CODE, 'false')->assertStatus(422);
        Livewire::test(StaffNotificationPreferences::class)->call('setChannel', NewOrderEvent::CODE, 'mail', 1)->assertStatus(422);
        Livewire::test(StaffNotificationPreferences::class)->call('setEvent',
            ['event' => NewOrderEvent::CODE, 'user_id' => $foreign->id], false)->assertStatus(422);
        Livewire::test(StaffNotificationPreferences::class)->call('setChannel', NewOrderEvent::CODE,
            ['channel' => 'mail', 'user_id' => $foreign->id], false)->assertStatus(422);
        $this->assertDatabaseCount('staff_notification_preferences', 0);
    }

    public function test_lost_session_cannot_save_and_relogin_preserves_preferences(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff, 'web');
        $page = Livewire::test(StaffNotificationPreferences::class)
            ->call('setChannel', NewOrderEvent::CODE, 'mail', false)->assertSuccessful();
        Auth::guard('web')->logout();
        $page->call('setChannel', NewOrderEvent::CODE, 'mail', true)->assertStatus(401);
        $this->assertFalse($this->preference($staff, 'mail')->enabled);
        $this->actingAs($staff->fresh(), 'web');
        $this->assertSwitch(Livewire::test(StaffNotificationPreferences::class)->html(),
            'staff-preferences-channel-order.created-mail', false);
    }

    public function test_new_registered_event_and_channel_appear_dynamically_with_their_defaults(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff, 'web');
        $this->registerFixtureEvents(1, includeProductionEvent: true);
        $page = Livewire::test(StaffNotificationPreferences::class)
            ->assertSee('Тестовая категория')->assertSee('Тестовое событие fixture.preference.1')
            ->assertSee('Тестовый канал');
        $this->assertSwitch($page->html(), 'staff-preferences-event-fixture.preference.1', false);
        $this->assertSwitch($page->html(), 'staff-preferences-channel-fixture.preference.1-fixture.channel', true, true);
        $this->assertDatabaseCount('staff_notification_preferences', 0);
        $page->call('setEvent', 'fixture.preference.1', true)->assertSuccessful()
            ->call('setChannel', 'fixture.preference.1', 'fixture.channel', false)->assertSuccessful();
        $this->assertTrue($this->preference($staff, '*', 'fixture.preference.1')->enabled);
        $this->assertFalse($this->preference($staff, 'fixture.channel', 'fixture.preference.1')->enabled);
        $this->assertNull($this->preference($staff, '*'));
        $this->assertNull($this->preference($staff, 'mail'));
        // Mail зарегистрирован в системе, но не относится к тестовому событию.
        Livewire::test(StaffNotificationPreferences::class)
            ->call('setChannel', 'fixture.preference.1', 'mail', false)->assertStatus(404);
        Livewire::test(StaffNotificationPreferences::class)
            ->call('setChannel', NewOrderEvent::CODE, 'fixture.channel', false)->assertStatus(404);
        $this->assertDatabaseCount('staff_notification_preferences', 2);
    }

    public function test_open_preferences_reads_one_batch_for_1_10_50_events_without_normal_page_overhead(): void
    {
        $staff = $this->staff();
        $counts = [];
        foreach ([1, 10, 50] as $count) {
            $this->registerFixtureEvents($count);
            // Прогрев одинакового HTTP-маршрута отделяет стоимость загрузки
            // Filament/Spatie от роста зарегистрированного справочника.
            $this->actingAs($staff, 'web')->get(self::PAGE)->assertOk();
            $this->actingAs($staff, 'web');
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $response = $this->get(self::PAGE)->assertOk();
                $queries = DB::getQueryLog();
                $this->assertSeeFixtureCount($response->getContent(), $count);
                $preferenceReads = array_filter($queries, static fn (array $query): bool =>
                    str_contains(strtolower($query['query']), 'staff_notification_preferences'));
                $this->assertCount(1, $preferenceReads, 'Предпочтения загружаются одним запросом.');
                $counts[] = count($queries);
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }
        $this->assertSame([$counts[0], $counts[0], $counts[0]], $counts, 'SQL 1/10/50: '.json_encode($counts));
        fwrite(STDOUT, 'N05_PREFERENCES_SQL '.json_encode(array_combine([1, 10, 50], $counts)).PHP_EOL);
        $this->assertDatabaseCount('staff_notification_preferences', 0);

        $this->actingAs($staff, 'web');
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $page = $this->get(OrderResource::getUrl('index', panel: 'admin_sv'))->assertOk();
            $page->assertDontSee('staff-preferences-event-fixture.preference.1');
            $reads = array_filter(DB::getQueryLog(), static fn (array $query): bool =>
                str_contains(strtolower($query['query']), 'staff_notification_preferences'));
            $this->assertSame([], array_values($reads), 'Обычная страница не читает персональные настройки.');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    private function assertSeeFixtureCount(string $html, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->element($html, 'staff-preferences-event-fixture.preference.'.$i);
        }
        $this->assertStringNotContainsString('staff-preferences-event-fixture.preference.'.($count + 1).'"', $html);
    }

    private function registerFixtureEvents(int $count, bool $includeProductionEvent = false): void
    {
        $events = $includeProductionEvent ? [NewOrderEvent::CODE => NewOrderEvent::class] : [];
        $channels = config('staff_notifications.channels');
        $channels['fixture.channel'] = StaffPreferencesFixtureChannel::class;
        for ($i = 1; $i <= $count; $i++) {
            $code = 'fixture.preference.'.$i;
            $service = 'test.staff-event.'.$i;
            $this->app->instance($service, new StaffPreferencesFixtureEvent($code));
            $events[$code] = $service;
        }
        config(['staff_notifications.events' => $events, 'staff_notifications.channels' => $channels]);
    }
}

/** Исключительно тестовый динамический тип; не регистрируется в production. */
final class StaffPreferencesFixtureEvent implements EventType, ConfiguresStaffNotificationPreferences
{
    public function __construct(private string $id) {}

    public function code(): string { return $this->id; }

    public function definition(): array
    {
        return [
            'title' => 'Тестовое событие '.$this->id,
            'description' => 'Тест регистрации без бизнес-функциональности',
            'category' => 'Тестовая категория',
            'subscribed' => false,
            'channels' => ['fixture.channel' => true],
            'inbox' => false,
        ];
    }

    public function allowsPreferences(User $user): bool
    {
        return $user->can('view orders') && $user->can('update orders');
    }

    public function payload(array $input): array { return []; }
    public function recipients(array $payload): iterable { return []; }
    public function allows(User $user, array $payload): bool { return $this->allowsPreferences($user); }
    public function message(array $payload): array { return ['title' => 'Тест', 'body' => 'Тест']; }
}

final class StaffPreferencesFixtureChannel implements DeliveryChannel, DescribesStaffNotificationChannel
{
    public function name(): string { return 'fixture.channel'; }
    public function preferenceLabel(): string { return 'Тестовый канал'; }
    public function systemAvailable(): bool { return true; }
    public function send(User $recipient, array $message, string $deliveryKey): void
    {
        throw new RuntimeException('Регрессия интерфейса не должна вызывать транспорт.');
    }
}
