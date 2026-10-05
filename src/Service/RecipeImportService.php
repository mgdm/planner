<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Transaction;
use App\Import\CanonicalRecipe;
use App\Import\PlainTextRecipe;
use App\Import\SchemaOrgRecipe;
use App\Import\SignedReview;
use App\Repository\IngredientRepository;
use App\Repository\ImportReceiptRepository;
use PDO;

final class RecipeImportService
{
    public function __construct(
        private PDO $pdo,
        private CanonicalRecipe $canonical,
        private SchemaOrgRecipe $schemaOrg,
        private PlainTextRecipe $plainText,
        private SignedReview $reviews,
        private IngredientRepository $ingredients,
        private IngredientService $ingredientService,
        private RecipeService $recipes,
        private ImportReceiptRepository $receipts,
    ) {}

    public function preview(string $document, string $format, ?int $servingsOverride = null): array
    {
        $warnings = [];
        if ($format === 'schemaorg') {
            $conversion = $this->schemaOrg->convert($this->canonical->decode($document), $servingsOverride);
            $document = CanonicalRecipe::encode($conversion['recipe']);
            $warnings = $conversion['warnings'];
        } elseif ($format === 'plaintext') {
            $conversion = $this->plainText->convert($document);
            $document = CanonicalRecipe::encode($conversion['recipe']);
            $warnings = $conversion['warnings'];
        } elseif ($format !== 'canonical') {
            throw new ValidationException(['format' => 'Choose plain text, canonical JSON, or Schema.org JSON-LD.']);
        }
        $recipe = $this->canonical->validate($document);
        $this->canonical->validate(CanonicalRecipe::encode($recipe));
        return $this->view($recipe, $this->reviews->issue($recipe), $warnings);
    }

    public function review(string $token): array
    {
        $review = $this->reviews->read($token);
        $recipe = $this->canonical->validate(CanonicalRecipe::encode($review['recipe']));
        return $this->view($recipe, $token);
    }

    private function view(array $recipe, string $token, array $warnings = []): array
    {
        $rows = [];
        foreach ($recipe['ingredients'] as $row) {
            $rows[] = ['ingredient' => $row, 'match' => $this->ingredients->match($row['name'])];
        }
        return ['recipe' => $recipe, 'document' => CanonicalRecipe::encode($recipe), 'rows' => $rows, 'review_token' => $token, 'warnings' => $warnings];
    }

    public function commit(string $token, array $mappings, bool $confirmed): int
    {
        if (!$confirmed) {
            throw new ValidationException(['confirmation' => 'Confirm that you have reviewed the recipe and every ingredient.']);
        }
        $review = $this->reviews->read($token);
        $recipe = $this->canonical->validate(CanonicalRecipe::encode($review['recipe']));
        return Transaction::run($this->pdo, function () use ($review, $recipe, $mappings): int {
            $previous = $this->receipts->find($review['id']);
            if ($previous !== null) {
                if ($previous['recipe_id'] === null) {
                    throw new ValidationException(['review' => 'This review was already imported and the recipe has since been deleted. Start a new preview to import it again.']);
                }
                return (int) $previous['recipe_id'];
            }
            if (count($mappings) !== count($recipe['ingredients'])) {
                throw new ValidationException(['mappings' => 'Review and choose a mapping for every ingredient row.']);
            }
            $rows = [];
            $created = [];
            foreach ($recipe['ingredients'] as $index => $row) {
                $mapping = $mappings[$index] ?? null;
                if (!is_array($mapping)) {
                    throw new ValidationException(['mappings' => 'Review ingredient row ' . ($index + 1) . '.']);
                }
                $choice = Input::text($mapping['choice'] ?? '', 'choice');
                if ($choice === 'new') {
                    $name = Input::text($mapping['name'] ?? '', 'name');
                    $key = strtolower($name);
                    // Repeated lines for the same new ingredient share one canonical entry.
                    if (isset($created[$key])) {
                        $id = $created[$key];
                    } else {
                        if ($this->ingredients->match($name) !== null) {
                            throw new ValidationException(['mappings' => "$name already exists as a name or alias. Select the existing ingredient instead."]);
                        }
                        $id = $this->ingredientService->save([
                            'name' => $name, 'category' => $mapping['category'] ?? '',
                            'perishability' => $mapping['perishability'] ?? 'none',
                            'use_within_days' => $mapping['use_within_days'] ?? null,
                        ]);
                        $created[$key] = $id;
                    }
                } else {
                    $id = Input::integer($choice, 'ingredient choice', 1);
                    if ($this->ingredients->find($id) === null) {
                        throw new ValidationException(['mappings' => 'A selected ingredient no longer exists. Choose a current ingredient.']);
                    }
                }
                $rows[] = [
                    'ingredient_id' => $id, 'quantity' => $row['quantity'] ?? null,
                    'unit' => $row['unit'] ?? null, 'preparation' => $row['preparation'] ?? null,
                    'optional' => $row['optional'] ?? false, 'original_text' => $row['original_text'] ?? $row['name'],
                ];
            }
            $id = $this->recipes->save([
                'name' => $recipe['name'], 'servings' => $recipe['servings'],
                'prep_time_minutes' => $recipe['prep_time_minutes'] ?? null,
                'cook_time_minutes' => $recipe['cook_time_minutes'] ?? null,
                'freezable' => $recipe['freezable'] ?? false,
                'source_url' => $recipe['source']['url'] ?? null,
                'instructions' => implode("\n\n", $recipe['instructions']),
                'tags' => $recipe['tags'] ?? [], 'ingredients' => $rows,
            ]);
            $this->receipts->record($review['id'], $id);
            return $id;
        });
    }
}
