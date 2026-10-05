<?php

declare(strict_types=1);

namespace App\Planning;

use App\Support\Calendar;
use App\Support\UnitNormalizer;
use DateTimeImmutable;

/** Deterministic bounded beam search over complete weekly schedules. */
final class ScheduleOptimizer
{
    private const SLOT_ORDER = ['breakfast' => 0, 'lunch' => 1, 'dinner' => 2];
    private const BEAM_WIDTH = 12;
    private const BRANCH_WIDTH = 5;

    public function __construct(private MealScorer $scorer, private ExplanationFormatter $explanations, private UnitNormalizer $units) {}

    /**
     * @param array<string, mixed> $week
     * @param array<int|string, array<string, mixed>> $recipes
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $events
     * @param array<int, list<array<string, mixed>>> $purchaseOptions
     * @param array<string, mixed> $settings
     * @return list<ScheduleOption>
     */
    public function options(array $week, string $start, string $slot, array $recipes, array $entries, array $events, bool $replace, string $preferredTag, array $purchaseOptions, array $settings): array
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
                    $recipe = $recipes[$entry['recipe_id']];
                    $recipe['planned_servings'] = (int) $entry['servings'];
                    $recipe['portions_prepared'] = $entry['portions_prepared'] === null ? null : (int) $entry['portions_prepared'];
                    if ($entry['freezer_batch_id'] !== null) {
                        $recipe['from_freezer'] = true;
                    }
                    $fixed[] = ['date' => $date, 'slot' => $key, 'recipe' => $recipe];
                }
            }
        }
        $freezerRemaining = [];
        foreach ($recipes as $candidate) {
            if ($candidate['from_freezer'] ?? false) {
                $freezerRemaining[(int) $candidate['freezer_batch_id']] = (int) $candidate['portions_unreserved'];
            }
        }
        $states = [[
            'suggestions' => [], 'last_used' => [], 'windows' => [],
            'freezer_remaining' => $freezerRemaining, 'score' => 0, 'path' => [],
            'cooking_dates' => [], 'freezer_meals' => 0, 'batch_cooks' => 0,
        ]];
        $fixedCursor = 0;
        foreach (array_keys($targets) as $date) {
            while (isset($fixed[$fixedCursor]) && ($fixed[$fixedCursor]['date'] < $date || ($fixed[$fixedCursor]['date'] === $date && self::SLOT_ORDER[$fixed[$fixedCursor]['slot']] < self::SLOT_ORDER[$slot]))) {
                $meal = $fixed[$fixedCursor++];
                foreach ($states as &$state) {
                    $state['last_used'][$meal['recipe']['id']] = $meal['date'];
                    $state['windows'] = $this->scorer->introduce($meal['recipe'], $meal['date'], $state['windows']);
                }
                unset($state);
            }
            $upcoming = array_map(static fn (array $meal): array => ['date' => $meal['date'], 'recipe' => $meal['recipe']], array_slice($fixed, $fixedCursor));
            $expanded = [];
            foreach ($states as $state) {
                $eligible = [];
                foreach ($recipes as $key => $candidate) {
                    if ($candidate['from_freezer'] ?? false) {
                        $batchId = (int) $candidate['freezer_batch_id'];
                        if (($state['freezer_remaining'][$batchId] ?? 0) < (int) $candidate['freezer_portions']) {
                            continue;
                        }
                    }
                    $eligible[$key] = $candidate;
                }
                $ranking = $this->scorer->rank($eligible, $date, $state['last_used'], $state['windows'], $upcoming, $preferredTag);
                $choices = array_slice($ranking, 0, self::BRANCH_WIDTH);
                $chosenKeys = array_fill_keys(array_map(static fn (ScoredRecipe $choice): string => (string) ($choice->recipe['candidate_key'] ?? $choice->recipe['id']), $choices), true);
                foreach (['freezer', 'batch'] as $representative) {
                    foreach ($ranking as $choice) {
                        $matches = $representative === 'freezer' ? ($choice->recipe['from_freezer'] ?? false) : $this->isBatchCook($choice->recipe);
                        $key = (string) ($choice->recipe['candidate_key'] ?? $choice->recipe['id']);
                        if ($matches && !isset($chosenKeys[$key])) {
                            $choices[] = $choice;
                            $chosenKeys[$key] = true;
                            break;
                        }
                    }
                }
                foreach ($choices as $winner) {
                    $next = $state;
                    $batchId = ($winner->recipe['from_freezer'] ?? false) ? (int) $winner->recipe['freezer_batch_id'] : null;
                    $freezerPortions = $batchId === null ? null : (int) $winner->recipe['freezer_portions'];
                    $next['suggestions'][] = new SuggestedMeal(
                        $date, $winner->recipe, $this->explanations->format($winner, $ranking),
                        isset($targets[$date]['id']) ? (int) $targets[$date]['id'] : null,
                        $batchId, $freezerPortions,
                    );
                    if ($batchId !== null) {
                        $next['freezer_remaining'][$batchId] -= $freezerPortions;
                        ++$next['freezer_meals'];
                    } else {
                        $next['cooking_dates'][$date] = true;
                        if ($this->isBatchCook($winner->recipe)) {
                            ++$next['batch_cooks'];
                        }
                    }
                    $next['last_used'][$winner->recipe['id']] = $date;
                    $next['windows'] = $this->scorer->introduce($winner->recipe, $date, $next['windows']);
                    $next['score'] += $winner->total;
                    $next['path'][] = (string) ($winner->recipe['candidate_key'] ?? $winner->recipe['id']);
                    $expanded[] = $next;
                }
            }
            usort($expanded, function (array $a, array $b) use ($settings): int {
                $aScore = $this->partialScore($a, $settings);
                $bScore = $this->partialScore($b, $settings);
                return ($bScore <=> $aScore) ?: (implode('|', $a['path']) <=> implode('|', $b['path']));
            });
            $states = array_slice($expanded, 0, self::BEAM_WIDTH);
        }
        $options = [];
        foreach ($states as $state) {
            $options[] = $this->evaluate($state, $fixed, $week, $purchaseOptions, $settings);
        }
        usort($options, static function (ScheduleOption $a, ScheduleOption $b): int {
            $aPath = implode('|', array_map(static fn (SuggestedMeal $meal): string => (string) ($meal->recipe['candidate_key'] ?? $meal->recipe['id']), $a->suggestions));
            $bPath = implode('|', array_map(static fn (SuggestedMeal $meal): string => (string) ($meal->recipe['candidate_key'] ?? $meal->recipe['id']), $b->suggestions));
            return ($b->score <=> $a->score) ?: ($aPath <=> $bPath);
        });
        $unique = [];
        foreach ($options as $option) {
            $key = implode('|', array_map(static fn (SuggestedMeal $meal): string => $meal->date . ':' . ($meal->recipe['candidate_key'] ?? $meal->recipe['id']), $option->suggestions));
            $unique[$key] ??= $option;
        }
        return array_slice(array_values($unique), 0, 3);
    }

    private function evaluate(array $state, array $fixed, array $week, array $purchaseOptions, array $settings): ScheduleOption
    {
        $meals = [];
        $cookingDates = [];
        $freezerMeals = 0;
        $batchCooks = 0;
        foreach ($fixed as $meal) {
            if ($meal['date'] < $week['start'] || $meal['date'] > $week['end']) {
                continue;
            }
            $meals[] = ['date' => $meal['date'], 'recipe' => $meal['recipe']];
            if ($meal['recipe']['from_freezer'] ?? false) {
                ++$freezerMeals;
            } else {
                $cookingDates[$meal['date']] = true;
                if ($this->isBatchCook($meal['recipe'])) {
                    ++$batchCooks;
                }
            }
        }
        foreach ($state['suggestions'] as $suggestion) {
            $meals[] = ['date' => $suggestion->date, 'recipe' => $suggestion->recipe];
            if ($suggestion->freezerBatchId !== null) {
                ++$freezerMeals;
            } else {
                $cookingDates[$suggestion->date] = true;
                if ($this->isBatchCook($suggestion->recipe)) {
                    ++$batchCooks;
                }
            }
        }
        $ingredientOccurrences = 0;
        $ingredients = [];
        $quantities = [];
        $batchDayMatches = 0;
        foreach ($meals as $meal) {
            $recipe = $meal['recipe'];
            if ($recipe['from_freezer'] ?? false) {
                continue;
            }
            if ($settings['preferred_batch_day'] !== null && $this->isBatchCook($recipe) && (int) (new DateTimeImmutable($meal['date']))->format('N') === (int) $settings['preferred_batch_day']) {
                ++$batchDayMatches;
            }
            foreach ($recipe['ingredients'] as $ingredient) {
                if ($ingredient['optional']) {
                    continue;
                }
                ++$ingredientOccurrences;
                $ingredients[(int) $ingredient['ingredient_id']] = true;
                if ($ingredient['quantity'] === null || $recipe['portions_prepared'] === null) {
                    continue;
                }
                $quantity = (float) $ingredient['quantity'] * (int) $recipe['portions_prepared'] / (int) $recipe['servings'];
                $normalized = $this->units->normalize($quantity, $ingredient['unit']);
                $key = $ingredient['ingredient_id'] . ':' . ($normalized['unit'] ?? '');
                $quantities[$key] ??= ['ingredient_id' => (int) $ingredient['ingredient_id'], 'quantity' => 0.0, 'unit' => $normalized['unit']];
                $quantities[$key]['quantity'] += $normalized['quantity'];
            }
        }
        $surplusRatio = 0.0;
        foreach ($quantities as $quantity) {
            $preferred = null;
            foreach ($purchaseOptions[$quantity['ingredient_id']] ?? [] as $option) {
                if ($option['preferred']) {
                    $preferred = $option;
                    break;
                }
            }
            if ($preferred === null) {
                continue;
            }
            $package = $this->units->normalize((float) $preferred['quantity'], $preferred['unit']);
            if ($package['unit'] !== $quantity['unit'] || $package['quantity'] === null) {
                continue;
            }
            $count = ceil($quantity['quantity'] / $package['quantity'] - 0.000000001);
            $surplusRatio += ($count * $package['quantity'] - $quantity['quantity']) / $package['quantity'];
        }
        $score = (int) $state['score'];
        $reasons = ['Recipe scores: ' . $score];
        $distinct = count($ingredients);
        $reuse = max(0, $ingredientOccurrences - $distinct);
        $surplusPenalty = (int) round((int) $settings['package_surplus_weight'] * $surplusRatio);
        $shoppingScore = -(int) $settings['distinct_ingredient_weight'] * $distinct + (int) $settings['ingredient_reuse_weight'] * $reuse - $surplusPenalty;
        $score += $shoppingScore;
        $reasons[] = "Shopping: $distinct distinct ingredients × " . (int) $settings['distinct_ingredient_weight'] . ", $reuse repeated uses × " . (int) $settings['ingredient_reuse_weight'] . ", package-surplus penalty $surplusPenalty ($shoppingScore)";
        $cookingNights = count($cookingDates);
        if ($settings['max_cooking_nights'] !== null && $cookingNights > (int) $settings['max_cooking_nights']) {
            $penalty = 50 * ($cookingNights - (int) $settings['max_cooking_nights']);
            $score -= $penalty;
            $reasons[] = "Cooking-night limit exceeded by " . ($cookingNights - (int) $settings['max_cooking_nights']) . " (-$penalty)";
        }
        $min = (int) $settings['preferred_freezer_meals_min'];
        $max = (int) $settings['preferred_freezer_meals_max'];
        if ($freezerMeals < $min || $freezerMeals > $max) {
            $distance = $freezerMeals < $min ? $min - $freezerMeals : $freezerMeals - $max;
            $score -= 20 * $distance;
            $reasons[] = "Freezer target missed by $distance (-" . (20 * $distance) . ')';
        } else {
            $reasons[] = "Freezer target met with $freezerMeals meal(s)";
        }
        $batchMin = (int) $settings['preferred_batch_cooks_min'];
        $batchMax = (int) $settings['preferred_batch_cooks_max'];
        if ($batchCooks < $batchMin || $batchCooks > $batchMax) {
            $distance = $batchCooks < $batchMin ? $batchMin - $batchCooks : $batchCooks - $batchMax;
            $score -= 100 * $distance;
            $reasons[] = "Batch-cooking target missed by $distance (-" . (100 * $distance) . ')';
        } else {
            $reasons[] = "Batch-cooking target met with $batchCooks meal(s)";
        }
        if ($batchDayMatches > 0) {
            $score += 5 * $batchDayMatches;
            $reasons[] = "Preferred batch-cooking day matches: $batchDayMatches (+" . (5 * $batchDayMatches) . ')';
        }
        $fingerprint = hash('sha256', json_encode(array_map(static fn (SuggestedMeal $meal): array => [
            $meal->date, $meal->recipe['candidate_key'] ?? $meal->recipe['id'],
            $meal->recipe['planned_servings'], $meal->recipe['portions_prepared'],
            $meal->freezerBatchId, $meal->freezerPortions,
        ], $state['suggestions']), JSON_THROW_ON_ERROR));
        return new ScheduleOption($state['suggestions'], $score, $cookingNights, $freezerMeals, $batchCooks, $distinct, $surplusRatio, $reasons, $fingerprint);
    }

    private function partialScore(array $state, array $settings): int
    {
        $score = (int) $state['score'];
        if ($settings['max_cooking_nights'] !== null) {
            $score -= 50 * max(0, count($state['cooking_dates']) - (int) $settings['max_cooking_nights']);
        }
        $score += 20 * min((int) $state['freezer_meals'], (int) $settings['preferred_freezer_meals_min']);
        $score += 100 * min((int) $state['batch_cooks'], (int) $settings['preferred_batch_cooks_min']);
        $score -= 100 * max(0, (int) $state['batch_cooks'] - (int) $settings['preferred_batch_cooks_max']);
        return $score;
    }

    private function isBatchCook(array $recipe): bool
    {
        return !($recipe['from_freezer'] ?? false)
            && (bool) $recipe['freezable']
            && $recipe['portions_prepared'] !== null
            && (int) $recipe['portions_prepared'] > (int) $recipe['planned_servings'];
    }
}
