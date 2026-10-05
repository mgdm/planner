<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class MealPlanRepository
{
    private const SELECT = 'SELECT e.*, r.name AS recipe_name, r.prep_time_minutes, r.cook_time_minutes, r.freezable FROM meal_plan_entries e LEFT JOIN recipes r ON r.id = e.recipe_id';

    public function __construct(private PDO $pdo) {}

    public function between(string $start, string $end): array
    {
        $query = $this->pdo->prepare(self::SELECT . ' WHERE e.date BETWEEN ? AND ? ORDER BY e.date, e.meal_slot');
        $query->execute([$start, $end]);
        return $query->fetchAll();
    }

    public function find(int $id): ?array
    {
        $query = $this->pdo->prepare(self::SELECT . ' WHERE e.id = ?');
        $query->execute([$id]);
        return $query->fetch() ?: null;
    }

    public function at(string $date, string $slot): ?array
    {
        $query = $this->pdo->prepare(self::SELECT . ' WHERE e.date = ? AND e.meal_slot = ?');
        $query->execute([$date, $slot]);
        return $query->fetch() ?: null;
    }

    /** @return list<array<string, mixed>> */
    public function shoppingIngredients(string $start, string $end): array
    {
        $query = $this->pdo->prepare(
            'SELECT e.id AS entry_id, e.date, e.meal_slot, e.portions_prepared,
                    r.id AS recipe_id, r.name AS recipe_name, r.servings AS recipe_servings,
                    ri.ingredient_id, ri.quantity, ri.unit, ri.optional,
                    i.name AS ingredient_name, i.category
             FROM meal_plan_entries e
             JOIN recipes r ON r.id=e.recipe_id
             JOIN recipe_ingredients ri ON ri.recipe_id=r.id
             JOIN ingredients i ON i.id=ri.ingredient_id
             WHERE e.date BETWEEN ? AND ? AND e.status=\'planned\'
               AND e.freezer_batch_id IS NULL
             ORDER BY e.date, e.meal_slot, ri.position'
        );
        $query->execute([$start, $end]);
        return $query->fetchAll();
    }

    /** Called inside the planning service's write transaction. */
    public function save(array $data, ?int $id = null): int
    {
        $values = array_intersect_key($data + ['automatic' => 0, 'explanation' => '', 'freezer_batch_id' => null, 'freezer_portions' => null, 'portions_prepared' => null], array_flip(['date', 'meal_slot', 'recipe_id', 'servings', 'portions_prepared', 'status', 'locked', 'notes', 'automatic', 'explanation', 'freezer_batch_id', 'freezer_portions']));
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO meal_plan_entries (date, meal_slot, recipe_id, servings, portions_prepared, status, locked, notes, automatic, explanation, freezer_batch_id, freezer_portions) VALUES (:date, :meal_slot, :recipe_id, :servings, :portions_prepared, :status, :locked, :notes, :automatic, :explanation, :freezer_batch_id, :freezer_portions)')->execute($values);
            return (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare("UPDATE meal_plan_entries SET date=:date, meal_slot=:meal_slot, recipe_id=:recipe_id, servings=:servings, portions_prepared=:portions_prepared, status=:status, locked=:locked, notes=:notes, automatic=:automatic, explanation=:explanation, freezer_batch_id=:freezer_batch_id, freezer_portions=:freezer_portions, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=:id")->execute($values + ['id' => $id]);
        return $id;
    }

    public function setLocked(int $id, bool $locked): void
    {
        $this->pdo->prepare("UPDATE meal_plan_entries SET locked=?, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=?")->execute([(int) $locked, $id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM meal_plan_entries WHERE id=?')->execute([$id]);
    }
}
