<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\EventRepository;
use App\Repository\MealPlanRepository;
use App\Support\Calendar;

final class PlannerQueryService
{
    public function __construct(private MealPlanRepository $entries, private EventRepository $events, private Calendar $calendar) {}

    public function week(mixed $date = null): array
    {
        $week = $this->calendar->week($date === null ? null : Input::text($date, 'week'));
        $entries = [];
        $events = [];
        foreach ($this->entries->between($week['start'], $week['end']) as $entry) {
            $entries[$entry['date']][$entry['meal_slot']] = $entry;
        }
        foreach ($this->events->between($week['start'], $week['end']) as $event) {
            $events[$event['date']][$event['meal_slot']] = $event;
        }
        foreach ($week['days'] as &$day) {
            $day['slots'] = [];
            foreach (Calendar::SLOTS as $slot => $label) {
                $day['slots'][] = ['key' => $slot, 'label' => $label, 'entry' => $entries[$day['date']][$slot] ?? null, 'event' => $events[$day['date']][$slot] ?? null];
            }
        }
        unset($day);
        $historyEnd = min($week['start'], $this->calendar->today());
        $historyStart = max('0001-01-01', $this->calendar->date($historyEnd)->modify('-42 days')->format('Y-m-d'));
        $week['history'] = array_values(array_filter($this->entries->between($historyStart, $historyEnd), static fn (array $entry): bool => $entry['date'] < $historyEnd && in_array($entry['status'], ['planned', 'completed'], true) && $entry['recipe_id'] !== null));
        return $week;
    }
}
