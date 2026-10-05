<?php

declare(strict_types=1);

namespace Tests;

use App\Service\NotFoundException;
use App\Service\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

final class IngredientTest extends DatabaseTestCase
{
    public function testCrudAndAliasMatching(): void
    {
        $id = $this->ingredientService->save(['name' => ' Spring onion ', 'aliases' => "scallion\nGreen onion\nSCALLION\nSpring onion", 'category' => 'Vegetable', 'perishability' => 'high', 'use_within_days' => '5']);
        self::assertCount(1, $this->ingredients->all());
        self::assertSame($id, $this->ingredients->match(' GREEN ONION ')['id']);
        self::assertSame($id, $this->ingredients->match('spring ONION')['id']);
        self::assertCount(2, $this->ingredients->find($id)['aliases']);
        $this->ingredientService->save(['name' => 'Scallions', 'aliases' => ['Spring onions']], $id);
        self::assertNull($this->ingredients->match('green onion'));
        self::assertSame('Scallions', $this->ingredients->find($id)['name']);
        $this->ingredientService->delete($id);
        self::assertNull($this->ingredients->find($id));
        self::assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM ingredient_aliases')->fetchColumn());
    }

    public function testCategoriesAreReusableCaseInsensitiveAndSorted(): void
    {
        $this->ingredientService->save(['name' => 'Salt', 'category' => 'Pantry']);
        $this->ingredientService->save(['name' => 'Flour', 'category' => 'pantry']);
        $this->ingredientService->save(['name' => 'Apple', 'category' => 'Fruit']);
        $this->ingredientService->save(['name' => 'Water']);

        self::assertSame(['Fruit', 'Pantry'], $this->ingredientService->categories());
    }

    public function testAliasConflictRollsBackRenameAndAliases(): void
    {
        $first = $this->ingredientService->save(['name' => 'Coriander', 'aliases' => ['Cilantro']]);
        $second = $this->ingredientService->save(['name' => 'Onion', 'aliases' => ['Onions']]);
        try {
            $this->ingredientService->save(['name' => 'Renamed onion', 'aliases' => ['cilantro']], $second);
            self::fail('Expected duplicate alias rejection.');
        } catch (ValidationException) {
            self::assertSame('Onion', $this->ingredients->find($second)['name']);
            self::assertSame(['Onions'], $this->ingredients->find($second)['aliases']);
            self::assertSame($first, $this->ingredients->match('cilantro')['id']);
        }
    }

    public function testCanonicalNameCannotCollideWithAlias(): void
    {
        $this->ingredientService->save(['name' => 'Coriander', 'aliases' => ['Cilantro']]);
        $this->expectException(ValidationException::class);
        $this->ingredientService->save(['name' => 'CILANTRO']);
    }

    public function testAliasCannotCollideWithCanonicalName(): void
    {
        $this->ingredient();
        $this->expectException(ValidationException::class);
        $this->ingredientService->save(['name' => 'Onion', 'aliases' => ['coriander']]);
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidIngredientInput(array $input): void
    {
        $this->expectException(ValidationException::class);
        $this->ingredientService->save($input);
    }

    public static function invalidInputs(): iterable
    {
        yield [['name' => ' ']];
        yield [['name' => 'Salt', 'perishability' => 'forever']];
        yield [['name' => 'Salt', 'use_within_days' => 0]];
        yield [['name' => 'Salt', 'use_within_days' => '1.5']];
        yield [['name' => ['Salt']]];
        yield [['name' => 'Salt', 'aliases' => [['bad']]]];
    }

    public function testReferencedIngredientCannotBeDeleted(): void
    {
        $data = $this->recipe();
        $id = $this->recipeService->save($data);
        try {
            $this->ingredientService->delete($data['ingredients'][0]['ingredient_id']);
            self::fail('Expected referenced ingredient rejection.');
        } catch (ValidationException) {
            self::assertCount(1, $this->recipes->find($id)['ingredients']);
        }
        $this->recipeService->delete($id);
        $this->ingredientService->delete($data['ingredients'][0]['ingredient_id']);
        self::assertSame([], $this->ingredients->all());
    }

    public function testUpdatingMissingIngredientFails(): void
    {
        $this->expectException(NotFoundException::class);
        $this->ingredientService->save(['name' => 'Salt'], 999);
    }
}
