<?php

declare(strict_types=1);

namespace Tests;

use App\Import\CanonicalRecipe;
use App\Import\PlainTextRecipe;
use App\Import\SchemaOrgRecipe;
use App\Import\SignedReview;
use App\Repository\ImportReceiptRepository;
use App\Service\RecipeImportService;

abstract class ImportTestCase extends DatabaseTestCase
{
    protected RecipeImportService $imports;
    protected CanonicalRecipe $canonical;

    protected function setUp(): void
    {
        parent::setUp();
        $this->canonical = new CanonicalRecipe(dirname(__DIR__) . '/schemas/recipe-v1.schema.json');
        $this->imports = new RecipeImportService(
            $this->pdo, $this->canonical, new SchemaOrgRecipe(), new PlainTextRecipe(), new SignedReview('test-secret'),
            $this->ingredients, $this->ingredientService, $this->recipeService, new ImportReceiptRepository($this->pdo),
        );
    }

    protected function document(array $changes = []): string
    {
        return CanonicalRecipe::encode(array_replace([
            'format' => 'mealplanner.recipe', 'version' => 1, 'name' => 'Lime soup', 'servings' => 2,
            'ingredients' => [['name' => 'lime', 'quantity' => 1, 'unit' => 'item', 'original_text' => '  1 lime, juiced  ']],
            'instructions' => ['Squeeze the lime.', 'Make soup.'], 'tags' => ['Quick'],
        ], $changes));
    }
}
