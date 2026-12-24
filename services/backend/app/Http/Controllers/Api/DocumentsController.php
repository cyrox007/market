<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentsPageResource;
use App\Models\Page\DocumentCategory;
use App\Models\Page\DocumentsPage;
use App\Models\Page\SiteDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentsController extends Controller
{
    /** Настройки страницы и опубликованные документы, имеющие загруженный файл. */
    public function show(): JsonResponse
    {
        $categories = DocumentCategory::query()->where('is_published', true)
            ->orderBy('sort_order')->orderBy('id')
            ->with(['documents' => fn ($query) => $query->where('is_published', true)
                ->orderBy('sort_order')->orderBy('id')->with('media')])
            ->get()->map(fn (DocumentCategory $category) => [
                'id' => $category->id,
                'title' => $category->title,
                'icon' => $category->icon,
                'color' => $category->color,
                'files' => $category->documents->filter(fn (SiteDocument $document) => $document->file() !== null)
                    ->map(fn (SiteDocument $document) => [
                        'id' => $document->id,
                        'name' => $document->title,
                        'format' => strtoupper(pathinfo($document->file()->file_name, PATHINFO_EXTENSION)),
                        'size_bytes' => $document->file()->size,
                        'can_preview' => $document->canPreview(),
                    ])->values(),
            ])->filter(fn (array $category) => $category['files']->isNotEmpty())->values();

        return response()->json([
            'page' => new DocumentsPageResource(DocumentsPage::current()),
            'categories' => $categories,
        ])->header('Cache-Control', 'no-store');
    }

    public function view(SiteDocument $document): StreamedResponse
    {
        return $this->serve($document, true);
    }

    public function download(SiteDocument $document): StreamedResponse
    {
        return $this->serve($document, false);
    }

    private function serve(SiteDocument $document, bool $inline): StreamedResponse
    {
        abort_unless($document->is_published && $document->category?->is_published, 404);
        $file = $document->file();
        abort_unless($file && in_array($file->mime_type, SiteDocument::MIME_TYPES, true), 404);
        $disk = Storage::disk($file->disk);
        $path = $file->getPathRelativeToRoot();
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, $file->file_name, [
            'Content-Type' => $file->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline && $document->canPreview() ? 'inline' : 'attachment');
    }
}
