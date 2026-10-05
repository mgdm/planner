<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class PurchaseOptionRepository
{
    public function __construct(private PDO $pdo) {}

    public function forIngredient(int $ingredientId): array
    {
        $query = $this->pdo->prepare('SELECT * FROM ingredient_purchase_options WHERE ingredient_id=? ORDER BY preferred DESC, quantity, id');
        $query->execute([$ingredientId]);
        return $query->fetchAll();
    }

    public function allByIngredient(): array
    {
        $result = [];
        foreach ($this->pdo->query('SELECT * FROM ingredient_purchase_options ORDER BY ingredient_id, preferred DESC, quantity, id')->fetchAll() as $option) {
            $result[(int) $option['ingredient_id']][] = $option;
        }
        return $result;
    }

    public function find(int $id): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM ingredient_purchase_options WHERE id=?');
        $query->execute([$id]);
        return $query->fetch() ?: null;
    }

    public function save(array $data, ?int $id = null): int
    {
        if ($data['preferred']) {
            $query = $this->pdo->prepare('UPDATE ingredient_purchase_options SET preferred=0 WHERE ingredient_id=?');
            $query->execute([$data['ingredient_id']]);
        }
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO ingredient_purchase_options (ingredient_id, quantity, unit, label, preferred) VALUES (:ingredient_id, :quantity, :unit, :label, :preferred)')->execute($data);
            return (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare("UPDATE ingredient_purchase_options SET ingredient_id=:ingredient_id, quantity=:quantity, unit=:unit, label=:label, preferred=:preferred, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=:id")->execute($data + ['id' => $id]);
        return $id;
    }

    public function delete(int $id): bool
    {
        $query = $this->pdo->prepare('DELETE FROM ingredient_purchase_options WHERE id=?');
        $query->execute([$id]);
        return $query->rowCount() > 0;
    }
}
