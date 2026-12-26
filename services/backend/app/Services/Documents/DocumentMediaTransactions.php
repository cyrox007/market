<?php

namespace App\Services\Documents;

use Illuminate\Database\Connection;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/** Coordinates only SiteDocument media with the owning DB transaction/savepoints. */
final class DocumentMediaTransactions
{
    /** @var array<int, list<array{level:int,media:Media,created:bool}>> */
    private array $pending = [];

    public function created(Media $media): void
    {
        $this->record($media, true);
    }

    public function deleted(Media $media): void
    {
        $this->record($media, false);
    }

    private function record(Media $media, bool $created): void
    {
        $connection = $media->getConnection();
        $level = $connection->transactionLevel();
        if ($level === 0) {
            throw new \LogicException('A document media filesystem mutation requires an active transaction.');
        }
        $this->pending[spl_object_id($connection)][] = ['level' => $level, 'media' => clone $media, 'created' => $created];
    }

    public function committed(Connection $connection): void
    {
        $key = spl_object_id($connection);
        if (! isset($this->pending[$key])) { return; }
        $level = $connection->transactionLevel();
        if ($level > 0) {
            // A committed savepoint is still reversible by its parent. Retain
            // both kinds of filesystem intent until real root COMMIT/ROLLBACK.
            foreach ($this->pending[$key] as &$entry) {
                $entry['level'] = min($entry['level'], $level);
            }
            unset($entry);
            return;
        }
        $entries = $this->pending[$key];
        unset($this->pending[$key]);
        foreach ($entries as $entry) {
            if (! $entry['created']) { $this->removeUnreferenced($entry['media']); }
        }
    }

    public function rolledBack(Connection $connection): void
    {
        $key = spl_object_id($connection);
        if (! isset($this->pending[$key])) { return; }
        $level = $connection->transactionLevel();
        $entries = $this->pending[$key];
        unset($this->pending[$key]);
        foreach ($entries as $entry) {
            if ($entry['level'] <= $level) {
                $this->pending[$key][] = $entry;
            } elseif ($entry['created']) {
                // The old deleted row is restored by the DB. Only candidates
                // inserted in the discarded transaction may lose their bytes.
                $this->removeUnreferenced($entry['media']);
            }
        }
    }

    private function removeUnreferenced(Media $media): void
    {
        try {
            // Never delete a referenced row's bytes, even if a cleanup is
            // repeated or a test DB reuses a rolled-back identifier. New file
            // directories are also unique independently of numeric row IDs.
            if ($media->newQuery()->useWritePdo()->whereKey($media->getKey())->exists()) { return; }
            app(Filesystem::class)->removeAllFiles($media);
        } catch (Throwable $error) {
            // A cleanup failure must not mask a rollback or turn a committed
            // operation into a reported failure. An inaccessible orphan is
            // safer than removing a file whose ownership cannot be checked.
            report($error);
        }
    }
}
