<?php

declare(strict_types=1);

namespace App\Import;

use App\Service\ValidationException;
use DOMDocument;
use JsonException;

final class RecipeMetadataExtractor
{
    public const MAX_CANDIDATES = 20;
    public const MAX_HTML_BYTES = 2 * 1024 * 1024;

    public function __construct(private SchemaOrgRecipe $schemaOrg) {}

    public function extract(string $html, ?string $pageUrl = null): array
    {
        if (trim($html) === '' || strlen($html) > self::MAX_HTML_BYTES) {
            throw new ValidationException(['html' => 'Paste HTML containing recipe metadata, up to 2 MiB.']);
        }
        $dom = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        try {
            // No DTD loading, entity substitution, JavaScript, remote contexts or linked resources.
            $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
        if (!$loaded) {
            throw new ValidationException(['url' => 'The webpage could not be parsed. Try paste/upload instead.']);
        }
        $candidates = [];
        $seen = [];
        $warnings = [];
        $blocks = 0;
        foreach ($dom->getElementsByTagName('script') as $script) {
            if (strtolower(trim(explode(';', $script->getAttribute('type'))[0])) !== 'application/ld+json') {
                continue;
            }
            ++$blocks;
            $json = trim($script->textContent);
            try {
                if (strlen($json) > CanonicalRecipe::MAX_BYTES) {
                    $warnings[] = 'An oversized JSON-LD block was ignored.';
                    continue;
                }
                $document = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $warnings[] = 'A malformed JSON-LD block was ignored.';
                continue;
            }
            foreach ($this->schemaOrg->candidates($document) as $source) {
                $recipe = clone $source;
                $fallback = $pageUrl !== null && $this->schemaOrg->sourceUrl($recipe) === null;
                if ($fallback) {
                    $recipe->url = $pageUrl;
                }
                try {
                    $json = json_encode($recipe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    $warnings[] = 'A recipe containing unsupported numeric values was ignored.';
                    continue;
                }
                if (strlen($json) > CanonicalRecipe::MAX_BYTES) {
                    $warnings[] = 'An oversized recipe was ignored.';
                    continue;
                }
                $hash = hash('sha256', $json);
                if (isset($seen[$hash])) {
                    continue;
                }
                if (count($candidates) >= self::MAX_CANDIDATES) {
                    throw new ValidationException(['url' => 'The page contains more than 20 recipes. Use a single recipe page or paste its JSON instead.']);
                }
                $seen[$hash] = true;
                $candidates[] = [
                    'name' => is_string($recipe->name ?? null) ? $recipe->name : 'Unnamed recipe',
                    'document' => $json, 'source_url' => $this->schemaOrg->sourceUrl($recipe),
                    'source_fallback' => $fallback,
                ];
            }
        }
        if ($candidates === []) {
            throw new ValidationException(['url' => $blocks === 0
                ? 'No JSON-LD recipe metadata was found. The page may need JavaScript or use unsupported metadata. Try paste/upload instead.'
                : 'No usable Schema.org Recipe objects were found in the page’s JSON-LD. Try paste/upload instead.']);
        }
        return ['candidates' => $candidates, 'warnings' => array_values(array_unique($warnings)), 'page_url' => $pageUrl];
    }
}
