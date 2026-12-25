<?php

namespace App\Services\Documents;

use App\Models\Page\DocumentCategory;
use App\Models\Page\SiteDocument;
use App\Models\Product\Product;
use App\Models\Settings\ContactSettings;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DocumentRevisions
{
    public function draftFrom(SiteDocument $document, User $actor): SiteDocument
    {
        Gate::forUser($actor)->authorize('create', SiteDocument::class);

        return DB::transaction(function () use ($document): SiteDocument {
            $row = SiteDocument::query()->lockForUpdate()->findOrFail($document->id);
            if (! $row->sealed || blank($row->series_key)) {
                $this->reject('Новая редакция создаётся из сохранённой опубликованной версии.');
            }

            $draft = new SiteDocument($row->only([
                'document_category_id', 'title', 'sort_order', 'document_kind', 'body',
                'registration_number', 'registry_url', 'valid_from', 'valid_until', 'applicable_product_ids',
            ]));
            $draft->forceFill(['series_key' => $row->series_key, 'supersedes_id' => $row->id])->saveOrFail();
            // No implicit file replacement: upload and check the actual new file.
            return $draft;
        });
    }

    public function publish(SiteDocument $document, User $actor): SiteDocument
    {
        Gate::forUser($actor)->authorize('update', $document);
        try {
            return DB::transaction(function () use ($document, $actor): SiteDocument {
                $row = SiteDocument::query()->lockForUpdate()->findOrFail($document->id);
                DocumentCategory::query()->lockForUpdate()->findOrFail($row->document_category_id);
                if ($row->sealed || $row->is_published) {
                    $this->reject('Редакция уже была опубликована; создайте новую.');
                }
                $this->validateDraft($row);
                $file = $row->file();
                $fileHash = $file ? self::hashPrivateFile($row) : null;
                if (($file && ! $fileHash) || (! $file && ! ($row->isLegal() && filled($row->body)))) {
                    $this->reject('Для публикации нужен доступный проверенный файл или текст юридической редакции.');
                }
                $key = $row->isLegal() ? 'legal:'.$row->document_kind : ($row->series_key ?: 'document:'.$row->id);
                $latest = SiteDocument::query()->where('series_key', $key)->where('sealed', true)
                    ->orderByDesc('revision')->orderByDesc('id')->lockForUpdate()->first();
                if (($latest?->id) !== ($row->supersedes_id) || ($latest && $latest->document_kind !== $row->document_kind)) {
                    $this->reject('Есть более новая редакция или изменён вид документа. Откройте актуальную запись и создайте редакцию заново.');
                }
                $previous = SiteDocument::query()->where('current_key', $key)->lockForUpdate()->first();
                if ($previous && $previous->id !== $latest?->id) {
                    $this->reject('Действующая редакция изменена.');
                }
                if ($previous) {
                    $previous->writeLifecycle(['current_key' => null, 'archived_at' => now()]);
                }
                if ($row->isConformity()) {
                    $row->applicable_product_ids = array_values(array_map('intval', $row->applicable_product_ids));
                }
                $snapshot = $row->isLegal() ? $this->organizationSnapshot() : null;
                $metadata = [
                    'title' => $row->title, 'kind' => $row->document_kind, 'body' => $row->body,
                    'file_sha256' => $fileHash, 'organization' => $snapshot,
                    'registration_number' => $row->registration_number, 'registry_url' => $row->registry_url,
                    'valid_from' => $row->valid_from?->toDateString(), 'valid_until' => $row->valid_until?->toDateString(),
                    'applicable_product_ids' => $row->applicable_product_ids,
                ];
                $row->writeLifecycle([
                    'series_key' => $key, 'revision' => ($latest?->revision ?? 0) + 1,
                    'is_published' => true, 'sealed' => true, 'current_key' => $key,
                    'published_at' => now(), 'published_by' => $actor->id, 'archived_at' => null,
                    'sealed_media_id' => $file?->id, 'file_sha256' => $fileHash,
                    'organization_snapshot' => $snapshot,
                    'content_sha256' => hash('sha256', json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                ]);
                if ($row->isConformity()) {
                    DB::afterCommit(fn () => Product::flushAllProductCaches());
                }
                return $row;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $this->reject('Действующая редакция уже изменилась. Обновите список документов.');
        }
    }

    public function withdraw(SiteDocument $document, User $actor): void
    {
        Gate::forUser($actor)->authorize('update', $document);
        DB::transaction(function () use ($document): void {
            $row = SiteDocument::query()->lockForUpdate()->findOrFail($document->id);
            if (! $row->sealed || ! $row->is_published) {
                $this->reject('Нет опубликованной редакции.');
            }
            $row->writeLifecycle(['is_published' => false, 'current_key' => null, 'archived_at' => $row->archived_at ?? now()]);
            if ($row->isConformity()) { DB::afterCommit(fn () => Product::flushAllProductCaches()); }
        });
    }

    public static function hashPrivateFile(SiteDocument $document): ?string
    {
        $file = $document->file();
        if (! $file || $file->disk !== 'local' || ! in_array($file->mime_type, SiteDocument::MIME_TYPES, true)) {
            return null;
        }
        $disk = Storage::disk('local');
        $path = $file->getPathRelativeToRoot();
        if (! $disk->exists($path)) {
            return null;
        }
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    /** Only exact official register records, not a home page or arbitrary external URL. */
    public static function isRegistryRecord(string $url, string $kind): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || strtolower($parts['host'] ?? '') !== 'pub.fsa.gov.ru'
            || isset($parts['user'], $parts['pass']) || isset($parts['user']) || isset($parts['port'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $prefix = $kind === 'certificate' ? '/rss/certificate/' : ($kind === 'declaration' ? '/rds/declaration/' : '');
        return $prefix !== '' && preg_match('~^'.preg_quote($prefix, '~').'(?:view/)?[1-9][0-9]*(?:/common)?/?$~D', $parts['path'] ?? '') === 1;
    }

    private function validateDraft(SiteDocument $row): void
    {
        Validator::make($row->getAttributes() + ['applicable_product_ids' => $row->applicable_product_ids], [
            'title' => ['required', 'string', 'max:255'],
            'document_kind' => ['required', 'in:'.implode(',', array_keys(SiteDocument::KINDS))],
            'body' => ['nullable', 'string', 'max:200000'],
        ])->validate();
        if ($row->isLegal() && blank($row->body)) {
            $this->reject('Укажите согласованный текст редакции. Файл без текста не является редакцией для акцепта.');
        }
        if ($row->isConformity()) {
            Validator::make([
                'registration_number' => $row->registration_number, 'registry_url' => $row->registry_url,
                'valid_from' => $row->valid_from?->toDateString(), 'valid_until' => $row->valid_until?->toDateString(),
                'products' => $row->applicable_product_ids,
            ], [
                'registration_number' => ['required', 'string', 'max:120'],
                'registry_url' => ['required', 'string', 'max:1024'],
                'valid_from' => ['nullable', 'date'], 'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from'],
                'products' => ['required', 'array', 'min:1', 'max:200'],
                'products.*' => ['required', 'integer', 'distinct', 'exists:products,id'],
            ])->validate();
            if (! self::isRegistryRecord($row->registry_url, $row->document_kind)) {
                $this->reject('Укажите ссылку HTTPS на конкретную запись официального реестра Росаккредитации.');
            }
        } elseif ($row->applicable_product_ids || filled($row->registry_url) || filled($row->registration_number)) {
            $this->reject('Реквизиты реестра относятся только к сертификату или декларации.');
        }
    }

    private function organizationSnapshot(): array
    {
        $settings = ContactSettings::query()->find(1);
        // Actual agreed text is stored verbatim; snapshot contains only public
        // organization values, never payment credentials or private contacts.
        if (! $settings) { return []; }
        // L01 provides the shared accessor; during the independent local patch
        // test the legacy base has only company_name.
        return method_exists($settings, 'publicOrganization')
            ? ['company_name' => $settings->company_name, ...$settings->publicOrganization()]
            : ['company_name' => $settings->company_name];
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['document' => $message]);
    }
}
