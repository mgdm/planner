<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\IngredientRepository;
use PDOException;

final class IngredientService
{
    public function __construct(private IngredientRepository $ingredients) {}

    public function all(): array
    {
        return $this->ingredients->all();
    }

    public function categories(): array
    {
        return $this->ingredients->categories();
    }

    public function get(int $id): array
    {
        return $this->ingredients->find($id) ?? throw new NotFoundException('Ingredient not found.');
    }

    public function save(array $input, ?int $id = null): int
    {
        if ($id !== null) {
            $this->get($id);
        }
        $name = Input::text($input['name'] ?? '', 'name');
        if ($name === '') {
            throw new ValidationException(['name' => 'Ingredient name is required.']);
        }
        $perishability = Input::text($input['perishability'] ?? 'none', 'perishability');
        if (!in_array($perishability, ['none', 'low', 'medium', 'high'], true)) {
            throw new ValidationException(['perishability' => 'Choose a valid perishability.']);
        }
        $aliases = Input::labels($input['aliases'] ?? [], 'aliases', "\n");
        $aliases = array_values(array_filter($aliases, static fn (string $alias): bool => strcasecmp($alias, $name) !== 0));
        return $this->ingredients->save([
            'name' => $name,
            'category' => Input::text($input['category'] ?? '', 'category') ?: null,
            'perishability' => $perishability,
            'use_within_days' => Input::integer($input['use_within_days'] ?? null, 'use_within_days', 1, true),
            'aliases' => $aliases,
        ], $id);
    }

    public function delete(int $id): void
    {
        $this->get($id);
        try {
            $this->ingredients->delete($id);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) !== 19) {
                throw $error;
            }
            throw new ValidationException(['ingredient' => 'This ingredient is used by a recipe. Remove it from recipes before deleting it.']);
        }
    }
}
