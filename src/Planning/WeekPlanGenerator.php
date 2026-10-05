<?php

declare(strict_types=1);

namespace App\Planning;

use App\Support\Calendar;

/** Pure deterministic planning over a repository snapshot. */
final class WeekPlanGenerator
{
    private const SLOT_ORDER = ['breakfast' => 0, 'lunch' => 1, 'dinner' => 2];

    public function __construct(private MealScorer $scorer, private ExplanationFormatter $explanations) {}

    /**
     * @param array<string, mixed> $week
     * @param array<int|string, array<string, mixed>> $recipes
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $events
     * @return list<SuggestedMeal>
     */
    public function generate(array $week, string $start, string $slot, array $recipes, array $entries, array $events, bool $replace, string $preferredTag): array
    {
        $existing = [];
        foreach ($entries as $entry) {
            $existing[$entry['date']][$entry['meal_slot']] = $entry;
        }
        $blocked = [];
        foreach ($events as $event) {
            if ($event['blocks_meal']) {
                $blocked[$event['date']][$event['meal_slot']] = true;
            }
        }

        $targets = [];
        foreach ($week['days'] as $day) {
            $entry = $existing[$day['date']][$slot] ?? null;
            if ($day['date'] >= $start && !isset($blocked[$day['date']][$slot])
                && ($entry === null || ($replace && $entry['automatic'] && !$entry['locked'] && $entry['status'] === 'planned'))) {
                $targets[$day['date']] = $entry;
                unset($existing[$day['date']][$slot]);
            }
        }

        $fixed = [];
        foreach ($existing as $date => $slots) {
            foreach (Calendar::SLOTS as $key => $_label) {
                $entry = $slots[$key] ?? null;
                if ($entry !== null && in_array($entry['status'], ['planned', 'completed'], true) && isset($recipes[$entry['recipe_id']])) {
                    $fixedRecipe = $recipes[$entry['recipe_id']];
                    if (($entry['freezer_batch_id'] ?? null) !== null) {
                        $fixedRecipe['from_freezer'] = true;
                    }
                    $fixed[] = ['date' => $date, 'slot' => $key, 'recipe' => $fixedRecipe];
                }
            }
        }

        $lastUsed = [];
        $windows = [];
        $suggestions = [];
        $freezerRemaining = [];
        foreach ($recipes as $candidate) {
            if ($candidate['from_freezer'] ?? false) {
                $freezerRemaining[(int) $candidate['freezer_batch_id']] = (int) $candidate['portions_unreserved'];
            }
        }
        foreach ($week['days'] as $day) {
            if (!array_key_exists($day['date'], $targets)) {
                continue;
            }
            $date = $day['date'];
            $upcoming = [];
            foreach ($fixed as $index => $meal) {
                if ($meal['date'] < $date || ($meal['date'] === $date && self::SLOT_ORDER[$meal['slot']] < self::SLOT_ORDER[$slot])) {
                    $lastUsed[$meal['recipe']['id']] = $meal['date'];
                    $windows = $this->scorer->introduce($meal['recipe'], $meal['date'], $windows);
                    unset($fixed[$index]);
                } else {
                    $upcoming[] = ['date' => $meal['date'], 'recipe' => $meal['recipe']];
                }
            }
            $eligible = [];
            foreach ($recipes as $key => $candidate) {
                if ($candidate['from_freezer'] ?? false) {
                    $remaining = $freezerRemaining[(int) $candidate['freezer_batch_id']];
                    if ($remaining < (int) $candidate['freezer_portions']) {
                        continue;
                    }
                }
                $eligible[$key] = $candidate;
            }
            $ranking = $this->scorer->rank($eligible, $date, $lastUsed, $windows, $upcoming, $preferredTag);
            $winner = $ranking[0];
            $batchId = ($winner->recipe['from_freezer'] ?? false) ? (int) $winner->recipe['freezer_batch_id'] : null;
            $freezerPortions = $batchId === null ? null : (int) $winner->recipe['freezer_portions'];
            $suggestions[] = new SuggestedMeal(
                $date,
                $winner->recipe,
                $this->explanations->format($winner, $ranking),
                isset($targets[$date]['id']) ? (int) $targets[$date]['id'] : null,
                $batchId,
                $freezerPortions,
            );
            if ($batchId !== null) {
                $freezerRemaining[$batchId] -= $freezerPortions;
            }
            $lastUsed[$winner->recipe['id']] = $date;
            $windows = $this->scorer->introduce($winner->recipe, $date, $windows);
        }
        return $suggestions;
    }
}
