<?php

namespace App\Services\Documents;

use App\Models\Order\OneClickLead;
use App\Models\Order\Order;
use App\Models\Page\LegalDocumentAcceptance;
use App\Models\Page\SiteDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Additive, internal contract for a future approved checkout/registration UI.
 * No existing endpoint calls it or infers acceptance from a legacy boolean.
 * Caller must obtain explicit acceptance of the exact displayed version and
 * execute it in the same business transaction as the subject's creation.
 */
final class LegalAcceptance
{
    public function pin(Model $subject, string $purpose, int $documentId, string $sha256, bool $explicitAcceptance): LegalDocumentAcceptance
    {
        $type = match (true) {
            $subject instanceof Order => 'order',
            $subject instanceof User => 'registration',
            $subject instanceof OneClickLead => 'one_click_lead',
            default => null,
        };
        $allowed = match ($type) {
            'order', 'one_click_lead' => ['offer', 'personal_data_consent'],
            'registration' => ['privacy', 'offer', 'personal_data_consent'],
            default => [],
        };
        if (! $explicitAcceptance || ! $subject->exists || ! in_array($purpose, $allowed, true)
            || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1 || DB::transactionLevel() < 1) {
            $this->reject();
        }

        // Serialize acceptance for the same persisted subject; replay is idempotent
        // even if the accepted document has since been superseded or withdrawn.
        $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();
        $existing = LegalDocumentAcceptance::query()->where([
            'subject_type' => $type, 'subject_id' => $subject->getKey(), 'purpose' => $purpose,
        ])->lockForUpdate()->first();
        if ($existing) {
            if ((int) $existing->site_document_id !== $documentId || ! hash_equals($existing->content_sha256, $sha256)) {
                $this->reject();
            }
            return $existing;
        }

        // Never manufacture evidence for a previously existing subject.
        if (! $subject->wasRecentlyCreated) { $this->reject(); }

        $version = SiteDocument::query()->whereKey($documentId)->exists() ? DocumentRevisions::lockRevision($documentId) : null;
        if (! $version || ! $version->sealed || ! $version->is_published || ! $version->published_at
            || $version->document_kind !== $purpose || $version->current_key !== 'legal:'.$purpose
            || ! $version->category?->is_published || ! filled($version->body)
            || ! DocumentRevisions::matchesContentHash($version) || ! hash_equals($version->content_sha256, $sha256)) {
            $this->reject();
        }

        return LegalDocumentAcceptance::query()->create([
            'site_document_id' => $version->id, 'subject_type' => $type, 'subject_id' => $subject->getKey(),
            'purpose' => $purpose, 'content_sha256' => $sha256, 'accepted_at' => now(),
        ]);
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['legal_document' => 'Подтвердите точную действующую редакцию документа.']);
    }
}
