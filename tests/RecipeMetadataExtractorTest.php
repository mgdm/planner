<?php

declare(strict_types=1);

namespace Tests;

use App\Import\CanonicalRecipe;
use App\Import\RecipeMetadataExtractor;
use App\Import\SchemaOrgRecipe;
use App\Service\ValidationException;
use PHPUnit\Framework\TestCase;

final class RecipeMetadataExtractorTest extends TestCase
{
    private function extractor(): RecipeMetadataExtractor
    {
        return new RecipeMetadataExtractor(new SchemaOrgRecipe());
    }

    public function testMultipleBlocksGraphsAndUtf8SurviveMalformedBlock(): void
    {
        $result = $this->extractor()->extract(file_get_contents(__DIR__ . '/Fixtures/url-import/multiple.html'), 'https://recipes.example.org/final');
        self::assertCount(2, $result['candidates']);
        self::assertSame(['Lime rice', 'Crème & rice'], array_column($result['candidates'], 'name'));
        self::assertTrue($result['candidates'][0]['source_fallback']);
        self::assertSame('https://recipes.example.org/final', $result['candidates'][0]['source_url']);
        self::assertSame('https://recipes.example.org/original', $result['candidates'][1]['source_url']);
        self::assertFalse($result['candidates'][1]['source_fallback']);
        self::assertStringContainsString('malformed', implode(' ', $result['warnings']));
        $recipe = json_decode($result['candidates'][0]['document'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('  150g rice  ', $recipe['recipeIngredient'][0]);
    }

    public function testInvalidSourceFallsBackAndOutputCanUseExistingConverter(): void
    {
        $result = $this->extractor()->extract(file_get_contents(__DIR__ . '/Fixtures/url-import/single.html'), 'https://recipes.example.org/final');
        $recipe = (new SchemaOrgRecipe())->convert(json_decode($result['candidates'][0]['document']));
        self::assertSame('https://recipes.example.org/final', $recipe['recipe']['source']['url']);
        self::assertSame('  150g rice  ', $recipe['recipe']['ingredients'][0]['original_text']);
    }

    public function testDuplicateRecipeBlocksAreDeduplicated(): void
    {
        $block = '<script type="application/ld+json">{"@type":"Recipe","name":"Rice"}</script>';
        self::assertCount(1, $this->extractor()->extract($block . $block, 'https://example.org/')['candidates']);
    }

    public function testNoSupportedMetadataHasActionableError(): void
    {
        foreach (['<html><body>Plain recipe prose</body></html>', file_get_contents(__DIR__ . '/Fixtures/url-import/no-recipe.html'), '<script type="application/ld+json">{bad}</script>'] as $html) {
            try {
                $this->extractor()->extract($html, 'https://example.org/');
                self::fail('Expected no metadata error.');
            } catch (ValidationException $error) {
                self::assertStringContainsString('paste/upload', $error->getMessage());
            }
        }
    }

    public function testOversizedAndNonFiniteBlocksDoNotHideValidRecipe(): void
    {
        $html = '<script type="application/ld+json">' . str_repeat(' ', CanonicalRecipe::MAX_BYTES + 1) . '{}</script>';
        $html .= '<script type="application/ld+json">{"@type":"Recipe","name":"Bad","recipeYield":1e999}</script>';
        $html .= '<script type="application/ld+json">{"mainEntity":{"@type":"Recipe","name":"Good"}}</script>';
        $result = $this->extractor()->extract($html, 'https://example.org/');
        self::assertSame('Good', $result['candidates'][0]['name']);
        self::assertCount(1, $result['candidates']);
        self::assertNotEmpty($result['warnings']);
    }

    public function testTooManyCandidatesAreRejected(): void
    {
        $recipes = array_map(static fn (int $i): array => ['@type' => 'Recipe', 'name' => 'Recipe ' . $i], range(1, 21));
        $this->expectException(ValidationException::class);
        $this->extractor()->extract('<script type="application/ld+json">' . json_encode($recipes) . '</script>', 'https://example.org/');
    }
}
