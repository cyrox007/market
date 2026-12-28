<?php

namespace App\Services\Interior\Generation;

/** Presigned locator is internal; never serialize to a customer response or fetch without separate trusted downloader. */
final class GenerationPoll
{
    public function __construct(public readonly string $state, #[\SensitiveParameter] private readonly ?string $locator = null) {}

    public function resultLocator(): ?string
    {
        return $this->locator;
    }
}
