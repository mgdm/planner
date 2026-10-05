<?php

declare(strict_types=1);

namespace App\Service;

/** Shared validation for service inputs, independent of HTTP. */
final class Input
{
    public static function text(mixed $value, string $field, bool $trim = true): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new ValidationException([$field => "$field must be text."]);
        }
        return $trim ? trim($value) : $value;
    }

    public static function integer(mixed $value, string $field, int $minimum, bool $nullable = false): ?int
    {
        if ($nullable && ($value === null || $value === '')) {
            return null;
        }
        if ((!is_int($value) && !is_string($value)) || filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < $minimum) {
            throw new ValidationException([$field => "$field must be a whole number of at least $minimum."]);
        }
        return (int) $value;
    }

    public static function number(mixed $value, string $field, float $minimum, bool $nullable = false): ?float
    {
        if ($nullable && ($value === null || $value === '')) {
            return null;
        }
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value) || !is_finite((float) $value) || (float) $value < $minimum) {
            throw new ValidationException([$field => "$field must be a number of at least $minimum."]);
        }
        return (float) $value;
    }

    public static function boolean(mixed $value, string $field): int
    {
        if (!in_array($value, [null, false, true, 0, 1, '0', '1'], true)) {
            throw new ValidationException([$field => "$field must be true or false."]);
        }
        return (int) (bool) $value;
    }

    public static function labels(mixed $value, string $field, string $separator = ','): array
    {
        if (is_string($value)) {
            $value = explode($separator, str_replace("\r", '', $value));
        }
        if (!is_array($value)) {
            throw new ValidationException([$field => "$field must be a list."]);
        }
        $result = [];
        foreach ($value as $label) {
            $label = self::text($label, $field);
            if ($label !== '') {
                $result[strtolower($label)] = $label;
            }
        }
        return array_values($result);
    }
}
