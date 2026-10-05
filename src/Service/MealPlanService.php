<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Transaction;
use App\Repository\EventRepository;
use App\Repository\MealPlanRepository;
use App\Repository\RecipeRepository;
use App\Support\Calendar;
use PDO;

final class MealPlanService
{
    public function __construct(private PDO $pdo, private MealPlanRepository $entries, private EventRepository $events, private RecipeRepository $recipes, private Calendar $calendar, private PlanningRules $rules, private FreezerInventoryService $freezer, private PlannerSettingsService $settings) {}

    public function new(array $input): array
    {
        $location = $this->rules->location($input + ['date' => $this->calendar->today(), 'meal_slot' => 'dinner']);
        $status = Input::text($input['status'] ?? 'planned', 'status');
        $this->validateStatus($status);
        return $location + ['status' => $status, 'locked' => 0, 'notes' => '', 'servings' => $status === 'skipped' ? '' : $this->settings->defaultPeople(), 'portions_prepared' => ''];
    }

    public function get(int $id): array
    {
        return $this->entries->find($id) ?? throw new NotFoundException('Scheduled meal not found.');
    }

    public function save(array $input, ?int $id = null): int
    {
        $location = $this->rules->location($input);
        $status = Input::text($input['status'] ?? 'planned', 'status');
        $this->validateStatus($status);
        $recipeId = Input::integer($input['recipe_id'] ?? null, 'recipe', 1, true);
        $servings = Input::integer($input['servings'] ?? null, 'servings', 1, true);
        $portionsPrepared = Input::integer($input['portions_prepared'] ?? null, 'portions prepared', 1, true);
        $notes = Input::text($input['notes'] ?? '', 'notes');
        $locked = Input::boolean($input['locked'] ?? false, 'locked');
        $batchId = Input::integer($input['freezer_batch_id'] ?? null, 'freezer batch', 1, true);
        $freezerPortions = Input::integer($input['freezer_portions'] ?? null, 'freezer portions', 1, true);
        if ($status === 'skipped') {
            $batchId = null;
            $freezerPortions = null;
            $portionsPrepared = null;
        }
        if (($batchId === null) !== ($freezerPortions === null)) {
            throw new ValidationException(['freezer' => 'Choose both a freezer batch and the number of portions, or leave both blank.']);
        }
        if ($status !== 'planned' && $batchId !== null) {
            throw new ValidationException(['freezer' => 'Freezer portions can only be reserved for a planned meal.']);
        }
        if ($status === 'planned' && $recipeId === null && $batchId === null) {
            throw new ValidationException(['recipe' => 'Choose a recipe to plan a meal.']);
        }
        if ($recipeId === null && $batchId === null && $servings !== null) {
            throw new ValidationException(['servings' => 'Servings need a selected recipe. Leave servings blank when skipping an empty slot.']);
        }
        return Transaction::run($this->pdo, function () use ($location, $status, $recipeId, $servings, $portionsPrepared, $notes, $locked, $batchId, $freezerPortions, $id): int {
            $current = null;
            if ($id !== null) {
                $current = $this->get($id);
                if ($current['status'] === 'completed') {
                    throw new ValidationException(['status' => 'Completed meals cannot be edited.']);
                }
                $this->rules->assertUnlocked($current);
                $this->freezer->releaseEntry($current);
            }
            $existing = $this->entries->at($location['date'], $location['meal_slot']);
            if ($existing !== null && (int) $existing['id'] !== $id) {
                throw new ValidationException(['meal_slot' => 'That slot already contains a meal or a skipped entry. Edit or clear it first.']);
            }
            if ($this->events->at($location['date'], $location['meal_slot'])['blocks_meal'] ?? false) {
                throw new ValidationException(['event' => 'An event blocks this slot. Edit or remove the event before assigning a meal.']);
            }
            if ($batchId !== null) {
                $batch = $this->freezer->reserve($batchId, $freezerPortions);
                $recipeId = (int) $batch['recipe_id'];
                $servings = $freezerPortions;
                $portionsPrepared = null;
            }
            $recipe = $recipeId === null ? null : $this->recipes->find($recipeId);
            if ($recipeId !== null && $recipe === null) {
                throw new ValidationException(['recipe' => 'The selected recipe no longer exists. Choose another recipe.']);
            }
            if ($status === 'planned' && $batchId === null && $recipe !== null) {
                $servings ??= $this->settings->defaultPeople();
                $portionsPrepared ??= max((int) $recipe['servings'], $servings);
                if ($portionsPrepared < $servings) {
                    throw new ValidationException(['portions_prepared' => 'Portions prepared must be at least the number of portions being served.']);
                }
            }
            return $this->entries->save($location + [
                'recipe_id' => $recipeId, 'servings' => $recipeId === null ? null : $servings,
                'portions_prepared' => $portionsPrepared,
                'status' => $status, 'locked' => $locked, 'notes' => $notes,
                'freezer_batch_id' => $batchId, 'freezer_portions' => $freezerPortions,
            ], $id);
        });
    }

    public function setLocked(int $id, mixed $locked): string
    {
        if ($locked === null) {
            throw new ValidationException(['locked' => 'Choose an explicit lock or unlock action.']);
        }
        $locked = (bool) Input::boolean($locked, 'locked');
        return Transaction::run($this->pdo, function () use ($id, $locked): string {
            $entry = $this->get($id);
            if ($entry['status'] === 'completed') {
                throw new ValidationException(['locked' => 'Completed meals cannot be unlocked.']);
            }
            $this->entries->setLocked($id, $locked);
            return $entry['date'];
        });
    }

    public function delete(int $id): string
    {
        return Transaction::run($this->pdo, function () use ($id): string {
            $entry = $this->get($id);
            if ($entry['status'] === 'completed') {
                throw new ValidationException(['status' => 'Completed meals remain in meal history and cannot be cleared.']);
            }
            $this->rules->assertUnlocked($entry);
            $this->freezer->releaseEntry($entry);
            $this->entries->delete($id);
            return $entry['date'];
        });
    }

    public function complete(int $id, array $input): string
    {
        $frozenPortions = Input::integer($input['freeze_portions'] ?? null, 'portions to freeze', 1, true);
        return Transaction::run($this->pdo, function () use ($id, $input, $frozenPortions): string {
            $entry = $this->get($id);
            if ($entry['status'] !== 'planned') {
                throw new ValidationException(['status' => 'Only a planned meal can be marked completed.']);
            }
            if ($entry['freezer_batch_id'] !== null) {
                if ($frozenPortions !== null) {
                    throw new ValidationException(['freeze_portions' => 'A freezer meal cannot create another freezer batch.']);
                }
                $this->freezer->consumeEntry($entry);
            } elseif ($frozenPortions !== null) {
                $surplus = (int) $entry['portions_prepared'] - (int) $entry['servings'];
                if ($frozenPortions > $surplus) {
                    throw new ValidationException(['freeze_portions' => "Only $surplus prepared portions remain after this meal."]);
                }
                $frozenOn = Input::text($input['frozen_on'] ?? $this->calendar->today(), 'frozen date');
                $this->freezer->createForRecipe((int) $entry['recipe_id'], $frozenPortions, $frozenOn, 'Created when completing meal on ' . $entry['date']);
            }
            $this->entries->save(array_replace($entry, ['status' => 'completed', 'locked' => 1]), $id);
            return $entry['date'];
        });
    }

    private function validateStatus(string $status): void
    {
        if (!in_array($status, ['planned', 'skipped'], true)) {
            throw new ValidationException(['status' => 'Choose planned or skipped.']);
        }
    }
}
