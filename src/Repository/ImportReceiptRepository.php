<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class ImportReceiptRepository
{
    public function __construct(private PDO $pdo) {}

    public function find(string $reviewId): ?array
    {
        $query = $this->pdo->prepare('SELECT recipe_id FROM recipe_imports WHERE review_id = ?');
        $query->execute([$reviewId]);
        return $query->fetch() ?: null;
    }

    public function record(string $reviewId, int $recipeId): void
    {
        $this->pdo->prepare('INSERT INTO recipe_imports (review_id, recipe_id) VALUES (?, ?)')->execute([$reviewId, $recipeId]);
    }
}
