<?php

namespace App\Services\Interior\Generation;

use App\Jobs\GenerateInteriorRoom;
use App\Models\InteriorRoomPreparation as Preparation;
use App\Services\Interior\RoomPhoto;
use App\Services\Interior\RoomPreparations;
use App\Services\Product\CatalogVisualizationReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class RoomGeneration
{
    public function __construct(private readonly GenerationConfiguration $configuration, private readonly DatabaseSubmissionLedger $ledger,
        private readonly ImageProviderTransport $transport, private readonly ResultImageDownloader $downloader,
        private readonly RoomPreparations $preparations, private readonly RoomPhoto $normalizer,
        private readonly CatalogVisualizationReference $references) {}

    /** Bounded delivery recovery; no worker receives photo bytes, a provider token or a URL in its job payload. */
    public function dispatchPending(): void
    {
        $c = $this->configuration->settings();
        if (! $c) {
            return;
        }
        $ids = Preparation::query()->whereIn('generation_status', ['queued', 'submitting', 'accepted'])
            ->where('status', 'prepared')->whereNotNull('user_id')->where('expires_at', '>', now())->where('generation_next_at', '<=', now())
            ->orderBy('generation_next_at')->limit(20)->pluck('id');
        foreach ($ids as $id) {
            $token = DB::transaction(function () use ($id, $c): ?string {
                $row = Preparation::query()->whereKey($id)->lockForUpdate()->first();
                if (! $row || ! $row->generation_next_at?->lte(now()) || ! in_array($row->generation_status, ['queued', 'submitting', 'accepted'], true)) {
                    return null;
                }
                if (! $this->active($row, $c)) {
                    $row->update(['generation_status' => $row->generation_status === 'queued' ? 'failed' : 'unknown', 'generation_next_at' => null, 'generation_dispatch_token' => null]);

                    return null;
                }
                if ($row->generation_dispatch_attempts >= 3) {
                    $row->update(['generation_status' => $row->generation_status === 'queued' ? 'failed' : 'unknown', 'generation_next_at' => null, 'generation_dispatch_token' => null]);

                    return null;
                }
                $token = (string) Str::uuid();
                $row->update(['generation_dispatch_token' => $token, 'generation_dispatch_attempts' => $row->generation_dispatch_attempts + 1, 'generation_next_at' => now()->addMinutes(3)]);

                return $token;
            });
            if ($token) {
                try {
                    GenerateInteriorRoom::dispatch($id, $token);
                } catch (Throwable) {
                    logger()->warning('interior_generation_dispatch_failed');
                }
            }
        }
    }

    public function run(string $id, string $token): void
    {
        $c = $this->configuration->settings();
        if (! $c) {
            return;
        }
        $row = DB::transaction(function () use ($id, $token, $c): ?Preparation {
            $row = Preparation::query()->whereKey($id)->lockForUpdate()->first();
            if (! $this->active($row, $c) || $row->generation_dispatch_token !== $token) {
                return null;
            }
            $previous = $row->generation_status;
            $row->update([
                'generation_status' => $previous === 'queued' ? 'submitting' : $previous,
                'generation_dispatch_token' => null, 'generation_dispatch_attempts' => 0,
                // Exceeds the worker timeout. If process dies, scheduler can recover only the accepted task.
                'generation_next_at' => now()->addMinutes(2),
                'generation_polls' => $row->generation_polls + ($previous === 'accepted' ? 1 : 0),
            ]);
            $row->setAttribute('previous_generation_status', $previous);

            return $row;
        });
        if (! $row) {
            return;
        }
        $state = 'unknown';
        $result = null;
        try {
            $adapter = new QwenImageAdapter($this->transport, $this->ledger, $c['workspace'], $c['region'], $c['model'], $c['adapter_profile']);
            if ($row->previous_generation_status === 'queued') {
                $room = $this->preparations->photoBytes($row);
                $product = $this->references->bytesForSelection((int) $row->product_id, (int) $row->media_id, $row->reference_sha256);
                // No automatic transmission if either exact source changed or full bounded decode fails.
                $state = 'failed';
                if ($room !== null && $product !== null) {
                    $reference = $this->normalizer->normalizeBytes($product);
                    $roomImage = new GenerationImage($room);
                    $productImage = new GenerationImage($reference['bytes']);
                    $state = 'unknown';
                    $answer = $adapter->submit($id, $roomImage, $productImage);
                    $state = ($answer['state'] ?? null) === 'accepted' ? 'accepted' : ($this->ledger->hasClaim($id) ? 'unknown' : 'failed');
                }
            } elseif ($row->previous_generation_status === 'submitting') {
                // A worker might have died after HTTP POST but before saving the local state. Never POST again.
                $state = $this->ledger->acceptedFor($id, $c['provider_scope']) ? 'accepted' : 'unknown';
            } elseif ($row->generation_polls <= 15 && ($task = $this->ledger->acceptedFor($id, $c['provider_scope']))) {
                $poll = $adapter->poll($task);
                $state = match ($poll->state) {
                    'pending','running','unknown' => $row->generation_polls < 15 ? 'accepted' : 'unknown',
                    'failed','cancelled' => 'failed', default => 'unknown',
                };
                if ($poll->state === 'succeeded' && $poll->resultLocator() && $this->active(Preparation::find($id), $c)) {
                    // Scoped consent/destination checked by downloader; normalize the downloaded bytes before publishing.
                    $raw = $this->downloader->download($poll->resultLocator());
                    if ($raw !== null) {
                        $result = $this->normalizer->normalizeBytes($raw);
                        $state = 'completed';
                    } else {
                        $state = $row->generation_polls < 15 ? 'accepted' : 'unknown';
                    }
                }
            }
        } catch (Throwable) {
            // No raw exception, request/response, URL, image bytes, customer details or credential in logs.
            // Preserve a definite local validation failure; ambiguous transport remains UNKNOWN.
        }
        DB::transaction(function () use ($id, $row, $state, $result, $c): void {
            $current = Preparation::query()->whereKey($id)->lockForUpdate()->first();
            // Cancel/delete/TTL, changed runtime config or replacement dispatcher invalidates publication.
            if (! $this->active($current, $c) || $current->generation_status !== $row->generation_status
                || $current->generation_polls !== $row->generation_polls || $current->generation_dispatch_token !== null
                || $current->generation_next_at?->ne($row->generation_next_at)) {
                return;
            }
            if ($state === 'completed') {
                if ($result === null || config('filesystems.disks.local.driver') !== 'local' || ! Storage::disk('local')->put($current->resultPath(), $result['bytes'], ['visibility' => 'private'])) {
                    $current->update(['generation_status' => 'unknown', 'generation_next_at' => null]);

                    return;
                }
                $current->update(['result_sha256' => $result['sha256'], 'result_bytes' => strlen($result['bytes'])]);
            }
            $current->update(['generation_status' => $state, 'generation_next_at' => $state === 'accepted' ? now()->addMinute() : null]);
        });
    }

    private function active(?Preparation $row, array $c): bool
    {
        return $row && $row->user_id !== null && $row->status === 'prepared' && ! $row->expires_at->isPast()
            && $row->generation_scope === $c['consent_scope'] && $row->generation_scope === ($this->configuration->settings()['consent_scope'] ?? null)
            && $row->consent_version === $this->configuration->consentVersion()
            && in_array($row->generation_status, ['queued', 'submitting', 'accepted'], true);
    }
}
