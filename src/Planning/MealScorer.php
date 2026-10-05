<?php

declare(strict_types=1);

namespace App\Planning;

use DateTimeImmutable;

/** Deterministic scoring over canonical ingredients; no persistence or HTTP concerns. */
final class MealScorer
{
    private const REUSE_WEIGHTS = ['high' => 12, 'medium' => 6, 'low' => 2];
    private const DEFAULT_LIFETIMES = ['high' => 3, 'medium' => 7, 'low' => 14];

    /** @return array<int, array<string, mixed>> */
    public function perishableIngredients(array $recipe): array
    {
        if ($recipe['from_freezer'] ?? false) {
            return [];
        }
        $result = [];
        foreach ($recipe['ingredients'] as $ingredient) {
            if (!$ingredient['optional'] && $ingredient['perishability'] !== 'none') {
                $result[$ingredient['ingredient_id']] = $ingredient;
            }
        }
        return $result;
    }

    public function lifetime(array $ingredient): int
    {
        return min(365, (int) ($ingredient['use_within_days'] ?? self::DEFAULT_LIFETIMES[$ingredient['perishability']]));
    }

    /** @param array<int, IngredientWindow> $windows @return array<int, IngredientWindow> */
    public function introduce(array $recipe, string $date, array $windows): array
    {
        foreach ($this->perishableIngredients($recipe) as $id => $ingredient) {
            // Reusing an ingredient does not reset the original purchase window.
            if (!isset($windows[$id]) || $windows[$id]->expires < $date) {
                $windows[$id] = new IngredientWindow($date, (new DateTimeImmutable($date))->modify('+' . $this->lifetime($ingredient) . ' days')->format('Y-m-d'));
            }
        }
        return $windows;
    }

    /**
     * @param array<int, array<string, mixed>> $recipes
     * @param array<int, string> $lastUsed
     * @param array<int, IngredientWindow> $windows
     * @param list<array{date: string, recipe: array<string, mixed>}> $upcoming
     * @return list<ScoredRecipe>
     */
    public function rank(array $recipes, string $date, array $lastUsed, array $windows, array $upcoming = [], string $preferredTag = ''): array
    {
        $scores = [];
        foreach ($recipes as $recipe) {
            $reasons = [];
            $days = isset($lastUsed[$recipe['id']]) ? (int) (new DateTimeImmutable($lastUsed[$recipe['id']]))->diff(new DateTimeImmutable($date))->format('%a') : 42;
            $reasons[] = new ScoreReason($days < 7 ? -60 + $days * 6 : min(10, intdiv($days, 4)), $days >= 42 ? 'Not scheduled in the last 42 days' : "Last scheduled $days days ago");
            if ($preferredTag !== '' && in_array(strtolower($preferredTag), array_map('strtolower', $recipe['tags']), true)) {
                $reasons[] = new ScoreReason(5, 'Matches preferred tag: ' . $preferredTag);
            }
            if ($recipe['from_freezer'] ?? false) {
                $age = max(0, (int) (new DateTimeImmutable($recipe['frozen_on']))->diff(new DateTimeImmutable($date))->format('%r%a'));
                $reasons[] = new ScoreReason(12 + min(18, intdiv($age, 14)), 'Uses freezer portions frozen ' . $recipe['frozen_on']);
            }
            foreach ($this->perishableIngredients($recipe) as $id => $ingredient) {
                $weight = self::REUSE_WEIGHTS[$ingredient['perishability']];
                $window = $windows[$id] ?? null;
                if ($window !== null && $window->introduced <= $date && $window->expires >= $date) {
                    $reasons[] = new ScoreReason($weight * 2, 'Reuses ' . $ingredient['name'] . ' introduced ' . $window->introduced . ', use window ends ' . $window->expires);
                } else {
                    $reasons[] = new ScoreReason(-$weight, 'Introduces ' . $ingredient['name']);
                    $expires = (new DateTimeImmutable($date))->modify('+' . $this->lifetime($ingredient) . ' days')->format('Y-m-d');
                    foreach ($upcoming as $meal) {
                        if ($meal['date'] >= $date && $meal['date'] <= $expires && isset($this->perishableIngredients($meal['recipe'])[$id])) {
                            $reasons[] = new ScoreReason($weight + 4, 'Shares ' . $ingredient['name'] . ' with a fixed meal on ' . $meal['date']);
                            break;
                        }
                    }
                }
            }
            foreach ($upcoming as $meal) {
                if ($meal['recipe']['id'] === $recipe['id']) {
                    $reasons[] = new ScoreReason(-30, 'Already scheduled later this week');
                    break;
                }
            }
            $scores[] = new ScoredRecipe($recipe, $reasons, array_sum(array_map(static fn (ScoreReason $reason): int => $reason->points, $reasons)));
        }
        usort($scores, static fn (ScoredRecipe $a, ScoredRecipe $b): int => ($b->total <=> $a->total) ?: ((string) ($a->recipe['candidate_key'] ?? $a->recipe['id']) <=> (string) ($b->recipe['candidate_key'] ?? $b->recipe['id'])));
        return $scores;
    }
}
