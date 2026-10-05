<?php

declare(strict_types=1);

namespace App\Planning;

final readonly class ScoreReason
{
    public function __construct(public int $points, public string $description) {}
}
