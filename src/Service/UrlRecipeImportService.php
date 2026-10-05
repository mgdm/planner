<?php

declare(strict_types=1);

namespace App\Service;

use App\Import\Http\PageFetcher;
use App\Import\RecipeMetadataExtractor;
use App\Support\HttpUrl;

/** Fetch and discover only; this boundary has no database or persistence dependencies. */
final class UrlRecipeImportService
{
    public function __construct(private PageFetcher $fetcher, private RecipeMetadataExtractor $extractor) {}

    /** Parse supplied HTML without fetching the source URL or any linked resources. */
    public function fromHtml(string $html, string $sourceUrl = ''): array
    {
        $sourceUrl = trim($sourceUrl);
        $url = $sourceUrl === '' ? null : HttpUrl::normalize($sourceUrl);
        if ($sourceUrl !== '' && $url === null) {
            throw new ValidationException(['source_url' => 'Provide an HTTP or HTTPS source URL without credentials, or leave it blank.']);
        }
        return $this->extractor->extract($html, $url);
    }

    public function discover(string $url): array
    {
        $page = $this->fetcher->fetch($url);
        return $this->extractor->extract($page['html'], $page['url']);
    }
}
