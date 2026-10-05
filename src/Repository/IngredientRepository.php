<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Transaction;
use PDO;

final class IngredientRepository
{
    public function __construct(private PDO $pdo) {}

    public function all(): array
    {
        return $this->pdo->query('SELECT * FROM ingredients ORDER BY name COLLATE NOCASE, id')->fetchAll();
    }

    public function categories(): array
    {
        return $this->pdo->query("SELECT category FROM ingredients WHERE category IS NOT NULL AND trim(category) <> '' GROUP BY category COLLATE NOCASE ORDER BY category COLLATE NOCASE")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function find(int $id): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM ingredients WHERE id = ?');
        $query->execute([$id]);
        $ingredient = $query->fetch();
        if ($ingredient === false) {
            return null;
        }
        $query = $this->pdo->prepare('SELECT alias FROM ingredient_aliases WHERE ingredient_id = ? ORDER BY alias COLLATE NOCASE');
        $query->execute([$id]);
        $ingredient['aliases'] = $query->fetchAll(PDO::FETCH_COLUMN);
        return $ingredient;
    }

    public function match(string $name): ?array
    {
        $query = $this->pdo->prepare('SELECT id FROM ingredients WHERE name = :name COLLATE NOCASE UNION SELECT ingredient_id FROM ingredient_aliases WHERE alias = :name COLLATE NOCASE');
        $query->execute(['name' => trim($name)]);
        $id = $query->fetchColumn();
        return $id === false ? null : $this->find((int) $id);
    }

    /** Saves the canonical ingredient and replaces its aliases atomically. */
    public function save(array $data, ?int $id = null): int
    {
        return Transaction::run($this->pdo, function () use ($data, $id): int {
            // Names and aliases share one namespace, including during concurrent writes.
            foreach ([$data['name'], ...$data['aliases']] as $name) {
                $owner = $this->match($name);
                if ($owner !== null && (int) $owner['id'] !== $id) {
                    throw new \App\Service\ValidationException(['name' => 'Name or alias already belongs to ' . $owner['name'] . '.']);
                }
            }
            $values = array_intersect_key($data, array_flip(['name', 'category', 'perishability', 'use_within_days']));
            if ($id === null) {
                $this->pdo->prepare('INSERT INTO ingredients (name, category, perishability, use_within_days) VALUES (:name, :category, :perishability, :use_within_days)')->execute($values);
                $id = (int) $this->pdo->lastInsertId();
            } else {
                $values['id'] = $id;
                $this->pdo->prepare("UPDATE ingredients SET name=:name, category=:category, perishability=:perishability, use_within_days=:use_within_days, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=:id")->execute($values);
            }
            $this->pdo->prepare('DELETE FROM ingredient_aliases WHERE ingredient_id = ?')->execute([$id]);
            $insert = $this->pdo->prepare('INSERT INTO ingredient_aliases (ingredient_id, alias) VALUES (?, ?)');
            foreach ($data['aliases'] as $alias) {
                $insert->execute([$id, $alias]);
            }
            return $id;
        });
    }

    public function delete(int $id): bool
    {
        $query = $this->pdo->prepare('DELETE FROM ingredients WHERE id = ?');
        $query->execute([$id]);
        return $query->rowCount() > 0;
    }
}
