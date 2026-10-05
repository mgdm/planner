<?php

declare(strict_types=1);

namespace Tests;

use App\Planning\MealScorer;
use PHPUnit\Framework\TestCase;

final class MealScorerTest extends TestCase
{
    private function recipe(int $id, string $perishability = 'high', int $optional = 0): array
    {
        return ['id' => $id, 'tags' => ['quick'], 'ingredients' => [['ingredient_id' => 1, 'name' => 'Coriander', 'optional' => $optional, 'perishability' => $perishability, 'use_within_days' => 4]]];
    }

    public function testWindowsExpireWithoutBeingExtendedByReuse(): void
    {
        $scorer = new MealScorer();
        $recipe = $this->recipe(1);
        $windows = $scorer->introduce($recipe, '2026-09-28', []);
        self::assertSame($windows, $scorer->introduce($recipe, '2026-09-30', $windows));
        $scores = $scorer->rank([$recipe], '2026-10-02', [], $windows);
        self::assertSame(34, $scores[0]->total);
        self::assertSame(-2, $scorer->rank([$recipe], '2026-10-03', [], $windows)[0]->total);
        self::assertSame('2026-10-07', $scorer->introduce($recipe, '2026-10-03', $windows)[1]->expires);
    }

    public function testStaplesOptionalAndDuplicateIngredientsDoNotInflateScores(): void
    {
        $scorer = new MealScorer();
        foreach ([$this->recipe(1, 'none'), $this->recipe(1, 'high', 1)] as $recipe) {
            self::assertSame([], $scorer->introduce($recipe, '2026-09-30', []));
            self::assertSame(10, $scorer->rank([$recipe], '2026-09-30', [], [])[0]->total);
        }
        $recipe = $this->recipe(1);
        $recipe['ingredients'][] = $recipe['ingredients'][0];
        self::assertSame(-2, $scorer->rank([$recipe], '2026-09-30', [], [])[0]->total);
    }

    public function testVarietyPreferredTagsUpcomingOverlapAndStableTies(): void
    {
        $scorer = new MealScorer();
        $recipes = [$this->recipe(2), $this->recipe(1)];
        self::assertSame(1, $scorer->rank($recipes, '2026-09-30', [], [])[0]->recipe['id']);
        self::assertSame(2, $scorer->rank($recipes, '2026-09-30', [1 => '2026-09-29'], [])[0]->recipe['id']);
        $ranking = $scorer->rank($recipes, '2026-09-30', [], [], [['date' => '2026-10-02', 'recipe' => $recipes[0]]], 'QUICK');
        self::assertSame(1, $ranking[0]->recipe['id']);
        self::assertSame(19, $ranking[0]->total);
        self::assertSame($ranking[0]->total, array_sum(array_map(static fn ($reason): int => $reason->points, $ranking[0]->reasons)));
    }
}
