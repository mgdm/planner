<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\Calendar;

final class PlanningRules
{
    public function __construct(private Calendar $calendar) {}

    /** @return array{date: string, meal_slot: string} */
    public function location(array $input): array
    {
        $date = Input::text($input['date'] ?? '', 'date');
        $this->calendar->date($date);
        $this->calendar->week($date);
        $slot = Input::text($input['meal_slot'] ?? '', 'meal slot');
        if (!array_key_exists($slot, Calendar::SLOTS)) {
            throw new ValidationException(['meal_slot' => 'Choose breakfast, lunch, or dinner.']);
        }
        return ['date' => $date, 'meal_slot' => $slot];
    }

    public function assertUnlocked(array $entry): void
    {
        if ($entry['locked']) {
            throw new ValidationException(['locked' => 'This meal is locked. Unlock it explicitly before editing, moving, replacing, or clearing it.']);
        }
    }
}
