<?php

namespace Tests\Feature;

use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RequiredTimestampMigrationTest extends TestCase
{
    public static function migrationColumns(): array
    {
        return [
            'customer notifications' => ['2026_12_24_150000_create_customer_notifications.php', [
                'customer_notification_events' => ['occurred_at'],
                'customer_notification_deliveries' => ['available_at'],
            ]],
            'support' => ['2026_12_24_160000_create_support_chat.php', [
                'support_conversations' => ['last_message_at'],
                'support_training_samples' => ['trained_at'],
            ]],
            'support behavior TTL' => ['2026_12_25_080000_create_support_behavior_observations.php', [
                'support_behavior_observations' => ['expires_at'],
            ]],
            'support dataset TTL' => ['2026_12_25_090000_create_support_dataset_samples.php', [
                'support_dataset_samples' => ['expires_at'],
            ]],
            'legal acceptance' => ['2026_12_25_120000_extend_site_document_revisions.php', [
                'legal_document_acceptances' => ['accepted_at'],
            ]],
            'interior preparation' => ['2026_12_30_231000_create_interior_room_preparations.php', [
                'interior_room_preparations' => ['consented_at', 'expires_at'],
            ]],
            'telegram' => ['2026_12_25_180000_create_telegram_adapter_tables.php', [
                'telegram_updates' => ['received_at'],
                'telegram_callbacks' => ['expires_at'],
                'telegram_replies' => ['available_at', 'expires_at'],
            ]],
        ];
    }

    #[DataProvider('migrationColumns')]
    public function test_required_dates_compile_without_mysql_implicit_timestamp_defaults(string $migration, array $columns): void
    {
        Http::preventStrayRequests();
        // Inspect the actual migration closures with the MySQL grammar; the
        // ordinary synthetic test database supplies any related-ID metadata.
        // No MySQL connection or production state is needed for this DDL check.
        $original = Schema::getFacadeRoot();
        $connection = new MySqlConnection(null, 'synthetic', '', ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']);
        $connection->useDefaultSchemaGrammar();
        $collector = new class($connection, array_keys($columns)) {
            public array $sql = [];

            public function __construct(private MySqlConnection $connection, private array $expected) {}

            public function create(string $table, Closure $callback): void
            {
                if (! in_array($table, $this->expected, true)) {
                    return;
                }
                $blueprint = new Blueprint($this->connection, $table);
                $blueprint->create();
                $callback($blueprint);
                $this->sql[$table] = $blueprint->toSql()[0];
                if (count($this->sql) === count($this->expected)) {
                    throw new CapturedRequiredDateDDL();
                }
            }

            public function table(string $table, Closure $callback): void {}
        };
        Schema::swap($collector);
        try {
            (require database_path('migrations/'.$migration))->up();
            $this->fail('Expected all requested table definitions to be captured');
        } catch (CapturedRequiredDateDDL) {
            // Stop before unrelated seed/permission side effects in the migration.
        } finally {
            Schema::swap($original);
        }
        foreach ($columns as $table => $names) {
            foreach ($names as $name) {
                $this->assertMatchesRegularExpression('/`'.preg_quote($name, '/').'` datetime not null(?:,|\))/', $collector->sql[$table], "$table.$name must require an explicit UTC date without a database-maintained default");
            }
        }
    }
}

final class CapturedRequiredDateDDL extends RuntimeException {}
