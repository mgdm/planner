<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class FreezerBatchRepository
{
    private const SELECT = 'SELECT b.*, r.name AS recipe_name, r.servings AS recipe_servings, r.freezable, (b.portions_available - b.portions_reserved) AS portions_unreserved FROM freezer_batches b JOIN recipes r ON r.id=b.recipe_id';

    public function __construct(private PDO $pdo) {}

    public function all(): array
    {
        return $this->pdo->query(self::SELECT . ' ORDER BY b.frozen_on, b.id')->fetchAll();
    }

    public function usable(): array
    {
        return $this->pdo->query(self::SELECT . ' WHERE b.portions_available > b.portions_reserved ORDER BY b.frozen_on, b.id')->fetchAll();
    }

    public function find(int $id): ?array
    {
        $query = $this->pdo->prepare(self::SELECT . ' WHERE b.id=?');
        $query->execute([$id]);
        return $query->fetch() ?: null;
    }

    public function save(array $data, ?int $id = null): int
    {
        $values = array_intersect_key($data, array_flip(['recipe_id', 'portions_available', 'frozen_on', 'notes']));
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO freezer_batches (recipe_id, portions_available, frozen_on, notes) VALUES (:recipe_id, :portions_available, :frozen_on, :notes)')->execute($values);
            return (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare("UPDATE freezer_batches SET recipe_id=:recipe_id, portions_available=:portions_available, frozen_on=:frozen_on, notes=:notes, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=:id")->execute($values + ['id' => $id]);
        return $id;
    }

    public function reserve(int $id, int $portions): bool
    {
        $query = $this->pdo->prepare("UPDATE freezer_batches SET portions_reserved=portions_reserved+:change, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=:id AND portions_available-portions_reserved >= :required");
        $query->bindValue(':id', $id, PDO::PARAM_INT);
        $query->bindValue(':change', $portions, PDO::PARAM_INT);
        $query->bindValue(':required', $portions, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    public function release(int $id, int $portions): bool
    {
        $query = $this->pdo->prepare("UPDATE freezer_batches SET portions_reserved=portions_reserved-:change, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=:id AND portions_reserved >= :required");
        $query->bindValue(':id', $id, PDO::PARAM_INT);
        $query->bindValue(':change', $portions, PDO::PARAM_INT);
        $query->bindValue(':required', $portions, PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    public function consume(int $id, int $portions): bool
    {
        $query = $this->pdo->prepare("UPDATE freezer_batches SET portions_available=portions_available-:available_change, portions_reserved=portions_reserved-:reserved_change, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=:id AND portions_available >= :available_required AND portions_reserved >= :reserved_required");
        $query->bindValue(':id', $id, PDO::PARAM_INT);
        foreach ([':available_change', ':reserved_change', ':available_required', ':reserved_required'] as $parameter) {
            $query->bindValue($parameter, $portions, PDO::PARAM_INT);
        }
        $query->execute();
        return $query->rowCount() === 1;
    }

    public function delete(int $id): bool
    {
        $query = $this->pdo->prepare('DELETE FROM freezer_batches WHERE id=? AND portions_reserved=0');
        $query->execute([$id]);
        return $query->rowCount() === 1;
    }
}
