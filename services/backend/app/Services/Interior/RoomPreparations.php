<?php

namespace App\Services\Interior;

use App\Jobs\PrepareInteriorRoom;
use App\Models\InteriorRoomPreparation as Preparation;
use App\Models\User;
use App\Services\Interior\Generation\GenerationConfiguration;
use App\Services\Product\CatalogVisualizationReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RoomPreparations
{
    public function __construct(private readonly CatalogVisualizationReference $references, private readonly GenerationConfiguration $configuration) {}

    public function create(int $owner, string $key, array $selection, array $photo): Preparation
    {
        $keyHash = hash('sha256', $key);
        $fingerprint = hash('sha256', json_encode([$selection['product_id'], $selection['media_id'], $selection['reference_sha256'], $selection['consent_version'], $photo['sha256']], JSON_THROW_ON_ERROR));
        $row = DB::transaction(function () use ($owner, $keyHash, $fingerprint, $selection, $photo): Preparation {
            // Serialize quotas and idempotency across every authenticated session of this owner.
            User::query()->whereKey($owner)->lockForUpdate()->firstOrFail();
            $existing = Preparation::query()->where('user_id', $owner)->where('key_hash', $keyHash)->lockForUpdate()->first();
            if ($existing) {
                abort_unless(hash_equals($existing->fingerprint, $fingerprint), 409, 'Ключ уже использован для другой подготовки.');
                abort_if($existing->expires_at->isPast() || $existing->status === 'cancelled', 410, 'Подготовка удалена или истекла.');

                return $existing;
            }
            // Include expired and failed-cleanup files until physical pruning succeeds.
            $active = Preparation::query()->where('user_id', $owner)->where(fn ($q) => $q->where('status', '!=', 'cancelled')->orWhere('cleanup_pending', true))->count();
            $daily = Preparation::query()->where('user_id', $owner)->where('created_at', '>', now()->subDay())->count();
            abort_if($active >= 3 || $daily >= 5, 429, 'Лимит подготовки фотографий исчерпан.');
            $this->assertReference($selection);

            return Preparation::create([
                'id' => (string) Str::uuid(), 'user_id' => $owner, 'key_hash' => $keyHash, 'fingerprint' => $fingerprint,
                'product_id' => $selection['product_id'], 'media_id' => $selection['media_id'], 'reference_sha256' => $selection['reference_sha256'],
                'room_sha256' => $photo['sha256'], 'room_width' => $photo['width'], 'room_height' => $photo['height'], 'room_bytes' => strlen($photo['bytes']),
                'generation_scope' => $selection['consent_version'] === $this->configuration->consentVersion() ? ($this->configuration->settings()['consent_scope'] ?? null) : null,
                'consent_version' => $selection['consent_version'], 'consented_at' => now(), 'status' => 'uploading', 'expires_at' => now()->addDay(),
            ]);
        });
        // Persist the row first: even a crash during file write leaves a bounded, cleanable UUID.
        $publish = DB::transaction(function () use ($row, $owner, $photo): bool {
            $locked = Preparation::query()->where('user_id', $owner)->whereKey($row->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->expires_at->isPast() || $locked->status === 'cancelled', 410);
            if ($locked->status !== 'uploading') {
                return false;
            }
            abort_unless(config('filesystems.disks.local.driver') === 'local', 503);
            abort_unless(Storage::disk('local')->put($locked->privatePath(), $photo['bytes'], ['visibility' => 'private']), 503, 'Не удалось сохранить фото.');
            $locked->update(['status' => 'queued', 'dispatch_attempts' => 1, 'next_dispatch_at' => now()->addMinutes(5)]);

            return true;
        });
        if ($publish) {
            $this->dispatch($row->id);
        }

        return $row->fresh();
    }

    /** Strict current media ID and content digest; no substitution for an unavailable SKU. */
    private function assertReference(array $selection): void
    {
        try {
            $data = $this->references->resolve((int) $selection['product_id']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $data = ['references' => []];
        }
        foreach ($data['references'] as $candidate) {
            if ($candidate['media_id'] === (int) $selection['media_id'] && hash_equals($candidate['sha256'], $selection['reference_sha256'])) {
                return;
            }
        }
        throw ValidationException::withMessages(['reference_sha256' => 'Фото выбранного товара отсутствует или изменилось. Выберите его заново.']);
    }

    public function prepare(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $row = Preparation::query()->whereKey($id)->lockForUpdate()->first();
            if (! $row || $row->status !== 'queued' || $row->user_id === null || $row->expires_at->isPast()) {
                return;
            }
            if (config('interior_visualization.enabled') !== true) {
                return;
            }
            $failure = null;
            try {
                $this->assertReference($row->only(['product_id', 'media_id', 'reference_sha256']));
            } catch (ValidationException) {
                $failure = 'reference_changed';
            }
            if (! $failure && $this->photoBytes($row) === null) {
                $failure = 'room_missing_or_changed';
            }
            // Local input preparation is not a generated result. Only explicit scoped external consent can queue generation.
            $generation = ! $failure && $row->generation_scope && $row->generation_scope === ($this->configuration->settings()['consent_scope'] ?? null) && $row->consent_version === $this->configuration->consentVersion();
            $row->update(['status' => $failure ? 'failed' : 'prepared', 'failure_code' => $failure, 'next_dispatch_at' => null,
                'generation_status' => $generation ? 'queued' : ($row->generation_scope ? 'failed' : null), 'generation_next_at' => $generation ? now() : null]);
        });
    }

    /** Restore only this owner's still accessible projects for the exact displayed SKU. */
    public function ownedForProduct(int $owner, int $productId): \Illuminate\Database\Eloquent\Collection
    {
        return Preparation::query()->where('user_id', $owner)->where('product_id', $productId)->where('expires_at', '>', now())
            ->where(fn ($q) => $q->where('status', '!=', 'cancelled')->orWhere('cleanup_pending', true))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(5)->get();
    }

    public function owned(int $owner, string $id): Preparation
    {
        return Preparation::query()->where('user_id', $owner)->whereKey($id)->where('expires_at', '>', now())->firstOrFail();
    }

    public function preview(int $owner, string $id): string
    {
        return DB::transaction(function () use ($owner, $id): string {
            $row = Preparation::query()->where('user_id', $owner)->whereKey($id)->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            abort_if(in_array($row->status, ['uploading', 'cancelled'], true), 404);
            $bytes = $this->photoBytes($row);
            abort_if($bytes === null, 404);

            return $bytes;
        });
    }

    public function photoBytes(Preparation $row): ?string
    {
        return $this->verifiedBytes($row->privatePath(), (int) $row->room_bytes, $row->room_sha256);
    }

    public function result(int $owner, string $id): string
    {
        return DB::transaction(function () use ($owner, $id): string {
            $row = Preparation::query()->where('user_id', $owner)->whereKey($id)->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            abort_unless($row->status === 'prepared' && $row->generation_status === 'completed', 404);
            $bytes = $this->verifiedBytes($row->resultPath(), (int) $row->result_bytes, (string) $row->result_sha256);
            abort_if($bytes === null, 404);

            return $bytes;
        });
    }

    /** Caller holds the project row lock. Publish only after reading back the exact stored bytes. */
    public function storeVerifiedResult(Preparation $row, #[\SensitiveParameter] array $result): bool
    {
        if (config('filesystems.disks.local.driver') !== 'local') {
            return false;
        }
        try {
            $disk = Storage::disk('local');
            if ($disk->put($row->resultPath(), $result['bytes'], ['visibility' => 'private'])
                && $this->verifiedBytes($row->resultPath(), strlen($result['bytes']), $result['sha256']) !== null) {
                return true;
            }
            $disk->delete($row->resultPath());
        } catch (\Throwable) {
            // Access remains closed; TTL cleanup owns any interrupted/partial private file.
        }

        return false;
    }

    private function verifiedBytes(string $relative, int $length, string $digest): ?string
    {
        if (config('filesystems.disks.local.driver') !== 'local') {
            return null;
        }
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $path = realpath($disk->path($relative));
        if ($root === false || $path === false || ! str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR) || ! is_file($path)
            || $length < 1 || $length > 8 * 1024 * 1024 || @filesize($path) !== $length) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, $length + 1);

        return is_string($bytes) && strlen($bytes) === $length && hash_equals($digest, hash('sha256', $bytes)) ? $bytes : null;
    }

    public function cancel(int $owner, string $id): bool
    {
        return DB::transaction(function () use ($owner, $id): bool {
            $row = Preparation::query()->where('user_id', $owner)->whereKey($id)->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            // Revoke access first within the same row lock as preparation/preview.
            $row->update(['status' => 'cancelled', 'next_dispatch_at' => null, 'generation_next_at' => null, 'generation_dispatch_token' => null, 'cleanup_pending' => true]);
            $removed = $this->removeFile($row);
            if ($removed) {
                $row->update(['cleanup_pending' => false]);
            }

            return $removed;
        });
    }

    private function removeFile(Preparation $row): bool
    {
        try {
            if (config('filesystems.disks.local.driver') !== 'local') {
                return false;
            }
            $disk = Storage::disk('local');

            $removed = true;
            foreach ([$row->privatePath(), $row->resultPath()] as $path) {
                if ($disk->exists($path) && (! $disk->delete($path) || $disk->exists($path))) {
                    $removed = false;
                }
            }

            return $removed;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Bounded TTL, orphan-owner and failed deletion recovery, including when pilot is OFF. */
    public function prune(): int
    {
        $ids = Preparation::query()->where(fn ($q) => $q->where('expires_at', '<=', now())->orWhereNull('user_id')->orWhere('cleanup_pending', true))->orderBy('updated_at')->orderBy('expires_at')->limit(100)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id): int {
                $row = Preparation::query()->whereKey($id)->lockForUpdate()->first();
                if (! $row) {
                    return 0;
                }
                $expired = $row->expires_at->lte(now()) || $row->user_id === null;
                if (! $expired && ! $row->cleanup_pending) {
                    return 0;
                }
                if (! $this->removeFile($row)) {
                    $row->touch();

                    return 0;
                }
                if ($expired) {
                    $row->delete();
                } else {
                    $row->update(['cleanup_pending' => false]);
                }

                return 1;
            });
        }

        return $count;
    }

    /** Recover lost publications with a bounded attempt ledger; duplicate jobs are harmless. */
    public function dispatchPending(): void
    {
        if (config('interior_visualization.enabled') !== true) {
            return;
        }
        $ids = Preparation::query()->where('status', 'queued')->whereNotNull('user_id')->where('expires_at', '>', now())->where('next_dispatch_at', '<=', now())->orderBy('next_dispatch_at')->limit(20)->pluck('id');
        foreach ($ids as $id) {
            $publish = DB::transaction(function () use ($id): bool {
                $row = Preparation::query()->whereKey($id)->lockForUpdate()->first();
                if (! $row || $row->status !== 'queued' || $row->user_id === null || $row->expires_at->isPast() || ! $row->next_dispatch_at?->lte(now())) {
                    return false;
                }
                if ($row->dispatch_attempts >= 3) {
                    $row->update(['status' => 'failed', 'failure_code' => 'queue_unavailable', 'next_dispatch_at' => null]);

                    return false;
                }
                $row->update(['dispatch_attempts' => $row->dispatch_attempts + 1, 'next_dispatch_at' => now()->addMinutes(5)]);

                return true;
            });
            if ($publish) {
                $this->dispatch($id);
            }
        }
    }

    private function dispatch(string $id): void
    {
        try {
            PrepareInteriorRoom::dispatch($id);
        } catch (\Throwable $e) {
            logger()->warning('interior_preparation_dispatch_failed', ['failure_type' => $e::class]);
        }
    }
}
