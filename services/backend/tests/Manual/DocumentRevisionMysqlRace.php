<?php

// Real concurrent processes. Run only on a fresh isolated CI database.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Page\DocumentCategory;
use App\Models\Page\SiteDocument;
use App\Models\Settings\ContactSettings;
use App\Models\User;
use App\Services\Documents\DocumentRevisions;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

final class DocumentRevisionRaceFailure extends RuntimeException {}

// A standalone Laravel bootstrap can render an uncaught exception without a
// failing process exit. This fixture must never report success on that path.
set_exception_handler(static function (Throwable $error): never {
    $detail = $error instanceof DocumentRevisionRaceFailure ? $error->getMessage() : get_class($error);
    fwrite(STDERR, 'LEGAL_DOCUMENT_REVISION_RACE_ERROR '.$detail."\n");
    exit(1);
});

function checkRace(bool $ok, string $message): void
{
    if (! $ok) { throw new DocumentRevisionRaceFailure($message); }
}

$connection = DB::connection();
checkRace(getenv('CI') === 'true' && app()->environment('testing') && $connection->getDriverName() === 'mysql'
    && $connection->getConfig('host') === '127.0.0.1' && in_array($connection->getDatabaseName(), ['activity_audit_ci', 'legal_settings_ci'], true)
    && (string) DB::selectOne('SELECT DATABASE() AS db')->db === $connection->getDatabaseName()
    && $connection->transactionLevel() === 0 && empty($connection->getConfig('url')), 'Isolated CI database required');
Http::preventStrayRequests();
Queue::fake();
DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
checkRace(strtoupper((string) DB::selectOne('SELECT @@transaction_isolation AS isolation_level')->isolation_level) === 'REPEATABLE-READ', 'MySQL REPEATABLE READ profile required');
// Separate synthetic media root, shared only by the two test processes.
$mediaRoot = getenv('MARKET_DOCUMENT_RACE_MEDIA_ROOT');
if (($argv[1] ?? null) !== '--worker') {
    $mediaRoot = storage_path('framework/testing/document-race-'.bin2hex(random_bytes(12)));
}
checkRace(is_string($mediaRoot) && str_starts_with($mediaRoot, storage_path('framework/testing/document-race-')), 'Isolated media root required');
config(['filesystems.disks.local.root' => $mediaRoot]);
Storage::forgetDisk('local');

function awaitSignal(string $path): void
{
    $until = microtime(true) + 10;
    while (microtime(true) < $until) {
        clearstatcache(true, $path);
        if (is_file($path)) { return; }
        usleep(20000);
    }
    throw new DocumentRevisionRaceFailure('Timed out waiting for isolated worker barrier');
}

if (($argv[1] ?? null) === '--worker') {
    [$mode, $id, $actorId, $barrier] = array_slice($argv, 2);
    $draft = SiteDocument::findOrFail((int) $id);
    $actor = User::findOrFail((int) $actorId);
    $file = $mode === 'stale-media' ? $draft->file() : null;
    echo 'READY '.DB::selectOne('SELECT CONNECTION_ID() AS id')->id."\n";
    flush();
    awaitSignal($barrier.'-go');
    try {
        if ($mode === 'stale-edit') {
            // Deliberately use the real model loaded before publication.
            $draft->update(['body' => 'SYNTHETIC illegal stale edit']);
            echo "EDIT_SAVED\n";
        } elseif ($mode === 'stale-media') {
            checkRace($file !== null, 'Synthetic media not found');
            DB::transaction(fn () => $file->delete());
            echo "MEDIA_DELETED\n";
        } elseif ($mode === 'publish') {
            $published = app(DocumentRevisions::class)->publish($draft, $actor);
            echo 'PUBLISHED '.$published->content_sha256."\n";
        } else {
            checkRace(in_array($mode, ['edit-commit', 'edit-rollback', 'edit-media-commit', 'edit-media-rollback'], true), 'Unexpected worker mode');
            DB::beginTransaction();
            try {
                $draft->update(['body' => 'SYNTHETIC edited draft']);
                if (in_array($mode, ['edit-media-commit', 'edit-media-rollback'], true)) {
                    $candidate = $draft->addMediaFromString("%PDF-1.4\nREPLACED SYNTHETIC\n%%EOF\n")->usingFileName('replacement.pdf')->toMediaCollection('file', 'local');
                    echo 'CANDIDATE '.base64_encode($candidate->getPathRelativeToRoot())."\n";
                }
                echo "EDIT_LOCKED\n";
                flush();
                awaitSignal($barrier.'-release');
                in_array($mode, ['edit-rollback', 'edit-media-rollback'], true) ? DB::rollBack() : DB::commit();
            } finally {
                if (DB::transactionLevel() > 0) { DB::rollBack(); }
            }
            echo "EDIT_FINISHED\n";
        }
    } catch (ValidationException $error) {
        checkRace(in_array($mode, ['stale-edit', 'stale-media'], true) && isset($error->errors()['document']), 'Unexpected validation error');
        echo "STALE_EDITOR_REJECTED\n";
    }
    exit(0);
}

