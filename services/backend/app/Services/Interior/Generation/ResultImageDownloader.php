<?php

namespace App\Services\Interior\Generation;

interface ResultImageDownloader
{
    /** Download only from an explicitly approved destination; no credential attached. */
    public function download(#[\SensitiveParameter] string $locator): ?string;
}
