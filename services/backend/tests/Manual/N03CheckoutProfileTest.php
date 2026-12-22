<?php

namespace Tests\Manual;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Shipping\PilotCheckoutLifecycleTest;

/** Сравнительный профиль штатного checkout, только в изолированном MySQL CI. */
final class N03CheckoutProfileTest extends PilotCheckoutLifecycleTest
{
    public static function recipientCounts(): array
    {
        return [[0], [1], [4], [10]];
    }

    #[DataProvider('recipientCounts')]
    public function test_profile_checkout(int $count): void
    {
        $path = getenv('N03_PROFILE_OUTPUT');
        $this->assertNotFalse($path);
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('activity_audit_ci', DB::connection()->getDatabaseName());
        $this->assertSame('127.0.0.1', DB::connection()->getConfig('host'));

        $role = Role::findOrCreate('editor', 'web');
        $permissions = ['view orders', 'update orders'];
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $role->givePermissionTo($permissions);
        User::factory()->count($count)->create()->each(fn ($user) => $user->assignRole($role));
        [, , $body] = $this->scenario();

        // Измеряем внешнюю транзакцию checkout внутри транзакции PHPUnit.
        // Внешний транспорт и очередь заменены штатными fake из сценария.
        $enabled = false;
        $depth = DB::transactionLevel();
        $opened = null;
        $transactionMs = 0.0;
        app('events')->listen(TransactionBeginning::class, function ($event) use (&$enabled, &$opened, $depth): void {
            if ($enabled && $event->connection->transactionLevel() === $depth + 1) {
                $opened = hrtime(true);
            }
        });
        app('events')->listen(TransactionCommitted::class, function ($event) use (&$enabled, &$opened, &$transactionMs, $depth): void {
            if ($enabled && $opened !== null && $event->connection->transactionLevel() === $depth) {
                $transactionMs += (hrtime(true) - $opened) / 1e6;
                $opened = null;
            }
        });

        for ($sample = 0; $sample < 3; $sample++) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $transactionMs = 0.0;
            $enabled = true;
            $start = hrtime(true);
            $result = $this->postJson('/api/v1/orders', $body)->assertCreated();
            $checkoutMs = (hrtime(true) - $start) / 1e6;
            $enabled = false;
            $checkoutQueries = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertGreaterThan(0, $transactionMs);
            $event = StaffNotificationEvent::query()->where('event_key', 'order.created:'.$result->json('order.id'))->first();
            $processingMs = null;
            $processingQueries = null;
            $recipientQueries = null;
            if ($event) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $start = hrtime(true);
                app(StaffNotifications::class)->processEvent($event->id);
                $processingMs = (hrtime(true) - $start) / 1e6;
                $queries = DB::getQueryLog();
                DB::disableQueryLog();
                $processingQueries = count($queries);
                $recipientQueries = count(array_filter($queries, static function ($query): bool {
                    $sql = strtolower($query['query']);

                    return str_starts_with($sql, 'select') && preg_match('/\b(users|roles|permissions|model_has_roles|role_has_permissions|model_has_permissions|staff_notification_preferences)\b/', $sql);
                }));
                $this->assertNotNull($event->fresh()->processed_at);
                $this->assertSame($count, DB::table('notifications')->where('staff_event_id', $event->id)->count());
            }
            $this->assertSame(getenv('N03_PROFILE_VARIANT') === 'after', $event !== null);
            file_put_contents($path, json_encode([
                'variant' => getenv('N03_PROFILE_VARIANT'), 'recipients' => $count, 'sample' => $sample,
                'checkout_ms' => $checkoutMs, 'checkout_sql' => $checkoutQueries,
                'transaction_ms' => $transactionMs, 'processing_ms' => $processingMs,
                'processing_sql' => $processingQueries, 'recipient_sql' => $recipientQueries,
            ], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }
}