checkRace(count($argv) === 1 && SiteDocument::query()->whereNotNull('published_at')->count() === 0, 'Fresh isolated document revisions required');
$admin = User::factory()->create();
$admin->assignRole(Role::findOrCreate('admin', 'web'));
$category = DocumentCategory::create(['title' => 'SYNTHETIC race test', 'is_published' => true]);
// Every organization value used by the race is synthetic or null.
$settings = ContactSettings::getInstance();
$settings->update([...array_fill_keys(ContactSettings::ORGANIZATION_FIELDS, null), 'company_name' => 'SYNTHETIC company']);
$service = app(DocumentRevisions::class);
$workers = [];
$barriers = [];

function workerDiagnostic(Process $worker): string
{
    $error = $worker->getErrorOutput();
    $diagnostic = preg_match('/^LEGAL_DOCUMENT_REVISION_RACE_ERROR ([^\r\n]+)$/m', $error, $match) === 1
        ? substr($match[1], 0, 200) : 'no controlled worker error';
    return ' (exit '.($worker->getExitCode() ?? 'running').'; '.$diagnostic.')';
}

function awaitWorkerOutput(Process $worker, string $pattern, string $message): string
{
    $until = microtime(true) + 10;
    while (microtime(true) < $until) {
        $output = $worker->getOutput();
        if (preg_match($pattern, $output) === 1) { return $output; }
        if (! $worker->isRunning()) {
            throw new DocumentRevisionRaceFailure($message.workerDiagnostic($worker));
        }
        usleep(20000);
    }
    throw new DocumentRevisionRaceFailure($message);
}

function newWorker(string $mode, SiteDocument $draft, User $admin): array
{
    global $workers, $barriers, $mediaRoot;
    $barrier = sys_get_temp_dir().'/market-document-race-'.bin2hex(random_bytes(12));
    $barriers[] = $barrier;
    // Symfony Process's default environment filters getenv() through $_SERVER;
    // newly added putenv() keys are not reliably inherited. Pass this one
    // synthetic per-run path explicitly, leaving inherited CI config unchanged.
    $worker = new Process([PHP_BINARY, __FILE__, '--worker', $mode, (string) $draft->id, (string) $admin->id, $barrier], null, [
        'MARKET_DOCUMENT_RACE_MEDIA_ROOT' => $mediaRoot,
    ]);
    $worker->setTimeout(30);
    $worker->start();
    $workers[] = $worker;
    $ready = awaitWorkerOutput($worker, '/READY [0-9]+/', 'Worker did not establish its independent session');
    checkRace(preg_match('/READY ([0-9]+)/', $ready, $match) === 1, 'Missing worker connection ID');
    return [$worker, (int) $match[1], $barrier];
}

