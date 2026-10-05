<?php

declare(strict_types=1);

namespace Tests;

use App\Repository\EventRepository;
use App\Repository\MealPlanRepository;
use App\Service\PlanningService;
use App\Support\Calendar;
use DateTimeImmutable;
use DateTimeZone;

abstract class PlanningTestCase extends DatabaseTestCase
{
    protected MealPlanRepository $entries;
    protected EventRepository $events;
    protected PlanningService $planner;
    protected Calendar $calendar;
    protected int $recipeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calendar = new Calendar(new DateTimeZone('Europe/London'), static fn (): DateTimeImmutable => new DateTimeImmutable('2026-09-30T12:00:00Z'));
        $this->entries = new MealPlanRepository($this->pdo);
        $this->events = new EventRepository($this->pdo);
        $this->planner = new PlanningService($this->pdo, $this->entries, $this->events, $this->recipes, $this->calendar);
        $this->recipeId = $this->recipeService->save(['name' => 'Lime rice', 'servings' => 4]);
    }

    protected function meal(array $changes = []): array
    {
        return array_replace(['date' => '2026-09-30', 'meal_slot' => 'dinner', 'recipe_id' => $this->recipeId, 'status' => 'planned', 'notes' => 'After work'], $changes);
    }

    protected function eventInput(array $changes = []): array
    {
        return array_replace(['date' => '2026-09-30', 'meal_slot' => 'dinner', 'description' => 'Eating out', 'blocks_meal' => 1], $changes);
    }
}
