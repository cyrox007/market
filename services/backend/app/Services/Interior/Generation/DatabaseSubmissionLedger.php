<?php

namespace App\Services\Interior\Generation;

use App\Models\InteriorRoomPreparation as Preparation;
use App\Services\Product\CatalogVisualizationReference;
use Illuminate\Support\Facades\DB;

final class DatabaseSubmissionLedger implements SubmissionLedger
{
    public function __construct(private readonly GenerationConfiguration $configuration, private readonly CatalogVisualizationReference $references) {}

    public function claim(string $attemptId, string $fingerprint, string $providerScope): bool
    {
        return DB::transaction(function () use ($attemptId, $fingerprint, $providerScope): bool {
            $c = $this->configuration->settings();
            $row = Preparation::query()->whereKey($attemptId)->lockForUpdate()->first();
            if (! $c || $c['provider_scope'] !== $providerScope || ! $row || $row->user_id === null || $row->expires_at->isPast()
                || $row->status !== 'prepared' || $row->generation_status !== 'submitting'
                || $row->generation_scope !== $c['consent_scope'] || $row->consent_version !== $this->configuration->consentVersion()) {
                return false;
            }
            if (DB::table('interior_generation_attempts')->where('id', $attemptId)->exists()) {
                return false;
            }
            // Validate current selected catalogue source again at the durable claim boundary.
            if ($this->references->bytesForSelection((int) $row->product_id, (int) $row->media_id, $row->reference_sha256) === null) {
                return false;
            }
            // Unique day/slot and UUID are the durable concurrency gates (UTC daily maximum; not a monetary quote).
            $day = now('UTC')->toDateString();
            for ($slot = 1; $slot <= $c['daily_limit']; $slot++) {
                if (DB::table('interior_generation_attempts')->insertOrIgnore([
                    'id' => $attemptId, 'fingerprint' => $fingerprint, 'provider_scope' => $providerScope,
                    'budget_day' => $day, 'budget_slot' => $slot, 'state' => 'claimed',
                    'created_at' => now(), 'updated_at' => now(),
                ]) === 1) {
                    return true;
                }
            }

            return false;
        }, 3);
    }

    public function finish(string $attemptId, array $result): void
    {
        DB::table('interior_generation_attempts')->where('id', $attemptId)->where('state', 'claimed')->update([
            'state' => ($result['state'] ?? null) === 'accepted' ? 'accepted' : 'unknown',
            'task_id' => ($result['state'] ?? null) === 'accepted' ? $result['task_id'] : null,
            'updated_at' => now(),
        ]);
    }

    public function result(string $attemptId, string $fingerprint): ?array
    {
        $row = DB::table('interior_generation_attempts')->where('id', $attemptId)->where('fingerprint', $fingerprint)->first();

        return $row?->state === 'accepted' ? ['state' => 'accepted', 'task_id' => $row->task_id] : ($row ? ['state' => 'unknown'] : null);
    }

    public function hasAcceptedTask(string $taskId, string $providerScope): bool
    {
        return DB::table('interior_generation_attempts')->where('state', 'accepted')->where('task_id', $taskId)->where('provider_scope', $providerScope)->exists();
    }

    public function hasClaim(string $id): bool
    {
        return DB::table('interior_generation_attempts')->where('id', $id)->exists();
    }

    public function acceptedFor(string $id, string $scope): ?string
    {
        return DB::table('interior_generation_attempts')->where('id', $id)->where('provider_scope', $scope)->where('state', 'accepted')->value('task_id');
    }

    public function prune(): void
    {
        // Keep the entire daily budget and recovery window, independent of photo owner/deletion.
        $ids = DB::table('interior_generation_attempts')->where('created_at', '<', now()->subDays(7))->orderBy('created_at')->limit(100)->pluck('id');
        DB::table('interior_generation_attempts')->whereIn('id', $ids)->delete();
    }
}
