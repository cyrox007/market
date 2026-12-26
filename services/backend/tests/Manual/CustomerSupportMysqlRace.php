<?php

use App\Jobs\ObserveSupportBehavior;
use App\Models\SupportConversation;
use App\Models\User;
use App\Models\Order\Order;
use App\Models\CustomerNotificationEvent;
use App\Services\CustomerNotifications\CustomerMailSender;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFacts;
use App\Services\SupportChat\Conversations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never { fwrite(STDERR, 'CUSTOMER_SUPPORT_RACE_FAIL '.$e::class.' '.$e->getLine().PHP_EOL); exit(1); });
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci' || (string) config('database.connections.mysql.host') !== '127.0.0.1') { throw new RuntimeException('Требуется изолированная локальная MySQL CI.'); }
Http::preventStrayRequests(); Queue::fake();
function enableShadowQueue(): void {
    config(['support_chat.behavior_shadow_enabled'=>true, 'queue_workers.connection'=>'database', 'cache.default'=>'database']);
    Queue::fake()->except([ObserveSupportBehavior::class]);
}
function drainShadowQueue(): void {
    $queue = Queue::getFacadeRoot()->queue->connection('database');
    while ($job = $queue->pop('default')) { $job->fire(); }
}
function check(bool $ok, string $test): void { if (!$ok) throw new RuntimeException($test); echo 'PASS '.$test.PHP_EOL; }
function awaitFiles(array $files): void {
    $deadline = microtime(true) + 10;
    do { clearstatcache(); if (count(array_filter($files, 'is_file')) === count($files)) return; usleep(10000); } while (microtime(true) < $deadline);
    throw new RuntimeException('Барьер не открыт.');
}
$f02Only = ($argv[1] ?? null) === '--f02-only';
if (isset($argv[1]) && ! $f02Only) {
    [, $phase, $subject, $actor, $nonce, $barrier, $index] = $argv;
    touch($barrier.'.'.$index.'.ready'); awaitFiles([$barrier.'.go']);
    if ($phase === 'reply') {
        try { $message = app(Conversations::class)->managerMessage((int)$subject, User::findOrFail((int)$actor), 'Синтетический ответ', $nonce); echo 'sent:'.$message->id; }
        catch (ValidationException) { echo 'blocked'; }
    } elseif ($phase === 'customer-observation') {
        enableShadowQueue();
        $message = app(Conversations::class)->customerMessage((int)$subject,(int)$actor,'unused','Синтетическое уточнение '.substr($nonce,0,8),$nonce);
        echo 'observed:'.$message->id;
    } elseif ($phase === 'observation-worker') {
        enableShadowQueue();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 7'); DB::statement('SET SESSION lock_wait_timeout = 9');
        $start=microtime(true); drainShadowQueue();
        $timeouts=DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS row_wait, @@SESSION.lock_wait_timeout AS metadata_wait');
        if ((int)$timeouts->row_wait!==7 || (int)$timeouts->metadata_wait!==9 || microtime(true)-$start>4) { throw new RuntimeException('worker timeout/restoration'); }
        echo 'bounded';
    } elseif (in_array($phase, ['dataset-label','dataset-correct'], true)) {
        config(['support_chat.dataset_labeling_enabled'=>true]);
        $row = SupportConversation::findOrFail((int)$subject);
        try {
            app(\App\Services\SupportChat\TrainingDataset::class)->label($row->id, User::findOrFail((int)$actor),
                $nonce, 'ordinary', 'reviewed_context', $phase === 'dataset-label' ? 0 : 1, $row->last_customer_id);
            echo 'labeled';
        } catch (ValidationException) { echo 'stale'; }
    } elseif ($phase === 'dataset-stale-manager') {
        config(['support_chat.dataset_labeling_enabled'=>true]);
        // The form's context was captured before the manager transaction began.
        touch($barrier.'.attempting');
        try {
            app(\App\Services\SupportChat\TrainingDataset::class)->label((int)$subject, User::findOrFail((int)$actor),
                'product', 'ordinary', 'reviewed_context', 0, (int)$nonce);
            echo 'labeled';
        } catch (ValidationException) { echo 'stale'; }
    } elseif ($phase === 'review') {
        app(\App\Services\SupportChat\ModerationRouting::class)->requestReview((int)$subject,User::findOrFail((int)$actor));
        echo 'reviewed';
    } elseif ($phase === 'release') {
        app(\App\Services\SupportChat\SpamClassifier::class)->label((int)$subject,User::findOrFail((int)$actor),false);
        echo 'released';
    } else {
        $sender = new class($barrier) implements CustomerMailSender {
            public function __construct(private string $path) {}
            public function prepare(CustomerNotificationEvent $event, Order $order): ?object { return new stdClass; }
            public function send(object $prepared): void {
                if (DB::transactionLevel() !== 0) { throw new RuntimeException('Транспорт под транзакцией'); }
                file_put_contents($this->path.'.capture', "sent\n", FILE_APPEND | LOCK_EX); usleep(200000);
            }
        };
        app(Deliveries::class)->process((int)$subject, $sender);
    }
    exit(0);
}
function race(string $phase, int $subject, array $actors, array $nonces): array {
    $barrier = tempnam(sys_get_temp_dir(), 'customer-race-'); $workers = [];
    try {
        foreach ([0,1] as $i) { $p = new Process([PHP_BINARY, __FILE__, $phase, (string)$subject, (string)$actors[$i], $nonces[$i], $barrier, (string)$i]); $p->setTimeout(20)->start(); $workers[] = $p; }
        awaitFiles([$barrier.'.0.ready', $barrier.'.1.ready']); touch($barrier.'.go');
        $out = []; foreach ($workers as $p) { $p->wait(); if (!$p->isSuccessful()) throw new RuntimeException('worker failed '.$p->getErrorOutput()); $out[] = $p->getOutput(); }
        if ($phase === 'deliver') { check(file($barrier.'.capture', FILE_IGNORE_NEW_LINES) === ['sent'], 'SMTP fixture exactly once'); }
        return $out;
    } finally { foreach ($workers as $p) { if ($p->isRunning()) $p->stop(); } foreach (glob($barrier.'*') as $file) unlink($file); }
}
$buyer = User::factory()->create(); $actor = [];
foreach ([0,1] as $i) { $manager = User::factory()->create(); $manager->assignRole(Role::findOrCreate('manager', 'web')); $manager->givePermissionTo(['viewAny support_conversations','view support_conversations','update support_conversations','moderate support_conversations']); $actor[] = $manager; }
if (! $f02Only) {
    $conversation = app(Conversations::class)->start($buyer->id, 'synthetic', 'Где товар?', (string)Str::uuid());
    $out = race('reply', $conversation->id, [$actor[0]->id,$actor[1]->id], [(string)Str::uuid(),(string)Str::uuid()]);
    check(count(array_filter($out, fn($s)=>str_starts_with($s,'sent:'))) === 1 && in_array('blocked',$out,true), 'two independent managers one claimant');
    $winner = $conversation->fresh()->assigned_to; $nonce = (string)Str::uuid();
    $out = race('reply',$conversation->id,[$winner,$winner],[$nonce,$nonce]);
    check($out[0] === $out[1] && str_starts_with($out[0], 'sent:'), 'same nonce one reply');
    check($conversation->messages()->count() === 3 && CustomerNotificationEvent::where('support_conversation_id',$conversation->id)->count() === 2, 'two manager facts exactly');
    $moderation = app(Conversations::class)->start($buyer->id,'synthetic','Дополнительное обращение',(string)Str::uuid());
    race('review',$moderation->id,[$actor[0]->id,$actor[1]->id],['none','none']);
    check($moderation->fresh()->moderation_state === 'review' && $moderation->moderationActions()->where('action','review')->count() === 1, 'one moderation review transition');
    check(\App\Models\StaffNotificationEvent::where('type','support.review')->where('payload->conversation_id',$moderation->id)->count() === 1,'one review notification');
    race('release',$moderation->id,[$actor[0]->id,$actor[1]->id],['none','none']);
    check($moderation->fresh()->moderation_state === 'normal' && $moderation->moderationActions()->where('action','not_spam')->count() === 1, 'one moderation restore transition');
    check(\App\Models\StaffNotificationEvent::where('type','support.new')->where('payload->conversation_id',$moderation->id)->where('event_key','like','support.new:restored-%')->count() === 1,'one restore notification');
    $order = Order::factory()->create(['user_id'=>$buyer->id,'contact_email'=>'synthetic@example.test']);
    $delivery = DB::transaction(fn()=>app(Deliveries::class)->registerMail(app(OrderFacts::class)->created($order),$order));
    race('deliver',$delivery->id,[0,0],['none','none']); check($delivery->fresh()->state === 'sent' && $delivery->fresh()->attempts === 1, 'one claim at transport');
}
// F02: два независимых PHP-процесса изолированного fixture (без внешней доставки).
enableShadowQueue();
$shadowBuyer = User::factory()->create();
$shadow = app(Conversations::class)->start($shadowBuyer->id,'unused','Вопрос о мебели',(string)Str::uuid());
check(\App\Models\SupportBehaviorObservation::whereKey($shadow->id)->count() === 0 && DB::table('jobs')->count() === 1,'HTTP path only enqueue; no shadow before worker');
drainShadowQueue();
$out = race('customer-observation',$shadow->id,[$shadowBuyer->id,$shadowBuyer->id],[(string)Str::uuid(),(string)Str::uuid()]);
check($out[0] !== $out[1] && str_starts_with($out[0],'observed:') && str_starts_with($out[1],'observed:'),'two independent customer messages committed');
check(DB::table('jobs')->count() === 1,'one optional pending job across independent processes');
drainShadowQueue();
$shadow->refresh();
$observation=\App\Models\SupportBehaviorObservation::whereKey($shadow->id)->sole();
check($observation->message_id <= $shadow->last_customer_id && $shadow->messages()->count() === 3,'at most one optional snapshot under concurrent messages');
if ($observation->message_id !== $shadow->last_customer_id) {
    check(app(\App\Services\SupportChat\BehaviorObservation::class)->moderatorSummary($shadow,$actor[0]) === null,'busy or stale observation invisible');
}
// После возможного пропуска занятого/устаревшего задания следующее спокойное сообщение даёт актуальный снимок.
app(Conversations::class)->customerMessage($shadow->id,$shadowBuyer->id,'unused','Новый вопрос после параллельной проверки',(string)Str::uuid());
drainShadowQueue();
$shadow->refresh(); $observation=$observation->fresh();
check($observation->message_id === $shadow->last_customer_id && $shadow->messages()->count() === 4,'fresh observation after contention');
$older = $shadow->messages()->oldest('id')->value('id');
DB::transaction(fn()=>app(\App\Services\SupportChat\BehaviorObservation::class)->afterCustomerMessage($shadow->id,(int)$older,12,12,false));
drainShadowQueue();
check($observation->fresh()->message_id === $shadow->last_customer_id,'delayed older observation cannot replace latest');
$nonce=(string)Str::uuid();
$out=race('customer-observation',$shadow->id,[$shadowBuyer->id,$shadowBuyer->id],[$nonce,$nonce]);
drainShadowQueue();
check($out[0] === $out[1] && $shadow->messages()->count() === 5 && \App\Models\SupportBehaviorObservation::whereKey($shadow->id)->count() === 1,'customer replay exactly one message and at most one snapshot');
check($shadow->fresh()->moderation_state === 'normal' && $shadow->moderationActions()->count() === 0,'shadow leaves ordinary F01 routing and decisions untouched');
check(\App\Models\StaffNotificationEvent::where('type',\App\Services\StaffNotifications\SupportMessageEvent::CODE)->where('payload->conversation_id',$shadow->id)->count() === 4,'customer notifications exactly once despite shadow');

