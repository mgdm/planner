<?php

declare(strict_types=1);

namespace App\Planning;

final readonly class IngredientWindow
{
    public function __construct(public string $introduced, public string $expires) {}
}
