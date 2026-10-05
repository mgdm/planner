<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Transaction;
use PDO;

final class RecipeRepository
{
    public function __construct(private PDO $pdo) {}

    public function all(string $search = '', string $tag = '', ?int $ingredientId = null, bool $freezable = false): array
    {
        $where = [];
        $params = [];
        if ($search !== '') {
            $where[] = "r.name LIKE :search ESCAPE '\\'";
            $params['search'] = '%' . strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        }
        if ($tag !== '') {
            $where[] = 'EXISTS (SELECT 1 FROM recipe_tags t WHERE t.recipe_id=r.id AND t.tag=:tag COLLATE NOCASE)';
            $params['tag'] = $tag;
        }
        if ($ingredientId !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM recipe_ingredients i WHERE i.recipe_id=r.id AND i.ingredient_id=:ingredient)';
            $params['ingredient'] = $ingredientId;
        }
        if ($freezable) {
            $where[] = 'r.freezable=1';
        }
        $query = $this->pdo->prepare('SELECT r.* FROM recipes r' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY r.name COLLATE NOCASE, r.id');
        $query->execute($params);
        return $query->fetchAll();
    }

    public function find(int $id): ?array
    {
        $query = $this->pdo->prepare('SELECT * FROM recipes WHERE id = ?');
        $query->execute([$id]);
        $recipe = $query->fetch();
        if ($recipe === false) {
            return null;
        }
        $query = $this->pdo->prepare('SELECT ri.*, i.name, i.perishability, i.use_within_days FROM recipe_ingredients ri JOIN ingredients i ON i.id=ri.ingredient_id WHERE ri.recipe_id=? ORDER BY ri.position');
        $query->execute([$id]);
        $recipe['ingredients'] = $query->fetchAll();
        $query = $this->pdo->prepare('SELECT tag FROM recipe_tags WHERE recipe_id=? ORDER BY tag');
        $query->execute([$id]);
        $recipe['tags'] = $query->fetchAll(PDO::FETCH_COLUMN);
        return $recipe;
    }

    /**
     * Load the complete recipe projection used by automatic planning in three
     * bounded queries, independent of catalogue size.
     *
     * @return array<int, array<string, mixed>> Recipes indexed by id.
     */
    public function planningCandidates(): array
    {
        $recipes = [];
        foreach ($this->pdo->query('SELECT * FROM recipes ORDER BY id')->fetchAll() as $recipe) {
            $recipe['ingredients'] = [];
            $recipe['tags'] = [];
            $recipes[(int) $recipe['id']] = $recipe;
        }
        if ($recipes === []) {
            return [];
        }

        $ingredients = $this->pdo->query('SELECT ri.*, i.name, i.perishability, i.use_within_days FROM recipe_ingredients ri JOIN ingredients i ON i.id=ri.ingredient_id ORDER BY ri.recipe_id, ri.position')->fetchAll();
        foreach ($ingredients as $ingredient) {
            $recipes[(int) $ingredient['recipe_id']]['ingredients'][] = $ingredient;
        }
        $tags = $this->pdo->query('SELECT recipe_id, tag FROM recipe_tags ORDER BY recipe_id, tag')->fetchAll();
        foreach ($tags as $tag) {
            $recipes[(int) $tag['recipe_id']]['tags'][] = $tag['tag'];
        }
        return $recipes;
    }

    /** Saves a complete recipe aggregate in one transaction. */
    public function save(array $data, ?int $id = null): int
    {
        return Transaction::run($this->pdo, function () use ($data, $id): int {
            $fields = ['name', 'servings', 'prep_time_minutes', 'cook_time_minutes', 'instructions', 'source_url', 'freezable'];
            $values = array_intersect_key($data, array_flip($fields));
            if ($id === null) {
                $this->pdo->prepare('INSERT INTO recipes (' . implode(', ', $fields) . ') VALUES (:' . implode(', :', $fields) . ')')->execute($values);
                $id = (int) $this->pdo->lastInsertId();
            } else {
                $values['id'] = $id;
                $assignments = array_map(static fn (string $field): string => "$field=:$field", $fields);
                $this->pdo->prepare('UPDATE recipes SET ' . implode(', ', $assignments) . ", updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=:id")->execute($values);
            }
            $this->pdo->prepare('DELETE FROM recipe_ingredients WHERE recipe_id=?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM recipe_tags WHERE recipe_id=?')->execute([$id]);
            $insert = $this->pdo->prepare('INSERT INTO recipe_ingredients (recipe_id, ingredient_id, position, quantity, unit, preparation, optional, original_text) VALUES (:recipe_id, :ingredient_id, :position, :quantity, :unit, :preparation, :optional, :original_text)');
            foreach (array_values($data['ingredients']) as $position => $ingredient) {
                $insert->execute(['recipe_id' => $id, 'position' => $position] + $ingredient);
            }
            $insert = $this->pdo->prepare('INSERT INTO recipe_tags (recipe_id, tag) VALUES (?, ?)');
            foreach ($data['tags'] as $tag) {
                $insert->execute([$id, $tag]);
            }
            return $id;
        });
    }

    public function delete(int $id): bool
    {
        $query = $this->pdo->prepare('DELETE FROM recipes WHERE id=?');
        $query->execute([$id]);
        return $query->rowCount() > 0;
    }
}
