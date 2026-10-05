<?php

declare(strict_types=1);

namespace Tests;

use App\Database\Connection;
use App\Database\Migrator;
use App\Repository\IngredientRepository;
use App\Repository\RecipeRepository;
use App\Service\IngredientService;
use App\Service\RecipeService;
use PDO;
use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;
    protected IngredientRepository $ingredients;
    protected RecipeRepository $recipes;
    protected IngredientService $ingredientService;
    protected RecipeService $recipeService;

    protected function setUp(): void
    {
        $this->pdo = Connection::open(':memory:');
        (new Migrator($this->pdo, dirname(__DIR__) . '/database/migrations'))->migrate();
        $this->ingredients = new IngredientRepository($this->pdo);
        $this->recipes = new RecipeRepository($this->pdo);
        $this->ingredientService = new IngredientService($this->ingredients);
        $this->recipeService = new RecipeService($this->recipes, $this->ingredients);
    }

    protected function ingredient(string $name = 'Coriander'): int
    {
        return $this->ingredientService->save(['name' => $name, 'perishability' => 'high', 'use_within_days' => 4]);
    }

    protected function recipe(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Coriander soup', 'servings' => 4, 'prep_time_minutes' => 0,
            'cook_time_minutes' => 20, 'instructions' => "Chop.\nSimmer.", 'source_url' => 'https://example.com/soup',
            'freezable' => 1, 'tags' => ['Quick', 'quick', 'vegetarian'],
            'ingredients' => [['ingredient_id' => $this->ingredient(), 'quantity' => '0.5', 'unit' => 'grams', 'preparation' => 'chopped', 'optional' => 1, 'original_text' => '  half a gram, chopped  ']],
        ], $overrides);
    }
}
