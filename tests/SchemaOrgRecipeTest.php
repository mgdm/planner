<?php

declare(strict_types=1);

namespace Tests;

use App\Import\SchemaOrgRecipe;
use App\Service\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

final class SchemaOrgRecipeTest extends ImportTestCase
{
    private function schemaJson(array $changes = []): string
    {
        return json_encode(array_replace([
            '@context' => 'https://schema.org', '@type' => 'Recipe', 'name' => 'Lime rice',
            'recipeYield' => '2 servings', 'recipeIngredient' => ['150 g rice', '1 lime, juiced'],
            'recipeInstructions' => [['@type' => 'HowToStep', 'text' => 'Cook rice.']],
        ], $changes), JSON_THROW_ON_ERROR);
    }

    public function testGraphExampleConvertsToValidatedCanonicalDocument(): void
    {
        $preview = $this->imports->preview(file_get_contents(dirname(__DIR__) . '/examples/schemaorg-recipe.json'), 'schemaorg');
        self::assertSame('Lime rice', $preview['recipe']['name']);
        self::assertSame(2, $preview['recipe']['servings']);
        self::assertSame(5, $preview['recipe']['prep_time_minutes']);
        self::assertSame(20, $preview['recipe']['cook_time_minutes']);
        self::assertSame('https://example.com/lime-rice', $preview['recipe']['source']['url']);
        self::assertSame(['Side dish', 'Mexican'], $preview['recipe']['tags']);
        self::assertSame('rice', $preview['recipe']['ingredients'][0]['name']);
        self::assertEquals(150, $preview['recipe']['ingredients'][0]['quantity']);
        self::assertSame('juiced', $preview['recipe']['ingredients'][1]['preparation']);
        self::assertSame('1 lime, juiced', $preview['recipe']['ingredients'][1]['original_text']);
        self::assertSame([], $this->recipes->all());
    }

    public function testSectionsArraysFullTypesAndHtmlBecomeOrderedPlainInstructions(): void
    {
        $json = '[' . $this->schemaJson([
            '@type' => ['Thing', 'https://schema.org/Recipe'],
            'recipeInstructions' => [['@type' => 'HowToSection', 'name' => 'Sauce', 'itemListElement' => [
                ['@type' => 'HowToStep', 'text' => '<p>Mix &amp; stir.</p><p>Rest.</p>'],
                ['@type' => 'HowToStep', 'text' => 'Serve.'],
            ]]],
        ]) . ']';
        $preview = $this->imports->preview($json, 'schemaorg');
        self::assertSame(['Sauce', "Mix & stir.\nRest.", 'Serve.'], $preview['recipe']['instructions']);
    }

    public function testDurationsFractionsUnknownQuantitiesAndOriginalText(): void
    {
        $json = $this->schemaJson(['prepTime' => 'PT1H30M30S', 'cookTime' => 'P1D', 'recipeIngredient' => ['  1 1/2 cups rice  ', '½ bunch coriander', '1-2 limes', 'salt to taste']]);
        $preview = $this->imports->preview($json, 'schemaorg');
        self::assertSame(91, $preview['recipe']['prep_time_minutes']);
        self::assertSame(1440, $preview['recipe']['cook_time_minutes']);
        self::assertSame(1.5, $preview['recipe']['ingredients'][0]['quantity']);
        self::assertSame(0.5, $preview['recipe']['ingredients'][1]['quantity']);
        self::assertSame('  1 1/2 cups rice  ', $preview['recipe']['ingredients'][0]['original_text']);
        self::assertArrayNotHasKey('quantity', $preview['recipe']['ingredients'][2]);
        self::assertSame('salt to taste', $preview['recipe']['ingredients'][3]['name']);
    }

    public function testAttachedMetricUnitsAreParsedAndNonFiniteQuantitiesAreRejected(): void
    {
        $preview = $this->imports->preview($this->schemaJson(['recipeIngredient' => ['150g rice']]), 'schemaorg');
        self::assertEquals(150, $preview['recipe']['ingredients'][0]['quantity']);
        self::assertSame('g', $preview['recipe']['ingredients'][0]['unit']);
        $this->expectException(ValidationException::class);
        $this->imports->preview($this->schemaJson(['recipeIngredient' => [str_repeat('9', 400) . ' g rice']]), 'schemaorg');
    }

    public function testUnknownDurationWarnsAndYieldCanBeOverridden(): void
    {
        $preview = $this->imports->preview($this->schemaJson(['recipeYield' => '1 loaf', 'prepTime' => 'a while']), 'schemaorg', 8);
        self::assertSame(8, $preview['recipe']['servings']);
        self::assertNull($preview['recipe']['prep_time_minutes']);
        self::assertStringContainsString('could not be interpreted', implode(' ', $preview['warnings']));
    }

    #[DataProvider('invalidSchemaOrg')]
    public function testAmbiguousOrMalformedSourceIsRejected(array $changes): void
    {
        $this->expectException(ValidationException::class);
        $this->imports->preview($this->schemaJson($changes), 'schemaorg');
    }

    public static function invalidSchemaOrg(): iterable
    {
        yield [['recipeYield' => '4-6 servings']];
        yield [['recipeYield' => null]];
        yield [['recipeYield' => ['2 servings', '4 servings']]];
        yield [['recipeIngredient' => [['name' => 'rice']]]];
        yield [['recipeIngredient' => []]];
        yield [['recipeInstructions' => [['@type' => 'HowToStep', 'url' => 'https://example.com/step']]]];
        yield [['name' => ['bad']]];
        yield [['@type' => 'WebPage']];
    }

    public function testMultipleRecipesAreNotSilentlyChosen(): void
    {
        $this->expectException(ValidationException::class);
        $this->imports->preview('[' . $this->schemaJson() . ',' . $this->schemaJson() . ']', 'schemaorg');
    }

    public function testJsonLdImportCanBeCommittedWithAliasMapping(): void
    {
        $rice = $this->ingredient('Rice');
        $lime = $this->ingredient('Lime');
        $preview = $this->imports->preview($this->schemaJson(), 'schemaorg');
        $id = $this->imports->commit($preview['review_token'], [['choice' => (string) $rice], ['choice' => (string) $lime]], true);
        self::assertSame('1 lime, juiced', $this->recipes->find($id)['ingredients'][1]['original_text']);
    }
}
