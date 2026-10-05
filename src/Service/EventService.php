<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Transaction;
use App\Repository\EventRepository;
use App\Repository\MealPlanRepository;
use App\Support\Calendar;
use PDO;

final class EventService
{
    public function __construct(private PDO $pdo, private MealPlanRepository $entries, private EventRepository $events, private Calendar $calendar, private PlanningRules $rules, private FreezerInventoryService $freezer) {}

    public function new(array $input): array
    {
        return $this->rules->location($input + ['date' => $this->calendar->today(), 'meal_slot' => 'dinner']) + ['description' => '', 'blocks_meal' => 1];
    }

    public function get(int $id): array
    {
        return $this->events->find($id) ?? throw new NotFoundException('Event not found.');
    }

    public function save(array $input, ?int $id = null): int
    {
        $location = $this->rules->location($input);
        $description = Input::text($input['description'] ?? '', 'description');
        if ($description === '') {
            throw new ValidationException(['description' => 'Describe the event, for example “Eating out”.']);
        }
        $blocks = Input::boolean($input['blocks_meal'] ?? false, 'blocks_meal');
        $replace = Input::boolean($input['replace_meal'] ?? false, 'replace_meal');
        return Transaction::run($this->pdo, function () use ($location, $description, $blocks, $replace, $id): int {
            if ($id !== null) {
                $this->get($id);
            }
            $existing = $this->events->at($location['date'], $location['meal_slot']);
            if ($existing !== null && (int) $existing['id'] !== $id) {
                throw new ValidationException(['meal_slot' => 'That slot already has an event. Edit or remove it first.']);
            }
            $entry = $this->entries->at($location['date'], $location['meal_slot']);
            if ($blocks && $entry !== null) {
                $this->rules->assertUnlocked($entry);
                if (!$replace) {
                    throw new ValidationException(['replace_meal' => 'A meal or skipped entry occupies this slot. Explicitly allow this event to clear it, or leave the event non-blocking.']);
                }
                $this->freezer->releaseEntry($entry);
                $this->entries->delete((int) $entry['id']);
            }
            return $this->events->save($location + ['description' => $description, 'blocks_meal' => $blocks], $id);
        });
    }

    public function delete(int $id): string
    {
        return Transaction::run($this->pdo, function () use ($id): string {
            $event = $this->get($id);
            $this->events->delete($id);
            return $event['date'];
        });
    }
}
