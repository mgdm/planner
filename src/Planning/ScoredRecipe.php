<?php

declare(strict_types=1);

namespace App\Planning;

final readonly class ScoredRecipe
{
    /** @param array<string, mixed> $recipe @param list<ScoreReason> $reasons */
    public function __construct(public array $recipe, public array $reasons, public int $total) {}
}
