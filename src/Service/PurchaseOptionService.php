<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Transaction;
use App\Repository\IngredientRepository;
use App\Repository\PurchaseOptionRepository;
use App\Support\UnitNormalizer;
use PDO;

final class PurchaseOptionService
{
    public function __construct(private PDO $pdo, private PurchaseOptionRepository $options, private IngredientRepository $ingredients, private UnitNormalizer $units) {}

    public function forIngredient(int $ingredientId): array
    {
        $ingredient = $this->ingredients->find($ingredientId) ?? throw new NotFoundException('Ingredient not found.');
        return ['ingredient' => $ingredient, 'options' => $this->options->forIngredient($ingredientId)];
    }

    public function save(int $ingredientId, array $input, ?int $id = null): int
    {
        if ($this->ingredients->find($ingredientId) === null) {
            throw new NotFoundException('Ingredient not found.');
        }
        if ($id !== null) {
            $current = $this->options->find($id);
            if ($current === null || (int) $current['ingredient_id'] !== $ingredientId) {
                throw new NotFoundException('Purchase option not found.');
            }
        }
        $quantity = Input::number($input['quantity'] ?? null, 'quantity', 0.000001);
        $unit = strtolower(Input::text($input['unit'] ?? '', 'unit'));
        if ($unit === '') {
            throw new ValidationException(['unit' => 'Package unit is required.']);
        }
        $label = Input::text($input['label'] ?? '', 'label');
        if ($label === '') {
            $label = $this->units->format($quantity) . ' ' . $unit;
        }
        foreach ($this->options->forIngredient($ingredientId) as $option) {
            if ((int) $option['id'] !== $id && abs((float) $option['quantity'] - $quantity) < 0.000001 && $option['unit'] === $unit) {
                throw new ValidationException(['quantity' => 'That package size is already configured for this ingredient.']);
            }
        }
        return Transaction::run($this->pdo, fn (): int => $this->options->save([
            'ingredient_id' => $ingredientId,
            'quantity' => $quantity,
            'unit' => $unit,
            'label' => $label,
            'preferred' => Input::boolean($input['preferred'] ?? false, 'preferred'),
        ], $id));
    }

    public function delete(int $ingredientId, int $id): void
    {
        $option = $this->options->find($id);
        if ($option === null || (int) $option['ingredient_id'] !== $ingredientId) {
            throw new NotFoundException('Purchase option not found.');
        }
        $this->options->delete($id);
    }

    public function suggestions(array $item): array
    {
        if ($item['ingredient_id'] === null || $item['quantity'] === null) {
            return [];
        }
        $required = $this->units->normalize((float) $item['quantity'], $item['unit']);
        $suggestions = [];
        foreach ($this->options->forIngredient((int) $item['ingredient_id']) as $option) {
            $package = $this->units->normalize((float) $option['quantity'], $option['unit']);
            if ($package['unit'] !== $required['unit'] || $package['quantity'] === null || $package['quantity'] <= 0) {
                continue;
            }
            $count = (int) ceil(((float) $required['quantity'] / $package['quantity']) - 0.000000001);
            $surplus = $count * $package['quantity'] - (float) $required['quantity'];
            $suggestions[] = $option + [
                'packs' => $count,
                'buy_quantity' => $this->units->format($count * (float) $option['quantity']),
                'surplus' => $this->units->format(max(0, $surplus)),
                'surplus_unit' => $package['unit'],
                'waste_ratio' => $surplus / $package['quantity'],
            ];
        }
        usort($suggestions, static fn (array $a, array $b): int => ((int) $b['preferred'] <=> (int) $a['preferred']) ?: ($a['waste_ratio'] <=> $b['waste_ratio']) ?: ((int) $a['id'] <=> (int) $b['id']));
        return $suggestions;
    }
}
