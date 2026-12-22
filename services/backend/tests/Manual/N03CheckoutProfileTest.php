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
    /** Используем один заранее подготовленный изолированный набор history для A/B. */
    protected function refreshTestDatabase(): void
    {
        if (getenv('N06_R02_CHECKOUT') !== '1') {
            parent::refreshTestDatabase();
            return;
        }
        $db = DB::connection();
        if (! app()->environment('testing') || $db->getDriverName() !== 'mysql'
            || $db->getDatabaseName() !== 'activity_audit_ci' || $db->getConfig('host') !== '127.0.0.1') {
            throw new \RuntimeException('N06-R02: требуется изолированный профиль MySQL.');
        }
        $this->beginDatabaseTransaction();
    }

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

        for ($sample = 0; $sample < (getenv('N06_R02_CHECKOUT') === '1' ? 1 : 3); $sample++) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $transactionMs = 0.0;
            $memoryBefore = memory_get_usage();
            if (function_exists('memory_reset_peak_usage')) memory_reset_peak_usage();
            $enabled = true;
            $start = hrtime(true);
            $result = $this->postJson('/api/v1/orders', $body)->assertCreated();
            $checkoutMs = (hrtime(true) - $start) / 1e6;
            $enabled = false;
            $checkoutTransactionMs = $transactionMs;
            $checkoutLog = DB::getQueryLog();
            $checkoutQueries = count($checkoutLog);
            $checkoutSqlMs = array_sum(array_column($checkoutLog, 'time'));
            $checkoutMemory = max(0, memory_get_peak_usage() - $memoryBefore);
            $checkoutPreferenceQueries = count(array_filter($checkoutLog, static fn ($query) =>
                str_contains(strtolower($query['query']), 'staff_notification_preferences')));
            $checkoutSharedUserLocks = count(array_filter($checkoutLog, static fn ($query) =>
                preg_match('/\busers\b/i', $query['query']) && preg_match('/lock in share mode|for share/i', $query['query'])));
            $this->assertSame(0, $checkoutPreferenceQueries);
            $this->assertSame(0, $checkoutSharedUserLocks);
            DB::disableQueryLog();
            $this->assertGreaterThan(0, $transactionMs);
            $event = StaffNotificationEvent::query()->where('event_key', 'order.created:'.$result->json('order.id'))->first();
            $processingMs = null;
            $processingQueries = null;
            $processingSqlMs = null;
            $recipientQueries = null;
            $processTransactionMs = null;
            $preferenceQueries = null;
            $sharedUserLocks = null;
            if ($event) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $transactionMs = 0.0;
                $enabled = true;
                $start = hrtime(true);
                app(StaffNotifications::class)->processEvent($event->id);
                $processingMs = (hrtime(true) - $start) / 1e6;
                $enabled = false;
                $processTransactionMs = $transactionMs;
                $this->assertGreaterThan(0, $processTransactionMs);
                $queries = DB::getQueryLog();
                DB::disableQueryLog();
                $processingQueries = count($queries);
                $processingSqlMs = array_sum(array_column($queries, 'time'));
                $recipientQueries = count(array_filter($queries, static function ($query): bool {
                    $sql = strtolower($query['query']);

                    return str_starts_with($sql, 'select') && preg_match('/\b(users|roles|permissions|model_has_roles|role_has_permissions|model_has_permissions|staff_notification_preferences)\b/', $sql);
                }));
                $preferenceQueries = count(array_filter($queries, static fn ($query) =>
                    str_contains(strtolower($query['query']), 'staff_notification_preferences')));
                $sharedUserLocks = count(array_filter($queries, static fn ($query) =>
                    preg_match('/\busers\b/i', $query['query']) && preg_match('/lock in share mode|for share/i', $query['query'])));
                if (getenv('N05_PROFILE') === '1') {
                    // Один пакетный guard/re-read, не запрос для каждого получателя.
                    $this->assertLessThanOrEqual(1, $preferenceQueries);
                    $this->assertLessThanOrEqual(1, $sharedUserLocks);
                }
                $this->assertNotNull($event->fresh()->processed_at);
                $this->assertSame($count, DB::table('notifications')->where('staff_event_id', $event->id)->count());
            }
            $this->assertSame(getenv('N05_PROFILE') === '1' || getenv('N03_PROFILE_VARIANT') === 'after', $event !== null);
            file_put_contents($path, json_encode([
                'variant' => getenv('N03_PROFILE_VARIANT'), 'recipients' => $count, 'sample' => $sample,
                'checkout_ms' => $checkoutMs, 'checkout_sql' => $checkoutQueries,
                'checkout_sql_ms' => $checkoutSqlMs, 'checkout_peak_delta_php_bytes' => $checkoutMemory,
                'history' => getenv('N06_R02_HISTORY') ?: null,
                'trial' => getenv('N06_R02_TRIAL') !== false ? getenv('N06_R02_TRIAL') : null,
                'processing_sql_ms' => $processingSqlMs,
                'transaction_ms' => $checkoutTransactionMs, 'processing_ms' => $processingMs,
                'processing_transaction_ms' => $processTransactionMs,
                'checkout_preference_sql' => $checkoutPreferenceQueries, 'checkout_shared_user_locks' => $checkoutSharedUserLocks,
                'preference_sql' => $preferenceQueries, 'shared_user_locks' => $sharedUserLocks,
                'processing_sql' => $processingQueries, 'recipient_sql' => $recipientQueries,
            ], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }
}
