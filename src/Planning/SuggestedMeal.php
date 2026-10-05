<?php

declare(strict_types=1);

namespace App\Planning;

final readonly class SuggestedMeal
{
    /** @param array<string, mixed> $recipe */
    public function __construct(public string $date, public array $recipe, public string $explanation, public ?int $existingId, public ?int $freezerBatchId = null, public ?int $freezerPortions = null) {}
}
