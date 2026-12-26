<?php

namespace App\Services\Documents;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\DefaultPathGenerator;

/** Existing document files keep their exact paths; new files get a unique subdirectory. */
final class DocumentMediaPathGenerator extends DefaultPathGenerator
{
    public const STORAGE_KEY = 'document_storage_key';

    protected function getBasePath(Media $media): string
    {
        $base = parent::getBasePath($media);
        $key = $media->getCustomProperty(self::STORAGE_KEY);

        // The key is generated during creation, never supplied by an editor.
        // Missing keys belong to existing files: do not move historical bytes.
        return is_string($key) && preg_match('/^[0-9a-f]{32}$/D', $key) === 1
            ? $base.'/'.$key : $base;
    }
}
