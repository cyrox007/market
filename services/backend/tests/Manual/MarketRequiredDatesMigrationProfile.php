<?php

// This creates and resets a disposable synthetic schema only. The MySQL
// matrix validates the exact existing-release checkpoint as well as a fresh
// installation; the isolated SQLite option is for local regression only.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

function requireDates(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

Http::preventStrayRequests();
$db = DB::connection();
$driver = $db->getDriverName();
$local = $driver === 'sqlite' && $db->getDatabaseName() === ':memory:' && getenv('MARKET_REQUIRED_DATES_LOCAL') === '1';
requireDates(app()->environment('testing'), 'Testing profile required');
requireDates($local || (getenv('CI') === 'true'
    && $driver === 'mysql'
    && $db->getConfig('host') === '127.0.0.1'
    && $db->getConfig('username') === 'timestamp_test'
    && $db->getDatabaseName() === 'market_timestamp_ci'
    && DB::selectOne('SELECT DATABASE() AS db')->db === 'market_timestamp_ci'), 'Isolated schema required');

function datesProfile(): ?array
{
    if (DB::connection()->getDriverName() !== 'mysql') {
        return null;
    }
    $profile = (array) DB::selectOne('SELECT VERSION() AS version, @@SESSION.explicit_defaults_for_timestamp AS explicit_defaults, @@SESSION.sql_mode AS sql_mode');
    $expected = getenv('MARKET_MYSQL57_EXPLICIT_DEFAULTS');
    requireDates(in_array($expected, ['0', '1'], true)
        && str_starts_with($profile['version'], '5.7.44')
        && (int) $profile['explicit_defaults'] === (int) $expected
        && preg_match('/(^|,)STRICT_(ALL|TRANS)_TABLES(,|$)/', $profile['sql_mode'])
        && in_array('NO_ZERO_DATE', explode(',', $profile['sql_mode']), true)
        && in_array('NO_ZERO_IN_DATE', explode(',', $profile['sql_mode']), true),
        'MySQL 5.7.44 strict profile mismatch');
    return $profile;
}
// Baseline comparison catches a newly required TIMESTAMP even if a future
// migration is not yet enumerated in the explicit date behavior assertions.
function requiredTimestampColumns(): array
{
    if (DB::connection()->getDriverName() !== 'mysql') {
        return [];
    }
    return array_map(static fn ($row) => $row->column_name, DB::select("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) AS column_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND DATA_TYPE='timestamp' AND IS_NULLABLE='NO' ORDER BY TABLE_NAME, COLUMN_NAME"));
}
$profile = datesProfile();
echo 'Profile: '.json_encode($profile ?? ['sqlite' => true], JSON_THROW_ON_ERROR)."\n";
requireDates(count(Schema::getTables()) === 0, 'Start with an empty fixture schema');
$migrator = app('migrator');
$repository = app('migration.repository');
$repository->createRepository();
$paths = [...$migrator->paths(), database_path('migrations')];
$all = $migrator->getMigrationFiles($paths);
$checkpoint = '2026_12_24_140000_add_exported_to_1c_to_orders';
$prior = array_filter($all, static fn (string $name): bool => $name <= $checkpoint, ARRAY_FILTER_USE_KEY);
$pending = array_diff_key($all, $prior);
requireDates(isset($prior[$checkpoint]) && count($pending) >= 17, 'Expected release checkpoint and pending migrations');
$migrator->run(array_values($prior));
requireDates($repository->getRan() === array_keys($prior), 'Checkpoint schema does not match expected migration ledger');
$baselineRequiredTimestamps = requiredTimestampColumns();
$oldMigrations = DB::table('migrations')->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all();
requireDates(Schema::hasTable('contact_settings') && ! Schema::hasColumn('contact_settings', 'organization_full_name'), 'Expected legacy contact schema');

$legacyContact = ['company_name' => 'SYNTHETIC-LEGACY', 'address' => 'SYNTHETIC-ADDRESS', 'phones' => '[]', 'emails' => '[]',
    'working_hours' => '[{"day":"synthetic","hours":"10-17"}]'];
DB::table('contact_settings')->updateOrInsert(['id' => 1], $legacyContact);
$legacy = (array) DB::table('contact_settings')->where('id', 1)->first(array_keys($legacyContact));
$category = DB::table('document_categories')->insertGetId(['title' => 'SYNTHETIC-CATEGORY', 'created_at' => now(), 'updated_at' => now()]);
$document = DB::table('site_documents')->insertGetId(['document_category_id' => $category, 'title' => 'SYNTHETIC-LEGACY-DOCUMENT', 'is_published' => true, 'created_at' => now(), 'updated_at' => now()]);
// Rehearse the two newly integrated F02/F03 migrations on the real upgrade
// path and then undo/reapply only those exact two before later migrations.
// This is an empty synthetic dataset; never roll back an operational dataset.
$fMigrations = array_intersect_key($pending, array_flip([
    '2026_12_25_080000_create_support_behavior_observations',
    '2026_12_25_090000_create_support_dataset_samples',
]));
requireDates(count($fMigrations) === 2, 'Expected both support TTL migrations');
$prefix = array_filter($pending, static fn (string $name): bool => $name <= '2026_12_25_090000_create_support_dataset_samples', ARRAY_FILTER_USE_KEY);
$tail = array_diff_key($pending, $prefix);
$migrator->run(array_values($prefix));
requireDates(Schema::hasTable('support_behavior_observations') && Schema::hasTable('support_dataset_samples'), 'Support TTL tables not created');
$rehearsalConversation = DB::table('support_conversations')->insertGetId(['creation_key' => str_repeat('d', 64), 'last_message_at' => '2026-01-02 03:04:05']);
$migrator->rollback(array_values($prefix), ['step' => 2]);
requireDates(! Schema::hasTable('support_behavior_observations') && ! Schema::hasTable('support_dataset_samples'), 'Support TTL rollback incomplete');
requireDates($repository->getRan() === array_keys($prior + array_diff_key($prefix, $fMigrations)), 'Rollback touched unrelated migration history');
requireDates(DB::table('support_conversations')->where('id', $rehearsalConversation)->exists(), 'Rollback touched existing support conversation');
$migrator->run(array_values($fMigrations));
requireDates(Schema::hasTable('support_behavior_observations') && Schema::hasTable('support_dataset_samples'), 'Support TTL reapply incomplete');
requireDates(DB::table('support_conversations')->where('id', $rehearsalConversation)->exists(), 'Reapply touched existing support conversation');
requireDates(datesProfile() === $profile, 'Rollback or reapply changed SQL profile');
echo "MARKET_TIMESTAMP_SUPPORT_ROLLBACK_REAPPLY_PASS\n";
$migrator->run(array_values($tail));
requireDates($repository->getRan() === array_keys($all), 'Pending migration ledger incomplete');
requireDates(array_diff(requiredTimestampColumns(), $baselineRequiredTimestamps) === [], 'Pending migrations introduced an unreviewed required TIMESTAMP');
requireDates(DB::table('migrations')->orderBy('id')->limit(count($oldMigrations))->get()->map(static fn ($row) => (array) $row)->all() === $oldMigrations, 'Existing migration history was modified');
requireDates((array) DB::table('contact_settings')->where('id', 1)->first(array_keys($legacyContact)) === $legacy, 'Existing contact values were modified');
$doc = DB::table('site_documents')->find($document);
requireDates($doc->title === 'SYNTHETIC-LEGACY-DOCUMENT' && (bool) $doc->is_published && $doc->revision === null && $doc->published_at === null, 'Historical document lost or fabricated publication evidence');
requireDates(datesProfile() === $profile, 'Migration changed the SQL profile');
echo "MARKET_TIMESTAMP_PENDING_UPGRADE_PASS\n";

function requiredDatesSchema(): void
{
    $columns = [
        'customer_notification_events' => ['occurred_at'], 'customer_notification_deliveries' => ['available_at'],
        'support_conversations' => ['last_message_at'], 'support_training_samples' => ['trained_at'],
        'support_behavior_observations' => ['expires_at'], 'support_dataset_samples' => ['expires_at'],
        'legal_document_acceptances' => ['accepted_at'],
        'telegram_updates' => ['received_at'], 'telegram_callbacks' => ['expires_at'],
        'telegram_replies' => ['available_at', 'expires_at'],
        'onec_stock_refresh_states' => ['last_attempt_at', 'next_attempt_at'],
        'interior_room_preparations' => ['consented_at', 'expires_at'],
    ];
    foreach ($columns as $table => $names) {
        foreach ($names as $name) {
            if (DB::connection()->getDriverName() === 'mysql') {
                $col = DB::selectOne('SELECT DATA_TYPE AS data_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?', [$table, $name]);
                requireDates($col && $col->data_type === 'datetime' && $col->is_nullable === 'NO' && $col->column_default === null && $col->extra === '', "Invalid MySQL date definition: $table.$name");
            } else {
                $col = collect(Schema::getColumns($table))->firstWhere('name', $name);
                requireDates($col && ! $col['nullable'] && $col['default'] === null, "Invalid local date definition: $table.$name");
            }
        }
    }
}

function requiredDatesBehavior(int $document): void
{
    $date = '2026-01-02 03:04:05';
    $later = '2026-01-03 04:05:06';
    $room = ['id'=>'00000000-0000-4000-8000-000000000022','key_hash'=>str_repeat('a',64),'fingerprint'=>str_repeat('b',64),'product_id'=>1,'media_id'=>1,'reference_sha256'=>str_repeat('c',64),'room_sha256'=>str_repeat('d',64),'room_width'=>320,'room_height'=>300,'room_bytes'=>100,'consent_version'=>'synthetic','status'=>'queued'];
    try {
        DB::table('interior_room_preparations')->insert($room + ['consented_at'=>$date]);
        throw new RuntimeException('Interior room accepted missing TTL');
    } catch (QueryException $error) { requireDates(str_contains($error->getMessage(), 'expires_at'), 'Wrong interior room TTL failure'); }
    DB::table('interior_room_preparations')->insert($room + ['consented_at'=>$date,'expires_at'=>$later]);
    DB::table('interior_room_preparations')->where('id',$room['id'])->update(['dispatch_attempts'=>1]);
    $roomDates=DB::table('interior_room_preparations')->where('id',$room['id'])->first(['consented_at','expires_at']);
    requireDates($roomDates->consented_at===$date && $roomDates->expires_at===$later, 'Preparation retry altered consent or TTL');
    try { (require database_path('migrations/2026_12_28_160000_create_interior_room_preparations.php'))->down(); throw new RuntimeException('Interior rollback accepted pending private files'); }
    catch (RuntimeException $error) { requireDates(str_contains($error->getMessage(),'подготовок комнаты'), 'Unexpected rollback result'); }
    DB::table('interior_room_preparations')->where('id',$room['id'])->delete();

    $event = DB::table('customer_notification_events')->insertGetId(['event_key' => 'synthetic-timestamp-event', 'type' => 'synthetic', 'title' => 'Synthetic', 'body' => 'Synthetic', 'occurred_at' => $date]);
    DB::table('customer_notification_events')->where('id', $event)->update(['read_at' => $later]);
    requireDates(DB::table('customer_notification_events')->where('id', $event)->value('occurred_at') === $date, 'Read state altered the event time');
    try {
        DB::table('customer_notification_events')->insert(['event_key' => 'synthetic-missing-date', 'type' => 'synthetic', 'title' => 'Synthetic', 'body' => 'Synthetic']);
        throw new RuntimeException('Missing required date unexpectedly accepted');
    } catch (QueryException $error) {
        requireDates(str_contains($error->getMessage(), 'occurred_at'), 'Wrong insertion failure');
    }
    $delivery = DB::table('customer_notification_deliveries')->insertGetId(['event_id' => $event, 'channel' => 'email', 'available_at' => $date]);
    DB::table('customer_notification_deliveries')->where('id', $delivery)->update(['attempts' => 1]);
    requireDates(DB::table('customer_notification_deliveries')->where('id', $delivery)->value('available_at') === $date, 'Attempts altered delivery availability');
    $support = DB::table('support_conversations')->insertGetId(['creation_key' => str_repeat('a', 64), 'last_message_at' => $date]);
    DB::table('support_conversations')->where('id', $support)->update(['review_required' => true]);
    requireDates(DB::table('support_conversations')->where('id', $support)->value('last_message_at') === $date, 'Review altered last-message date');
    DB::table('support_training_samples')->insert(['conversation_id' => $support, 'spam' => true, 'features' => '{}', 'trained_at' => $date]);
    DB::table('support_training_samples')->where('conversation_id', $support)->update(['version' => 2]);
    requireDates(DB::table('support_training_samples')->where('conversation_id', $support)->value('trained_at') === $date, 'Sample edit altered training date');
    $message = DB::table('support_messages')->insertGetId(['conversation_id' => $support, 'author' => 'guest', 'nonce' => '00000000-0000-4000-8000-000000000001', 'body' => 'Synthetic']);
    $observed = ['conversation_id' => $support, 'message_id' => $message, 'source_type' => 'guest', 'feature_version' => 1, 'signals' => '{}'];
    $label = ['conversation_id' => $support, 'purpose' => 'other', 'safety' => 'legitimate', 'reason' => 'reviewed', 'partition' => 'train', 'dataset_version' => 1, 'revision' => 1, 'source_message_id' => $message, 'signals' => '{}'];
    foreach (['support_behavior_observations' => $observed, 'support_dataset_samples' => $label] as $table => $values) {
        try {
            DB::table($table)->insert($values);
            throw new RuntimeException("Missing required expiry accepted: $table");
        } catch (QueryException $error) {
            requireDates(str_contains($error->getMessage(), 'expires_at'), "Wrong required expiry failure: $table");
        }
        DB::table($table)->insert($values + ['expires_at' => $later]);
    }
    DB::table('support_behavior_observations')->where('conversation_id', $support)->update(['feature_version' => 2]);
    DB::table('support_dataset_samples')->where('conversation_id', $support)->update(['revision' => 2]);
    requireDates(DB::table('support_behavior_observations')->where('conversation_id', $support)->value('expires_at') === $later, 'Observation update altered TTL');
    requireDates(DB::table('support_dataset_samples')->where('conversation_id', $support)->value('expires_at') === $later, 'Dataset correction altered TTL');
    $acceptance = DB::table('legal_document_acceptances')->insertGetId(['site_document_id' => $document, 'subject_type' => 'synthetic', 'subject_id' => 42, 'purpose' => 'synthetic', 'content_sha256' => str_repeat('b', 64), 'accepted_at' => $date]);
    DB::table('legal_document_acceptances')->where('id', $acceptance)->update(['subject_id' => 43]);
    requireDates(DB::table('legal_document_acceptances')->where('id', $acceptance)->value('accepted_at') === $date, 'Unrelated update altered acceptance date');
    $dialogue = DB::table('telegram_dialogues')->insertGetId(['bot_id' => 100, 'profile' => 'test', 'chat_id' => 200]);
    $update = DB::table('telegram_updates')->insertGetId(['bot_id' => 100, 'update_id' => 300, 'received_at' => $date]);
    DB::table('telegram_updates')->where('id', $update)->update(['update_id' => 301]);
    requireDates(DB::table('telegram_updates')->where('id', $update)->value('received_at') === $date, 'Update edit changed arrival time');
    $callback = DB::table('telegram_callbacks')->insertGetId(['dialogue_id' => $dialogue, 'digest' => str_repeat('c', 64), 'revision' => 0, 'action' => 'synthetic', 'expires_at' => $later]);
    DB::table('telegram_callbacks')->where('id', $callback)->update(['message_id' => 99]);
    requireDates(DB::table('telegram_callbacks')->where('id', $callback)->value('expires_at') === $later, 'Callback changed expiration');
    $reply = DB::table('telegram_replies')->insertGetId(['dialogue_id' => $dialogue, 'update_record_id' => $update, 'revision' => 0, 'method' => 'synthetic', 'available_at' => $date, 'expires_at' => $later]);
    DB::table('telegram_replies')->where('id', $reply)->update(['attempts' => 1]);
    $times = DB::table('telegram_replies')->where('id', $reply)->first(['available_at', 'expires_at']);
    requireDates($times->available_at === $date && $times->expires_at === $later, 'Reply attempt altered availability/expiration');
}
requiredDatesSchema();
requiredDatesBehavior($document);
requireDates(datesProfile() === $profile, 'Upgrade tests changed SQL profile');
echo "MARKET_TIMESTAMP_UPGRADE_DATES_PASS\n";

// The only destructive command in this fixture is on the isolated DB guarded
// above. Fresh installation must also succeed without changing SQL settings.
requireDates(Artisan::call('migrate:fresh', ['--force' => true]) === 0, 'Fresh migrations failed');
requireDates($repository->getRan() === array_keys($all), 'Fresh migration ledger incomplete');
requireDates(array_diff(requiredTimestampColumns(), $baselineRequiredTimestamps) === [], 'Fresh migrations introduced an unreviewed required TIMESTAMP');
requiredDatesSchema();
$category = DB::table('document_categories')->insertGetId(['title' => 'SYNTHETIC-FRESH', 'created_at' => now(), 'updated_at' => now()]);
$document = DB::table('site_documents')->insertGetId(['document_category_id' => $category, 'title' => 'SYNTHETIC-FRESH-DOCUMENT', 'is_published' => false, 'created_at' => now(), 'updated_at' => now()]);
requiredDatesBehavior($document);
requireDates(datesProfile() === $profile, 'Fresh tests changed SQL profile');
echo "MARKET_TIMESTAMP_FRESH_DATES_PASS\n";
