<?php

declare(strict_types=1);

namespace Tests;

use App\Planning\ExplanationFormatter;
use App\Planning\MealScorer;
use App\Planning\WeekPlanGenerator;
use PHPUnit\Framework\TestCase;

final class WeekPlanGeneratorTest extends TestCase
{
    public function testPureGeneratorReturnsSuggestionsWithoutMutatingItsSnapshot(): void
    {
        $recipes = [1 => ['id' => 1, 'name' => 'Soup', 'servings' => 2, 'tags' => [], 'ingredients' => []]];
        $entries = [['id' => 4, 'date' => '2026-10-01', 'meal_slot' => 'dinner', 'recipe_id' => 1, 'status' => 'planned', 'automatic' => 0, 'locked' => 1]];
        $events = [['date' => '2026-10-02', 'meal_slot' => 'dinner', 'blocks_meal' => 1]];
        $before = [$recipes, $entries, $events];
        $week = ['days' => [['date' => '2026-09-30'], ['date' => '2026-10-01'], ['date' => '2026-10-02']]];

        $suggestions = (new WeekPlanGenerator(new MealScorer(), new ExplanationFormatter()))
            ->generate($week, '2026-09-30', 'dinner', $recipes, $entries, $events, false, '');

        self::assertCount(1, $suggestions);
        self::assertSame('2026-09-30', $suggestions[0]->date);
        self::assertSame(1, $suggestions[0]->recipe['id']);
        self::assertStringStartsWith('Total:', $suggestions[0]->explanation);
        self::assertSame($before, [$recipes, $entries, $events]);
    }
}
