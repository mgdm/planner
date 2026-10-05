<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Transaction;
use App\Planning\ScheduleOptimizer;
use App\Repository\EventRepository;
use App\Repository\FreezerBatchRepository;
use App\Repository\MealPlanRepository;
use App\Repository\PurchaseOptionRepository;
use App\Repository\RecipeRepository;
use App\Support\Calendar;
use PDO;

final class AutomaticPlanningService
{
    public function __construct(
        private PDO $pdo,
        private MealPlanRepository $entries,
        private EventRepository $events,
        private RecipeRepository $recipes,
        private FreezerBatchRepository $freezerBatches,
        private FreezerInventoryService $freezer,
        private Calendar $calendar,
        private ScheduleOptimizer $optimizer,
        private PlannerSettingsService $settings,
        private PurchaseOptionRepository $purchaseOptions,
    ) {}

    public function preview(array $input): array
    {
        $request = $this->request($input);
        return $request + ['options' => $this->options($request, $this->releasedReservations($request))];
    }

    /** Compatibility command: apply the highest-ranked schedule directly. */
    public function generate(array $input): array
    {
        return $this->apply($input, 0);
    }

    public function apply(array $input, mixed $option, mixed $fingerprint = null): array
    {
        $request = $this->request($input);
        $option = Input::integer($option, 'schedule option', 0);
        if ($fingerprint !== null) {
            $fingerprint = Input::text($fingerprint, 'schedule fingerprint');
        }
        return Transaction::run($this->pdo, function () use ($request, $option, $fingerprint): array {
            if ($request['replace']) {
                foreach ($this->replaceableEntries($request) as $entry) {
                    $this->freezer->releaseEntry($entry);
                }
            }
            $options = $this->options($request, []);
            if (!isset($options[$option])) {
                throw new ValidationException(['schedule' => 'That schedule option is no longer available. Preview the week again.']);
            }
            if ($fingerprint !== null && !hash_equals($options[$option]->fingerprint, $fingerprint)) {
                throw new ValidationException(['schedule' => 'The plan changed after this preview. Review the refreshed schedule options before applying one.']);
            }
            foreach ($options[$option]->suggestions as $suggestion) {
                if ($suggestion->freezerBatchId !== null) {
                    $this->freezer->reserve($suggestion->freezerBatchId, (int) $suggestion->freezerPortions);
                }
                $this->entries->save([
                    'date' => $suggestion->date, 'meal_slot' => $request['slot'],
                    'recipe_id' => $suggestion->recipe['id'], 'servings' => $suggestion->recipe['planned_servings'],
                    'portions_prepared' => $suggestion->recipe['portions_prepared'],
                    'status' => 'planned', 'locked' => 0, 'notes' => '',
                    'automatic' => 1, 'explanation' => $suggestion->explanation,
                    'freezer_batch_id' => $suggestion->freezerBatchId, 'freezer_portions' => $suggestion->freezerPortions,
                ], $suggestion->existingId);
            }
            return ['week' => $request['week']['start'], 'generated' => count($options[$option]->suggestions)];
        });
    }

    private function request(array $input): array
    {
        $week = $this->calendar->week(Input::text($input['week'] ?? '', 'week'));
        $slot = Input::text($input['meal_slot'] ?? 'dinner', 'meal slot');
        if (!isset(Calendar::SLOTS[$slot])) {
            throw new ValidationException(['meal_slot' => 'Choose breakfast, lunch, or dinner.']);
        }
        $replace = Input::boolean($input['replace'] ?? false, 'replace');
        $tag = Input::text($input['preferred_tag'] ?? '', 'preferred tag');
        $start = max($week['start'], $this->calendar->today());
        return [
            'week' => $week, 'slot' => $slot, 'replace' => (bool) $replace,
            'preferred_tag' => $tag, 'start' => $start,
            'context_start' => max('0001-01-01', $this->calendar->date($start)->modify('-365 days')->format('Y-m-d')),
        ];
    }

    private function options(array $request, array $released): array
    {
        $recipes = $this->recipes->planningCandidates();
        if ($recipes === []) {
            throw new ValidationException(['recipes' => 'Add at least one recipe before generating a plan.']);
        }
        $people = $this->settings->defaultPeople();
        foreach ($recipes as $id => &$recipe) {
            $recipe['candidate_key'] = 'recipe:' . $id;
            $recipe['from_freezer'] = false;
            $recipe['planned_servings'] = $people;
            $recipe['portions_prepared'] = max((int) $recipe['servings'], $people);
        }
        unset($recipe);
        foreach ($this->freezerBatches->all() as $batch) {
            $unreserved = (int) $batch['portions_unreserved'] + ($released[(int) $batch['id']] ?? 0);
            if (!isset($recipes[$batch['recipe_id']]) || $unreserved < $people) {
                continue;
            }
            $candidate = $recipes[$batch['recipe_id']];
            $candidate['candidate_key'] = 'freezer:' . $batch['id'];
            $candidate['from_freezer'] = true;
            $candidate['freezer_batch_id'] = (int) $batch['id'];
            $candidate['frozen_on'] = $batch['frozen_on'];
            $candidate['portions_unreserved'] = $unreserved;
            $candidate['freezer_portions'] = $people;
            $candidate['planned_servings'] = $people;
            $candidate['portions_prepared'] = null;
            $recipes['freezer:' . $batch['id']] = $candidate;
        }
        return $this->optimizer->options(
            $request['week'], $request['start'], $request['slot'], $recipes,
            $this->entries->between($request['context_start'], $request['week']['end']),
            $this->events->between($request['week']['start'], $request['week']['end']),
            $request['replace'], $request['preferred_tag'],
            $this->purchaseOptions->allByIngredient(), $this->settings->get(),
        );
    }

    private function releasedReservations(array $request): array
    {
        $released = [];
        if (!$request['replace']) {
            return $released;
        }
        foreach ($this->replaceableEntries($request) as $entry) {
            if ($entry['freezer_batch_id'] !== null) {
                $batchId = (int) $entry['freezer_batch_id'];
                $released[$batchId] = ($released[$batchId] ?? 0) + (int) $entry['freezer_portions'];
            }
        }
        return $released;
    }

    private function replaceableEntries(array $request): array
    {
        return array_values(array_filter(
            $this->entries->between($request['start'], $request['week']['end']),
            static fn (array $entry): bool => $entry['meal_slot'] === $request['slot'] && $entry['automatic'] && !$entry['locked'] && $entry['status'] === 'planned',
        ));
    }
}
