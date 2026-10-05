<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\IngredientRepository;
use App\Repository\RecipeRepository;
use App\Support\HttpUrl;
use PDOException;

final class RecipeService
{
    public function __construct(private RecipeRepository $recipes, private IngredientRepository $ingredients) {}

    public function search(array $filters = []): array
    {
        return $this->recipes->all(
            Input::text($filters['q'] ?? '', 'search'),
            Input::text($filters['tag'] ?? '', 'tag'),
            Input::integer($filters['ingredient_id'] ?? null, 'ingredient_id', 1, true),
            (bool) Input::boolean($filters['freezable'] ?? false, 'freezable'),
        );
    }

    public function get(int $id): array
    {
        return $this->recipes->find($id) ?? throw new NotFoundException('Recipe not found.');
    }

    public function save(array $input, ?int $id = null): int
    {
        if ($id !== null) {
            $this->get($id);
        }
        $name = Input::text($input['name'] ?? '', 'name');
        if ($name === '') {
            throw new ValidationException(['name' => 'Recipe name is required.']);
        }
        $url = Input::text($input['source_url'] ?? '', 'source_url');
        if ($url !== '' && HttpUrl::normalize($url) === null) {
            throw new ValidationException(['source_url' => 'Source URL must be an HTTP or HTTPS URL.']);
        }
        $url = $url === '' ? null : HttpUrl::normalize($url);
        $rows = $input['ingredients'] ?? [];
        if (!is_array($rows)) {
            throw new ValidationException(['ingredients' => 'Ingredients must be a list.']);
        }
        $ingredients = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new ValidationException(['ingredients' => 'Each ingredient must be a structured row.']);
            }
            if (Input::boolean($row['remove'] ?? false, 'remove')) {
                continue;
            }
            // An entirely blank form row is a placeholder; a partially filled one is an error.
            $content = array_diff_key($row, array_flip(['optional', 'remove']));
            if (!Input::boolean($row['optional'] ?? false, 'optional') && count(array_filter($content, static fn (mixed $value): bool => $value !== '' && $value !== null)) === 0) {
                continue;
            }
            $ingredientId = Input::integer($row['ingredient_id'] ?? null, 'ingredient_id', 1);
            if ($this->ingredients->find($ingredientId) === null) {
                throw new ValidationException(['ingredients' => 'Choose an existing canonical ingredient.']);
            }
            $quantity = $row['quantity'] ?? null;
            if ($quantity === '') {
                $quantity = null;
            }
            if ($quantity !== null && ((!is_string($quantity) && !is_int($quantity) && !is_float($quantity)) || !is_numeric($quantity) || !is_finite((float) $quantity) || (float) $quantity <= 0)) {
                throw new ValidationException(['quantity' => 'Quantity must be a positive number or left blank.']);
            }
            $unit = strtolower(Input::text($row['unit'] ?? '', 'unit'));
            $unit = match ($unit) {
                'gram', 'grams' => 'g', 'kilogram', 'kilograms' => 'kg',
                'millilitre', 'millilitres', 'milliliter', 'milliliters' => 'ml',
                'litre', 'litres', 'liter', 'liters' => 'l', 'items' => 'item',
                default => $unit,
            };
            $ingredients[] = [
                'ingredient_id' => $ingredientId,
                'quantity' => $quantity === null ? null : (float) $quantity,
                'unit' => $unit === '' ? null : $unit,
                'preparation' => Input::text($row['preparation'] ?? '', 'preparation') ?: null,
                'optional' => Input::boolean($row['optional'] ?? false, 'optional'),
                'original_text' => Input::text($row['original_text'] ?? '', 'original_text', false),
            ];
        }
        return $this->recipes->save([
            'name' => $name,
            'servings' => Input::integer($input['servings'] ?? null, 'servings', 1),
            'prep_time_minutes' => Input::integer($input['prep_time_minutes'] ?? null, 'prep_time_minutes', 0, true),
            'cook_time_minutes' => Input::integer($input['cook_time_minutes'] ?? null, 'cook_time_minutes', 0, true),
            'instructions' => Input::text($input['instructions'] ?? '', 'instructions', false),
            'source_url' => $url,
            'freezable' => Input::boolean($input['freezable'] ?? false, 'freezable'),
            'tags' => array_map(strtolower(...), Input::labels($input['tags'] ?? [], 'tags')),
            'ingredients' => $ingredients,
        ], $id);
    }

    public function delete(int $id): void
    {
        $this->get($id);
        try {
            $this->recipes->delete($id);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) !== 19) {
                throw $error;
            }
            throw new ValidationException(['recipe' => 'This recipe is referenced by the calendar or freezer. Clear those references before deleting it.']);
        }
    }
}