$next=app(Conversations::class)->customerMessage($shadow->id,$shadowBuyer->id,'unused','После восстановления',(string)Str::uuid());
$barrier=tempnam(sys_get_temp_dir(),'shadow-lock-'); $worker=null;
try {
    DB::transaction(function () use ($shadow,$barrier,&$worker): void {
        SupportConversation::query()->lockForUpdate()->findOrFail($shadow->id);
        $worker=new Process([PHP_BINARY,__FILE__,'observation-worker',(string)$shadow->id,'0','none',$barrier,'0']);
        $worker->setTimeout(10)->start(); awaitFiles([$barrier.'.0.ready']); touch($barrier.'.go');
        $worker->wait(); check($worker->isSuccessful() && $worker->getOutput()==='bounded','busy observation worker bounded and session timeout restored');
    });
} finally { if ($worker?->isRunning()) $worker->stop(); foreach(glob($barrier.'*') as $file) unlink($file); }
check($shadow->fresh()->last_customer_id===$next->id && \App\Models\SupportBehaviorObservation::whereKey($shadow->id)->sole()->message_id!==$next->id,'busy worker leaves committed chat and old snapshot invisible');
app(Conversations::class)->customerMessage($shadow->id,$shadowBuyer->id,'unused','Ещё вопрос',(string)Str::uuid());
drainShadowQueue();
check(\App\Models\SupportBehaviorObservation::whereKey($shadow->id)->sole()->message_id===$shadow->fresh()->last_customer_id,'observation recovers after busy worker');
echo 'CUSTOMER_SUPPORT_F02_MYSQL_PASS'.PHP_EOL;
if (! $f02Only) {
    // F03: same and conflicting confirmed labels; ordinary state and legacy statistics remain unchanged.
    $curated = app(Conversations::class)->start($shadowBuyer->id,'unused','Синтетическая консультация',(string)Str::uuid())->fresh();
    drainShadowQueue();
    $legacyVersion = \App\Models\SupportClassifierState::find(1)?->version;
    $out = race('dataset-label',$curated->id,[$actor[0]->id,$actor[1]->id],['product','product']);
    check($out === ['labeled','labeled'] && $curated->datasetSample()->count() === 1
        && $curated->moderationActions()->where('action','dataset_label')->count() === 1,'F03 same manual annotation exactly once');
    $partition = $curated->datasetSample()->firstOrFail()->partition;
    $out = race('dataset-correct',$curated->id,[$actor[0]->id,$actor[1]->id],['order','delivery']);
    check(count(array_filter($out,fn($value)=>$value === 'labeled')) === 1 && in_array('stale',$out,true)
        && $curated->datasetSample()->firstOrFail()->revision === 2 && $curated->moderationActions()->where('action','dataset_label')->count() === 2,
        'F03 simultaneous conflicting correction one accepted');
    check($curated->datasetSample()->firstOrFail()->partition === $partition && $curated->fresh()->moderation_state === 'normal'
        && $curated->trainingSample()->count() === 0 && \App\Models\SupportClassifierState::find(1)?->version === $legacyVersion,
        'F03 frozen group and no change to legacy classifier/routing');
    // An independent writer with the form's old cursor overlaps a manager reply.
    check(DB::table('jobs')->count() === 0, 'F03 existing fixture queue empty before new context');
    $contextRow = app(Conversations::class)->start($shadowBuyer->id,'unused','Синтетическое продолжение',(string)Str::uuid())->fresh();
    check(DB::table('jobs')->count() === 1, 'F03 new context owns one optional pending observation');
    drainShadowQueue();
    check(DB::table('jobs')->count() === 0
        && \App\Models\SupportBehaviorObservation::whereKey($contextRow->id)->sole()->message_id === $contextRow->last_customer_id,
        'F03 new context observation processed before independent HTTP fixture');
    $context = $contextRow->last_customer_id;
    $barrier = tempnam(sys_get_temp_dir(), 'customer-race-'); $worker = null;
    try {
        DB::transaction(function () use ($contextRow, $context, $actor, $barrier, &$worker): void {
            app(Conversations::class)->managerMessage($contextRow->id, $actor[0], 'Синтетический ответ оператора', (string)Str::uuid());
            // Outer transaction keeps the conversation row locked until the independent worker attempts its old form.
            $worker = new Process([PHP_BINARY, __FILE__, 'dataset-stale-manager', (string)$contextRow->id,
                (string)$actor[1]->id, (string)$context, $barrier, '0']);
            $worker->setTimeout(20)->start(); awaitFiles([$barrier.'.0.ready']); touch($barrier.'.go');
            awaitFiles([$barrier.'.attempting']);
        });
        $worker->wait();
        check($worker->isSuccessful() && $worker->getOutput()==='stale'
            && $contextRow->fresh()->last_manager_id > $context
            && $contextRow->datasetSample()->count() === 0
            && $contextRow->moderationActions()->where('action','dataset_label')->count() === 0,
            'F03 old context rejected after concurrent manager transaction commits');
    } finally { if ($worker?->isRunning()) $worker->stop(); foreach(glob($barrier.'*') as $file) unlink($file); }
    // MySQL DDL is a real separate operation, not part of a PHPUnit rollback transaction.
    $legacyBefore = \App\Models\SupportClassifierState::findOrFail(1)->statistics;
    $legacyAuditBefore = \App\Models\SupportModerationAction::where('action','!=','dataset_label')->count();
    $migration = require database_path('migrations/2026_12_25_090000_create_support_dataset_samples.php');
    $migration->down();
    check(!\Illuminate\Support\Facades\Schema::hasTable('support_dataset_samples') && !\App\Models\SupportClassifierState::find(2)
        && \App\Models\SupportClassifierState::findOrFail(1)->statistics === $legacyBefore
        && \App\Models\SupportModerationAction::where('action','!=','dataset_label')->count() === $legacyAuditBefore
        && \App\Models\SupportModerationAction::where('action','dataset_label')->count() === 0,'F03 real MySQL rollback preserves legacy');
    $migration->up();
    check(\Illuminate\Support\Facades\Schema::hasTable('support_dataset_samples') && \App\Models\SupportDatasetSample::count() === 0
        && in_array('support_dataset_partition_expiry_idx',array_column(\Illuminate\Support\Facades\Schema::getIndexes('support_dataset_samples'),'name'),true),
        'F03 real MySQL reapply with portable index');
    echo 'CUSTOMER_SUPPORT_MYSQL_RACE_PASS'.PHP_EOL;
}
