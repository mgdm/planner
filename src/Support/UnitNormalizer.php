<?php

declare(strict_types=1);

namespace App\Support;

final class UnitNormalizer
{
    /** @return array{quantity: ?float, unit: ?string} */
    public function normalize(?float $quantity, ?string $unit): array
    {
        $unit = $unit === null || trim($unit) === '' ? null : strtolower(trim($unit));
        if ($quantity === null) {
            return ['quantity' => null, 'unit' => $unit];
        }
        return match ($unit) {
            'kg' => ['quantity' => $quantity * 1000, 'unit' => 'g'],
            'l' => ['quantity' => $quantity * 1000, 'unit' => 'ml'],
            default => ['quantity' => $quantity, 'unit' => $unit],
        };
    }

    public function format(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }
}
