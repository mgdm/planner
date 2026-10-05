<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\MealPlanRepository;
use App\Support\Calendar;
use App\Support\UnitNormalizer;

final class ShoppingListService
{
    public function __construct(private MealPlanRepository $entries, private Calendar $calendar, private UnitNormalizer $units) {}

    public function generate(array $input): array
    {
        $currentWeek = $this->calendar->week();
        $start = Input::text($input['start'] ?? $currentWeek['start'], 'start date');
        $end = Input::text($input['end'] ?? $currentWeek['end'], 'end date');
        $startDate = $this->calendar->date($start);
        $endDate = $this->calendar->date($end);
        if ($endDate < $startDate) {
            throw new ValidationException(['date' => 'The shopping-list end date must be on or after its start date.']);
        }
        if ((int) $startDate->diff($endDate)->format('%a') > 366) {
            throw new ValidationException(['date' => 'Choose a shopping-list range of no more than 367 days.']);
        }
        $includeOptional = (bool) Input::boolean($input['include_optional'] ?? false, 'include optional');
        $items = [];
        foreach ($this->entries->shoppingIngredients($start, $end) as $row) {
            if ($row['optional'] && !$includeOptional) {
                continue;
            }
            $quantity = $row['quantity'] === null ? null : (float) $row['quantity'] * (int) $row['portions_prepared'] / (int) $row['recipe_servings'];
            $normalized = $this->units->normalize($quantity, $row['unit']);
            $key = implode(':', [(int) $row['ingredient_id'], $normalized['quantity'] === null ? 'unknown' : 'known', $normalized['unit'] ?? '']);
            $items[$key] ??= [
                'ingredient_id' => (int) $row['ingredient_id'],
                'aggregation_key' => $key,
                'name' => $row['ingredient_name'],
                'category' => $row['category'] ?: 'Other',
                'quantity' => $normalized['quantity'] === null ? null : 0.0,
                'unit' => $normalized['unit'],
                'optional' => (bool) $row['optional'],
                'sources' => [],
            ];
            if ($normalized['quantity'] !== null) {
                $items[$key]['quantity'] += $normalized['quantity'];
            }
            $items[$key]['optional'] = $items[$key]['optional'] && (bool) $row['optional'];
            $sourceKey = (int) $row['entry_id'];
            $items[$key]['sources'][$sourceKey] ??= [
                'entry_id' => (int) $row['entry_id'],
                'recipe_id' => (int) $row['recipe_id'],
                'date' => $row['date'],
                'meal_slot' => $row['meal_slot'],
                'recipe_name' => $row['recipe_name'],
                'quantity' => $normalized['quantity'] === null ? null : 0.0,
                'unit' => $normalized['unit'],
            ];
            if ($normalized['quantity'] !== null) {
                $items[$key]['sources'][$sourceKey]['quantity'] += $normalized['quantity'];
            }
        }
        foreach ($items as &$item) {
            $item['display_quantity'] = $item['quantity'] === null ? null : $this->units->format($item['quantity']);
            foreach ($item['sources'] as &$source) {
                $source['display_quantity'] = $source['quantity'] === null ? null : $this->units->format($source['quantity']);
            }
            unset($source);
            $item['sources'] = array_values($item['sources']);
        }
        unset($item);
        uasort($items, static fn (array $a, array $b): int => [strtolower($a['category']), strtolower($a['name']), $a['unit'] ?? ''] <=> [strtolower($b['category']), strtolower($b['name']), $b['unit'] ?? '']);
        $groups = [];
        foreach ($items as $item) {
            $groups[$item['category']][] = $item;
        }
        return [
            'start' => $start,
            'end' => $end,
            'include_optional' => $includeOptional,
            'groups' => $groups,
            'item_count' => count($items),
        ];
    }
}
