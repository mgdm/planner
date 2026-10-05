<?php

declare(strict_types=1);

namespace Tests;

use App\Import\PlainTextRecipe;
use App\Service\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlainTextRecipeTest extends TestCase
{
    public function testConvertsMarkdownStyleRecipeToCanonicalData(): void
    {
        $result = (new PlainTextRecipe())->convert(<<<'TEXT'
# Lemon pasta
Servings: 2
Prep time: 10 minutes
Cook time: 20
Freezable: no
Tags: quick, vegetarian
Source: https://example.com/lemon-pasta

## Ingredients
- 200g spaghetti
- 1 1/2 cups flour, sifted
- salt (optional)
- 2-3 lemons

## Instructions
1. Cook the pasta.
2) Add the lemon.
- Serve.
TEXT);

        $recipe = $result['recipe'];
        self::assertSame('Lemon pasta', $recipe['name']);
        self::assertSame(2, $recipe['servings']);
        self::assertSame(10, $recipe['prep_time_minutes']);
        self::assertSame(20, $recipe['cook_time_minutes']);
        self::assertFalse($recipe['freezable']);
        self::assertSame(['quick', 'vegetarian'], $recipe['tags']);
        self::assertSame(['url' => 'https://example.com/lemon-pasta'], $recipe['source']);
        self::assertSame(200.0, $recipe['ingredients'][0]['quantity']);
        self::assertSame('g', $recipe['ingredients'][0]['unit']);
        self::assertSame('spaghetti', $recipe['ingredients'][0]['name']);
        self::assertSame(1.5, $recipe['ingredients'][1]['quantity']);
        self::assertSame('sifted', $recipe['ingredients'][1]['preparation']);
        self::assertTrue($recipe['ingredients'][2]['optional']);
        self::assertSame('salt (optional)', $recipe['ingredients'][2]['original_text']);
        self::assertSame('2-3 lemons', $recipe['ingredients'][3]['name']);
        self::assertSame(['Cook the pasta.', 'Add the lemon.', 'Serve.'], $recipe['instructions']);
        self::assertStringContainsString('ambiguous quantity', implode(' ', $result['warnings']));
    }

    #[DataProvider('invalidDocuments')]
    public function testRejectsAmbiguousStructure(string $document, string $message): void
    {
        try {
            (new PlainTextRecipe())->convert($document);
            self::fail('Expected plain-text validation to fail.');
        } catch (ValidationException $error) {
            self::assertStringContainsString($message, implode(' ', $error->errors));
        }
    }

    public static function invalidDocuments(): iterable
    {
        yield 'missing title' => ["Lemon pasta\nServings: 2", '# Lemon pasta'];
        yield 'unknown metadata' => ["# Lemon pasta\nDifficulty: easy\n## Ingredients\n- lemon\n## Instructions\n1. Cook", 'Unknown metadata'];
        yield 'missing servings' => ["# Lemon pasta\n## Ingredients\n- lemon\n## Instructions\n1. Cook", 'Servings: 4'];
        yield 'unbulleted ingredient' => ["# Lemon pasta\nServings: 2\n## Ingredients\nlemon\n## Instructions\n1. Cook", 'must start'];
        yield 'unlisted instruction' => ["# Lemon pasta\nServings: 2\n## Ingredients\n- lemon\n## Instructions\nCook it", 'must start'];
        yield 'sections reversed' => ["# Lemon pasta\nServings: 2\n## Instructions\n1. Cook\n## Ingredients\n- lemon", 'after the ingredients'];
    }
}
