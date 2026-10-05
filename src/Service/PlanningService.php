<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\EventRepository;
use App\Repository\MealPlanRepository;
use App\Repository\RecipeRepository;
use App\Repository\FreezerBatchRepository;
use App\Repository\PlannerSettingsRepository;
use App\Support\Calendar;
use PDO;

/** Compatibility facade; HTTP controllers depend on the narrower services. */
final class PlanningService
{
    private PlannerQueryService $queries;
    private MealPlanService $meals;
    private EventService $events;

    public function __construct(PDO $pdo, MealPlanRepository $entries, EventRepository $events, RecipeRepository $recipes, Calendar $calendar)
    {
        $rules = new PlanningRules($calendar);
        $freezer = new FreezerInventoryService($pdo, new FreezerBatchRepository($pdo), $recipes, $calendar);
        $settings = new PlannerSettingsService(new PlannerSettingsRepository($pdo));
        $this->queries = new PlannerQueryService($entries, $events, $calendar);
        $this->meals = new MealPlanService($pdo, $entries, $events, $recipes, $calendar, $rules, $freezer, $settings);
        $this->events = new EventService($pdo, $entries, $events, $calendar, $rules, $freezer);
    }

    public function week(mixed $date = null): array { return $this->queries->week($date); }
    public function newEntry(array $input): array { return $this->meals->new($input); }
    public function entry(int $id): array { return $this->meals->get($id); }
    public function saveEntry(array $input, ?int $id = null): int { return $this->meals->save($input, $id); }
    public function setLocked(int $id, mixed $locked): string { return $this->meals->setLocked($id, $locked); }
    public function deleteEntry(int $id): string { return $this->meals->delete($id); }
    public function completeEntry(int $id, array $input = []): string { return $this->meals->complete($id, $input); }
    public function newEvent(array $input): array { return $this->events->new($input); }
    public function event(int $id): array { return $this->events->get($id); }
    public function saveEvent(array $input, ?int $id = null): int { return $this->events->save($input, $id); }
    public function deleteEvent(int $id): string { return $this->events->delete($id); }
}
