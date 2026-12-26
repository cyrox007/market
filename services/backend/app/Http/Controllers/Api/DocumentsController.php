<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentsPageResource;
use App\Models\Page\DocumentCategory;
use App\Models\Page\DocumentsPage;
use App\Models\Page\SiteDocument;
use App\Models\Product\Product;
use App\Services\Documents\DocumentRevisions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentsController extends Controller
{
    /** Current and expressly archived public editions; drafts/withdrawn stay private. */
    public function show(): JsonResponse
    {
        $categories = DocumentCategory::query()->where('is_published', true)
            ->orderBy('sort_order')->orderBy('id')
            ->with(['documents' => fn ($query) => $query->where('is_published', true)
                ->orderBy('sort_order')->orderBy('id')->with('media')])
            ->get()->map(function (DocumentCategory $category): array {
                $visible = $category->documents->filter(fn (SiteDocument $document) => $this->available($document));
                return [
                    'id' => $category->id, 'title' => $category->title, 'icon' => $category->icon, 'color' => $category->color,
                    'files' => $visible->whereNull('archived_at')->map(fn (SiteDocument $document) => $this->summary($document))->values(),
                    'archived_files' => $visible->whereNotNull('archived_at')->map(fn (SiteDocument $document) => $this->summary($document))->values(),
                ];
            })->filter(fn (array $category) => $category['files']->isNotEmpty() || $category['archived_files']->isNotEmpty())->values();

        return response()->json([
            'page' => new DocumentsPageResource(DocumentsPage::current()),
            'categories' => $categories,
        ])->header('Cache-Control', 'no-store');
    }

    private function available(SiteDocument $document): bool
    {
        return $this->publicFile($document) !== null || ($document->sealed && $document->published_at && $document->isLegal() && filled($document->body));
    }

    private function publicFile(SiteDocument $document): ?\Spatie\MediaLibrary\MediaCollections\Models\Media
    {
        $file = $document->file();
        return $file && $file->disk === 'local' && in_array($file->mime_type, SiteDocument::MIME_TYPES, true)
            && Storage::disk('local')->exists($file->getPathRelativeToRoot()) ? $file : null;
    }

    private function summary(SiteDocument $document): array
    {
        $file = $this->publicFile($document);
        return [
            'id' => $document->id, 'name' => $document->title,
            'format' => $file ? strtoupper(pathinfo($file->file_name, PATHINFO_EXTENSION)) : 'Текст',
            'size_bytes' => $file?->size ?? 0, 'can_preview' => $file !== null && $document->canPreview(),
            'has_file' => $file !== null,
            'has_body' => $document->sealed && $document->published_at !== null && $document->isLegal() && filled($document->body),
            'revision' => $document->revision, 'published_at' => $document->published_at?->toISOString(),
            'archived_at' => $document->archived_at?->toISOString(),
            'legacy' => $document->published_at === null,
            'kind' => $document->document_kind,
            ...($document->isConformity() && DocumentRevisions::isRegistryRecord($document->registry_url ?? '', $document->document_kind)
                ? ['registration_number' => $document->registration_number, 'registry_url' => $document->registry_url,
                    'valid_from' => $document->valid_from?->toDateString(), 'valid_until' => $document->valid_until?->toDateString()]
                : []),
        ];
    }

    /** Explicit, immutable revision URL, separate from currently served legacy legal pages. */
    public function revision(SiteDocument $document): JsonResponse
    {
        $this->assertPublic($document);
        abort_unless($document->isLegal() && $document->sealed && $document->published_at
            && filled($document->body) && DocumentRevisions::matchesContentHash($document), 404);
        return response()->json(['document' => [
            ...$this->summary($document), 'body' => $document->body, 'content_sha256' => $document->content_sha256,
        ]])->header('Cache-Control', 'no-store');
    }

    /** A precise SKU/product link, never an inferred manufacturer-wide certificate. */
    public function conformity(int $documentProductId): JsonResponse
    {
        $record = Product::query()->whereKey($documentProductId)->where('state', 'active')->firstOrFail();
        if ($record->parent_product_id) {
            abort_unless(Product::query()->whereKey($record->parent_product_id)->where('state', 'active')->exists(), 404);
        }
        $documents = SiteDocument::query()->whereIn('document_kind', SiteDocument::CONFORMITY_KINDS)
            ->where('sealed', true)->where('is_published', true)->whereNotNull('current_key')
            ->whereJsonContains('applicable_product_ids', $documentProductId)
            ->whereHas('category', fn ($query) => $query->where('is_published', true))
            ->with('media')->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (SiteDocument $document) => $this->available($document)
                && DocumentRevisions::matchesContentHash($document)
                && DocumentRevisions::isRegistryRecord($document->registry_url ?? '', $document->document_kind))
            ->map(fn (SiteDocument $document) => $this->summary($document))->values();
        return response()->json(['documents' => $documents])->header('Cache-Control', 'no-store');
    }

    public function view(SiteDocument $document): StreamedResponse { return $this->serve($document, true); }
    public function download(SiteDocument $document): StreamedResponse { return $this->serve($document, false); }

    private function assertPublic(SiteDocument $document): void
    {
        abort_unless($document->is_published && $document->category?->is_published, 404);
    }

    private function serve(SiteDocument $document, bool $inline): StreamedResponse
    {
        $this->assertPublic($document);
        $file = $document->file();
        abort_unless($file && $file->disk === 'local' && in_array($file->mime_type, SiteDocument::MIME_TYPES, true), 404);
        $disk = Storage::disk($file->disk);
        $path = $file->getPathRelativeToRoot();
        abort_unless($disk->exists($path), 404);
        // Legacy document files have no historical hash. New approved files
        // must still match the bytes checked at publication.
        if ($document->file_sha256 !== null) {
            $actual = DocumentRevisions::hashPrivateFile($document);
            abort_unless($actual && hash_equals($document->file_sha256, $actual), 404);
        }
        return $disk->response($path, $file->file_name, [
            'Content-Type' => $file->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline && $document->canPreview() ? 'inline' : 'attachment');
    }
}