function awaitRowLock(Process $worker, int $connectionId): void
{
    // Same database account can observe its own server sessions. Do not use a
    // sleep as proof of concurrency: observe the actual SQL waiting on our lock.
    $until = microtime(true) + 8;
    while (microtime(true) < $until) {
        foreach (DB::select('SHOW FULL PROCESSLIST') as $process) {
            if ((int) $process->Id === $connectionId && is_string($process->Info)
                && preg_match('/(?:site_documents|document_categories)/i', $process->Info)
                && (str_contains(strtolower($process->Info), 'for update') || str_starts_with(strtolower($process->Info), 'update '))) {
                checkRace($worker->isRunning(), 'Worker finished without waiting on the revision lock');
                return;
            }
        }
        checkRace($worker->isRunning(), 'Worker exited before overlapping the revision lock');
        usleep(20000);
    }
    throw new DocumentRevisionRaceFailure('No concurrent revision SQL observed');
}

function assertPublished(SiteDocument $draft, string $body): void
{
    $row = $draft->fresh();
    checkRace($row->sealed && $row->is_published && $row->body === $body && DocumentRevisions::matchesContentHash($row), 'Published body/hash changed or mismatched');
    $request = Request::create('/api/v1/documents/'.$row->id.'/revision', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $response = app(Kernel::class)->handle($request);
    $json = json_decode($response->getContent(), true);
    checkRace($response->getStatusCode() === 200 && ($json['document']['body'] ?? null) === $body
        && ($json['document']['content_sha256'] ?? null) === $row->content_sha256, 'Public revision API not consistent with sealed hash');
}

try {
    // 1. Publication holds the real row lock. The editor has a stale model and
    // tries its update before publication commits; after commit it must reject.
    $draft = $category->documents()->create(['title' => 'SYNTHETIC publish first', 'document_kind' => 'offer', 'body' => 'SYNTHETIC original']);
    [$editor, $editorId, $editorBarrier] = newWorker('stale-edit', $draft, $admin);
    DB::beginTransaction();
    $published = $service->publish($draft, $admin);
    touch($editorBarrier.'-go');
    awaitRowLock($editor, $editorId);
    DB::commit();
    checkRace($editor->wait() === 0 && str_contains($editor->getOutput(), 'STALE_EDITOR_REJECTED')
        && ! str_contains($editor->getOutput(), 'EDIT_SAVED'), 'Stale editor was not rejected after concurrent publication'.workerDiagnostic($editor));
    assertPublished($draft, 'SYNTHETIC original');
    $historicalHash = $published->content_sha256;
    echo "LEGAL_DOCUMENT_RACE_PUBLISH_FIRST_PASS\n";

    // 2/3. Editor holds its transaction while publication starts; committed
    // edits are sealed, rolled-back edits are never included in the hash.
    foreach (['edit-commit' => 'privacy', 'edit-rollback' => 'cookies'] as $mode => $kind) {
        $draft = $category->documents()->create(['title' => 'SYNTHETIC edit first '.$mode, 'document_kind' => $kind, 'body' => 'SYNTHETIC original']);
        [$editor, $editorId, $editorBarrier] = newWorker($mode, $draft, $admin);
        touch($editorBarrier.'-go');
        awaitWorkerOutput($editor, '/EDIT_LOCKED/', 'Editor did not hold an open transaction');
        [$publisher, $publisherId, $publisherBarrier] = newWorker('publish', $draft, $admin);
        touch($publisherBarrier.'-go');
        awaitRowLock($publisher, $publisherId);
        touch($editorBarrier.'-release');
        checkRace($editor->wait() === 0 && str_contains($editor->getOutput(), 'EDIT_FINISHED'), 'Editor failed to resolve its transaction'.workerDiagnostic($editor));
        checkRace($publisher->wait() === 0 && str_contains($publisher->getOutput(), 'PUBLISHED '), 'Publisher failed after editor completed'.workerDiagnostic($publisher));
        assertPublished($draft, $mode === 'edit-commit' ? 'SYNTHETIC edited draft' : 'SYNTHETIC original');
        echo $mode === 'edit-commit' ? "LEGAL_DOCUMENT_RACE_EDIT_FIRST_COMMIT_PASS\n" : "LEGAL_DOCUMENT_RACE_EDIT_FIRST_ROLLBACK_PASS\n";
    }
    // The publication transaction starts while an editor's replacement is
    // uncommitted. Under REPEATABLE READ the preliminary category query can
    // see the old media row; publication must seal the new current file.
    $replacementDraft = $category->documents()->create(['title' => 'SYNTHETIC replacement race', 'document_kind' => 'marketing_consent', 'body' => 'SYNTHETIC original']);
    $originalBytes = "%PDF-1.4\nORIGINAL SYNTHETIC\n%%EOF\n";
    $newBytes = "%PDF-1.4\nREPLACED SYNTHETIC\n%%EOF\n";
    $oldFile = DB::transaction(fn () => $replacementDraft->addMediaFromString($originalBytes)->usingFileName('original.pdf')->toMediaCollection('file', 'local'));
    [$editor, $editorId, $editorBarrier] = newWorker('edit-media-commit', $replacementDraft, $admin);
    touch($editorBarrier.'-go');
    awaitWorkerOutput($editor, '/EDIT_LOCKED/', 'Replacement editor did not hold an open transaction');
    $oldPath = $oldFile->getPathRelativeToRoot();
    checkRace(Storage::disk('local')->get($oldPath) === $originalBytes, 'Old file was removed before replacement commit');
    [$publisher, $publisherId, $publisherBarrier] = newWorker('publish', $replacementDraft, $admin);
    touch($publisherBarrier.'-go');
    awaitRowLock($publisher, $publisherId);
    touch($editorBarrier.'-release');
    checkRace($editor->wait() === 0 && str_contains($editor->getOutput(), 'EDIT_FINISHED'), 'Replacement failed to commit'.workerDiagnostic($editor));
    checkRace($publisher->wait() === 0 && str_contains($publisher->getOutput(), 'PUBLISHED '), 'Publication did not read the committed replacement'.workerDiagnostic($publisher));
    assertPublished($replacementDraft, 'SYNTHETIC edited draft');
    $replacement = $replacementDraft->fresh();
    checkRace($replacement->sealed_media_id !== $oldFile->id && $replacement->file_sha256 === hash('sha256', $newBytes)
        && $replacement->file_sha256 !== hash('sha256', $originalBytes)
        && Storage::disk('local')->get($replacement->file()->getPathRelativeToRoot()) === $newBytes, 'Publication did not seal the current file bytes');
    checkRace(! Storage::disk('local')->exists($oldPath), 'Committed replacement did not clean its obsolete original');
    echo "LEGAL_DOCUMENT_RACE_REPLACEMENT_PASS\n";

    // A real editor writes replacement bytes then rolls back while the
    // publisher waits. The restored row must still refer to the original
    // bytes, and the discarded candidate must be cleaned without touching history.
    $rollbackDraft = $category->documents()->create(['title' => 'SYNTHETIC replacement rollback race', 'document_kind' => 'personal_data_consent', 'body' => 'SYNTHETIC original']);
    $rollbackOriginal = DB::transaction(fn () => $rollbackDraft->addMediaFromString($originalBytes)->usingFileName('original.pdf')->toMediaCollection('file', 'local'));
    $rollbackOriginalPath = $rollbackOriginal->getPathRelativeToRoot();
    [$editor, $editorId, $editorBarrier] = newWorker('edit-media-rollback', $rollbackDraft, $admin);
    touch($editorBarrier.'-go');
    $editorOutput = awaitWorkerOutput($editor, '/EDIT_LOCKED/', 'Rollback replacement editor did not hold an open transaction');
    checkRace(preg_match('/CANDIDATE ([A-Za-z0-9+\/=]+)/', $editorOutput, $candidateMatch) === 1, 'Missing candidate path');
    $candidatePath = base64_decode($candidateMatch[1], true);
    checkRace(is_string($candidatePath) && $candidatePath !== $rollbackOriginalPath
        && Storage::disk('local')->get($candidatePath) === $newBytes, 'Replacement candidate was not written');
    checkRace(Storage::disk('local')->get($rollbackOriginalPath) === $originalBytes, 'Original disappeared before rollback');
    [$publisher, $publisherId, $publisherBarrier] = newWorker('publish', $rollbackDraft, $admin);
    touch($publisherBarrier.'-go');
    awaitRowLock($publisher, $publisherId);
    touch($editorBarrier.'-release');
    checkRace($editor->wait() === 0 && str_contains($editor->getOutput(), 'EDIT_FINISHED'), 'Replacement rollback failed'.workerDiagnostic($editor));
    checkRace($publisher->wait() === 0 && str_contains($publisher->getOutput(), 'PUBLISHED '), 'Publication did not seal the restored original'.workerDiagnostic($publisher));
    assertPublished($rollbackDraft, 'SYNTHETIC original');
    $restored = $rollbackDraft->fresh();
    checkRace($restored->sealed_media_id === $rollbackOriginal->id && $restored->file_sha256 === hash('sha256', $originalBytes)
        && Storage::disk('local')->get($rollbackOriginalPath) === $originalBytes
        && ! Storage::disk('local')->exists($candidatePath), 'Restored original bytes/hash or orphan cleanup is wrong');
    // The previously committed file remains immutable and available.
    checkRace($replacement->fresh()->file_sha256 === hash('sha256', $newBytes)
        && Storage::disk('local')->get($replacement->file()->getPathRelativeToRoot()) === $newBytes, 'Separate sealed replacement changed');
    echo "LEGAL_DOCUMENT_RACE_REPLACEMENT_ROLLBACK_PASS\n";


    // A media mutation is subject to the same lock before metadata/filesystem effects.
    $mediaDraft = $category->documents()->create(['title' => 'SYNTHETIC media race', 'document_kind' => 'claims', 'body' => 'SYNTHETIC media body']);
    $bytes = "%PDF-1.4\n%%EOF\n";
    $file = DB::transaction(fn () => $mediaDraft->addMediaFromString($bytes)->usingFileName('synthetic.pdf')->toMediaCollection('file', 'local'));
    [$editor, $editorId, $editorBarrier] = newWorker('stale-media', $mediaDraft, $admin);
    DB::beginTransaction();
    $mediaPublished = $service->publish($mediaDraft, $admin);
    touch($editorBarrier.'-go');
    awaitRowLock($editor, $editorId);
    DB::commit();
    checkRace($editor->wait() === 0 && str_contains($editor->getOutput(), 'STALE_EDITOR_REJECTED')
        && ! str_contains($editor->getOutput(), 'MEDIA_DELETED'), 'Stale media deletion was not rejected'.workerDiagnostic($editor));
    assertPublished($mediaDraft, 'SYNTHETIC media body');
    checkRace($mediaPublished->fresh()->sealed_media_id === $file->id && $mediaPublished->file_sha256 === hash('sha256', $bytes)
        && Storage::disk('local')->get($file->getPathRelativeToRoot()) === $bytes, 'Published file or hash changed');
    echo "LEGAL_DOCUMENT_RACE_STALE_MEDIA_PASS\n";
    checkRace($published->fresh()->content_sha256 === $historicalHash && DocumentRevisions::matchesContentHash($published->fresh()), 'Historical revision changed');
    echo "LEGAL_DOCUMENT_REVISION_MYSQL_RACE_PASS\n";
} finally {
    if (DB::transactionLevel() > 0) { DB::rollBack(); }
    foreach ($barriers as $path) {
        foreach (['-go', '-release'] as $suffix) { if (is_file($path.$suffix)) { unlink($path.$suffix); } }
    }
    foreach ($workers as $worker) { if ($worker->isRunning()) { $worker->stop(0.5); } }
    if (is_dir($mediaRoot)) { app(\Illuminate\Filesystem\Filesystem::class)->deleteDirectory($mediaRoot); }
}
