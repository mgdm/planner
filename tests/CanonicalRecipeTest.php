<?php

declare(strict_types=1);

namespace Tests;

use App\Import\CanonicalRecipe;
use App\Service\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

final class CanonicalRecipeTest extends ImportTestCase
{
    public function testExampleAndNumericJsonIntegersValidate(): void
    {
        $recipe = $this->canonical->validate(file_get_contents(dirname(__DIR__) . '/examples/recipe-v1.json'));
        self::assertSame('Chicken tacos', $recipe['name']);
        $json = str_replace('"servings": 2', '"servings": 2.0', $this->document());
        self::assertSame(2, $this->canonical->validate($json)['servings']);
    }

    #[DataProvider('invalidDocuments')]
    public function testSchemaRejectsInvalidDocuments(string $json): void
    {
        $this->expectException(ValidationException::class);
        $this->canonical->validate($json);
    }

    public static function invalidDocuments(): iterable
    {
        $base = ['format' => 'mealplanner.recipe', 'version' => 1, 'name' => 'Soup', 'servings' => 2, 'ingredients' => [['name' => 'lime']], 'instructions' => ['Cook.']];
        foreach (['{', 'null', '[]', '{}'] as $json) {
            yield [$json];
        }
        foreach ([
            ['format' => 'other'], ['version' => 2], ['servings' => '2'], ['servings' => 0], ['servings' => 1.5],
            ['name' => '  '], ['freezable' => 1], ['ingredients' => []], ['ingredients' => (object) ['0' => ['name' => 'lime']]],
            ['ingredients' => [['name' => 'lime', 'quantity' => 0]]], ['ingredients' => [['name' => 'lime', 'quantity' => '1']]],
            ['ingredients' => [['name' => 'lime', 'ingredient_id' => 1]]], ['instructions' => 'Cook.'], ['instructions' => [' ']],
            ['source' => ['url' => 'javascript:alert(1)']], ['source' => ['url' => 'ftp://example.org/recipe']], ['source' => ['url' => 'https://']], ['prep_time_minutes' => -1],
            ['extra' => 'unknown'], ['$schema' => 'https://untrusted.example/schema'], ['tags' => [1]],
        ] as $changes) {
            yield [json_encode(array_replace($base, $changes), JSON_THROW_ON_ERROR)];
        }
        yield [str_replace('"servings":2', '"servings":1e999', json_encode($base, JSON_THROW_ON_ERROR))];
        unset($base['instructions']);
        yield [json_encode($base, JSON_THROW_ON_ERROR)];
    }

    public function testOversizedInputIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->canonical->validate(str_repeat(' ', CanonicalRecipe::MAX_BYTES + 1));
    }

    public function testValidationReportsPropertyPaths(): void
    {
        try {
            $this->canonical->validate($this->document(['servings' => 0]));
            self::fail('Expected schema error.');
        } catch (ValidationException $error) {
            self::assertStringContainsString('/servings', $error->getMessage());
        }
    }
}
