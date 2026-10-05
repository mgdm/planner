<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class EventRepository
{
    public function __construct(private PDO $pdo) {}

    public function between(string $start, string $end): array
    {
        $query = $this->pdo->prepare('SELECT * FROM events WHERE date BETWEEN ? AND ? ORDER BY date, meal_slot');
        $query->execute([$start, $end]);
        return $query->fetchAll();
    }

    public function find(int $id): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM events WHERE id=?');
        $query->execute([$id]);
        return $query->fetch() ?: null;
    }

    public function at(string $date, string $slot): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM events WHERE date=? AND meal_slot=?');
        $query->execute([$date, $slot]);
        return $query->fetch() ?: null;
    }

    /** Called inside the planning service's write transaction. */
    public function save(array $data, ?int $id = null): int
    {
        $values = array_intersect_key($data, array_flip(['date', 'meal_slot', 'description', 'blocks_meal']));
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO events (date, meal_slot, description, blocks_meal) VALUES (:date, :meal_slot, :description, :blocks_meal)')->execute($values);
            return (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare("UPDATE events SET date=:date, meal_slot=:meal_slot, description=:description, blocks_meal=:blocks_meal, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=:id")->execute($values + ['id' => $id]);
        return $id;
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM events WHERE id=?')->execute([$id]);
    }
}
