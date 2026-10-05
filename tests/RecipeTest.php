<?php

declare(strict_types=1);

namespace Tests;

use App\Service\NotFoundException;
use App\Service\ValidationException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecipeTest extends DatabaseTestCase
{
    public function testRecipeCrudPreservesTextNormalizesUnitsAndReplacesChildren(): void
    {
        $data = $this->recipe();
        $id = $this->recipeService->save($data);
        $recipe = $this->recipes->find($id);
        self::assertSame('Coriander soup', $recipe['name']);
        self::assertSame(4, $recipe['servings']);
        self::assertSame(0, $recipe['prep_time_minutes']);
        self::assertSame(['quick', 'vegetarian'], $recipe['tags']);
        self::assertSame('g', $recipe['ingredients'][0]['unit']);
        self::assertSame(0.5, $recipe['ingredients'][0]['quantity']);
        self::assertSame('  half a gram, chopped  ', $recipe['ingredients'][0]['original_text']);
        self::assertSame(1, $recipe['ingredients'][0]['optional']);
        self::assertNotEmpty($recipe['created_at']);
        $data['name'] = 'New soup';
        $data['ingredients'][] = ['ingredient_id' => $data['ingredients'][0]['ingredient_id'], 'unit' => 'handful'];
        $data['tags'] = ['Winter'];
        $this->recipeService->save($data, $id);
        self::assertSame('New soup', $this->recipes->find($id)['name']);
        self::assertSame(['winter'], $this->recipes->find($id)['tags']);
        self::assertCount(2, $this->recipes->find($id)['ingredients']);
        $data['ingredients'] = [];
        $data['tags'] = [];
        $this->recipeService->save($data, $id);
        self::assertSame([], $this->recipes->find($id)['ingredients']);
        self::assertSame([], $this->recipes->find($id)['tags']);
        $this->recipeService->delete($id);
        self::assertNull($this->recipes->find($id));
        self::assertCount(1, $this->ingredients->all());
    }

    public function testDeletingRecipeCascadesChildren(): void
    {
        $id = $this->recipeService->save($this->recipe());
        $this->recipes->delete($id);
        self::assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM recipe_ingredients')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT count(*) FROM recipe_tags')->fetchColumn());
    }

    public function testPlanningCandidatesHydrateRecipeIngredientsAndTags(): void
    {
        $id = $this->recipeService->save($this->recipe());
        $candidates = $this->recipes->planningCandidates();
        self::assertSame([$id], array_keys($candidates));
        self::assertSame(['quick', 'vegetarian'], $candidates[$id]['tags']);
        self::assertSame('Coriander', $candidates[$id]['ingredients'][0]['name']);
        self::assertSame('high', $candidates[$id]['ingredients'][0]['perishability']);
        self::assertSame(4, $candidates[$id]['ingredients'][0]['use_within_days']);
    }

    public function testFiltersCombineAndSearchTreatsWildcardsLiterally(): void
    {
        $data = $this->recipe(['name' => '100% soup']);
        $id = $this->recipeService->save($data);
        $this->recipeService->save(['name' => 'Other soup', 'servings' => 1]);
        self::assertSame([$id], array_column($this->recipeService->search(['q' => '%', 'tag' => 'QUICK', 'ingredient_id' => $data['ingredients'][0]['ingredient_id'], 'freezable' => '1']), 'id'));
        self::assertCount(2, $this->recipeService->search(['q' => 'SOUP']));
        self::assertSame([], $this->recipeService->search(['tag' => 'missing']));
        self::assertSame([], $this->recipeService->search(['q' => "' OR 1=1 --"]));
    }

    public function testRepositoryRollsBackEntireAggregateOnForeignKeyFailure(): void
    {
        $id = $this->recipeService->save($this->recipe());
        $before = $this->recipes->find($id);
        $data = $before;
        $data['name'] = 'Should roll back';
        $data['ingredients'] = [['ingredient_id' => 99999, 'quantity' => 1, 'unit' => 'g', 'preparation' => null, 'optional' => 0, 'original_text' => 'bad']];
        $data['tags'] = ['changed'];
        try {
            $this->recipes->save($data, $id);
            self::fail('Expected foreign key failure.');
        } catch (PDOException) {
            self::assertSame($before, $this->recipes->find($id));
        }
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidRecipeInputDoesNotPersist(array $override): void
    {
        try {
            $this->recipeService->save(array_replace(['name' => 'Soup', 'servings' => 2], $override));
            self::fail('Expected validation failure.');
        } catch (ValidationException) {
            self::assertSame([], $this->recipes->all());
        }
    }

    public static function invalidInputs(): iterable
    {
        yield [['name' => ' ']];
        yield [['servings' => 0]];
        yield [['servings' => '1.5']];
        yield [['prep_time_minutes' => -1]];
        yield [['cook_time_minutes' => true]];
        yield [['source_url' => 'javascript:alert(1)']];
        yield [['freezable' => 'maybe']];
        yield [['ingredients' => [['ingredient_id' => 999]]]];
        yield [['ingredients' => [['quantity' => 2]]]];
        yield [['ingredients' => [['ingredient_id' => '', 'quantity' => '0']]]];
        yield [['ingredients' => 'bad']];
        yield [['tags' => [['bad']]]];
    }

    #[DataProvider('invalidQuantities')]
    public function testInvalidQuantitiesAreRejected(mixed $quantity): void
    {
        $ingredient = $this->ingredient();
        $this->expectException(ValidationException::class);
        $this->recipeService->save(['name' => 'Soup', 'servings' => 1, 'ingredients' => [['ingredient_id' => $ingredient, 'quantity' => $quantity]]]);
    }

    public static function invalidQuantities(): iterable
    {
        foreach ([0, -1, 'some', INF, NAN, true, []] as $quantity) {
            yield [$quantity];
        }
    }

    public function testBlankAndRemovedRowsAreIgnored(): void
    {
        $id = $this->recipeService->save(['name' => 'Soup', 'servings' => 1, 'ingredients' => [
            ['ingredient_id' => '', 'quantity' => '', 'unit' => ''],
            ['ingredient_id' => 999, 'remove' => '1'],
        ]]);
        self::assertSame([], $this->recipes->find($id)['ingredients']);
    }

    public function testMissingRecipeIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->recipeService->save(['name' => 'Missing', 'servings' => 1], 999);
    }
}
