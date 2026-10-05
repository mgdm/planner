<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class ShoppingListRepository
{
    public function __construct(private PDO $pdo) {}

    public function all(): array
    {
        return $this->pdo->query('SELECT l.*, count(i.id) AS item_count FROM shopping_lists l LEFT JOIN shopping_list_items i ON i.shopping_list_id=l.id GROUP BY l.id ORDER BY l.created_at DESC, l.id DESC')->fetchAll();
    }

    public function find(int $id): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM shopping_lists WHERE id=?');
        $query->execute([$id]);
        $list = $query->fetch();
        if ($list === false) {
            return null;
        }
        $query = $this->pdo->prepare("SELECT * FROM shopping_list_items WHERE shopping_list_id=? ORDER BY CASE state WHEN 'needed' THEN 0 WHEN 'already_have' THEN 1 ELSE 2 END, category COLLATE NOCASE, position, name COLLATE NOCASE, id");
        $query->execute([$id]);
        $list['items'] = $query->fetchAll();
        $sources = $this->pdo->prepare('SELECT * FROM shopping_list_item_sources WHERE shopping_list_item_id=? ORDER BY meal_date, meal_slot, id');
        foreach ($list['items'] as &$item) {
            $sources->execute([$item['id']]);
            $item['sources'] = $sources->fetchAll();
        }
        unset($item);
        return $list;
    }

    public function create(array $data): int
    {
        $query = $this->pdo->prepare('INSERT INTO shopping_lists (title, starts_on, ends_on, include_optional) VALUES (:title, :starts_on, :ends_on, :include_optional)');
        $query->execute($data);
        return (int) $this->pdo->lastInsertId();
    }

    public function touch(int $id): void
    {
        $this->pdo->prepare("UPDATE shopping_lists SET updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=?")->execute([$id]);
    }

    public function findItem(int $listId, int $itemId): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM shopping_list_items WHERE shopping_list_id=? AND id=?');
        $query->execute([$listId, $itemId]);
        return $query->fetch() ?: null;
    }

    public function saveItem(int $listId, array $data, ?int $id = null): int
    {
        $fields = ['ingredient_id', 'aggregation_key', 'name', 'category', 'quantity', 'unit', 'state', 'manual', 'position', 'notes'];
        $values = array_intersect_key($data, array_flip($fields));
        $values['shopping_list_id'] = $listId;
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO shopping_list_items (shopping_list_id, ingredient_id, aggregation_key, name, category, quantity, unit, state, manual, position, notes) VALUES (:shopping_list_id, :ingredient_id, :aggregation_key, :name, :category, :quantity, :unit, :state, :manual, :position, :notes)')->execute($values);
            return (int) $this->pdo->lastInsertId();
        }
        $values['id'] = $id;
        $this->pdo->prepare("UPDATE shopping_list_items SET ingredient_id=:ingredient_id, aggregation_key=:aggregation_key, name=:name, category=:category, quantity=:quantity, unit=:unit, state=:state, manual=:manual, position=:position, notes=:notes, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE shopping_list_id=:shopping_list_id AND id=:id")->execute($values);
        return $id;
    }

    public function replaceSources(int $itemId, array $sources): void
    {
        $this->pdo->prepare('DELETE FROM shopping_list_item_sources WHERE shopping_list_item_id=?')->execute([$itemId]);
        $insert = $this->pdo->prepare('INSERT INTO shopping_list_item_sources (shopping_list_item_id, meal_plan_entry_id, recipe_id, recipe_name, required_quantity, required_unit, meal_date, meal_slot) VALUES (:shopping_list_item_id, :meal_plan_entry_id, :recipe_id, :recipe_name, :required_quantity, :required_unit, :meal_date, :meal_slot)');
        foreach ($sources as $source) {
            $insert->execute([
                'shopping_list_item_id' => $itemId,
                'meal_plan_entry_id' => $source['entry_id'],
                'recipe_id' => $source['recipe_id'],
                'recipe_name' => $source['recipe_name'],
                'required_quantity' => $source['quantity'],
                'required_unit' => $source['unit'],
                'meal_date' => $source['date'],
                'meal_slot' => $source['meal_slot'],
            ]);
        }
    }

    public function deleteGeneratedExcept(int $listId, array $keys): void
    {
        $query = 'DELETE FROM shopping_list_items WHERE shopping_list_id=? AND manual=0';
        $params = [$listId];
        if ($keys !== []) {
            $query .= ' AND aggregation_key NOT IN (' . implode(',', array_fill(0, count($keys), '?')) . ')';
            $params = [...$params, ...$keys];
        }
        $this->pdo->prepare($query)->execute($params);
    }

    public function deleteItem(int $listId, int $itemId): bool
    {
        $query = $this->pdo->prepare('DELETE FROM shopping_list_items WHERE shopping_list_id=? AND id=?');
        $query->execute([$listId, $itemId]);
        return $query->rowCount() > 0;
    }

    public function delete(int $id): bool
    {
        $query = $this->pdo->prepare('DELETE FROM shopping_lists WHERE id=?');
        $query->execute([$id]);
        return $query->rowCount() > 0;
    }
}
