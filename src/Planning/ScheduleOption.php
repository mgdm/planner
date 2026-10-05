<?php

declare(strict_types=1);

namespace App\Planning;

final readonly class ScheduleOption
{
    /** @param list<SuggestedMeal> $suggestions @param list<string> $reasons */
    public function __construct(
        public array $suggestions,
        public int $score,
        public int $cookingNights,
        public int $freezerMeals,
        public int $batchCooks,
        public int $distinctIngredients,
        public float $packageSurplusRatio,
        public array $reasons,
        public string $fingerprint,
    ) {}
}
