<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class PlannerSettingsRepository
{
    public function __construct(private PDO $pdo) {}

    public function get(): array
    {
        return $this->pdo->query('SELECT * FROM planner_settings WHERE id=1')->fetch();
    }

    public function save(array $settings): void
    {
        $query = $this->pdo->prepare("UPDATE planner_settings SET default_people=:default_people, max_cooking_nights=:max_cooking_nights, preferred_freezer_meals_min=:preferred_freezer_meals_min, preferred_freezer_meals_max=:preferred_freezer_meals_max, preferred_batch_cooks_min=:preferred_batch_cooks_min, preferred_batch_cooks_max=:preferred_batch_cooks_max, preferred_batch_day=:preferred_batch_day, distinct_ingredient_weight=:distinct_ingredient_weight, ingredient_reuse_weight=:ingredient_reuse_weight, package_surplus_weight=:package_surplus_weight, updated_at=strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id=1");
        $query->execute($settings);
    }
}
