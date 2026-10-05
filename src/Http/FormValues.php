<?php

declare(strict_types=1);

namespace App\Http;

/** Keep malformed nested request values from reaching text controls when redisplaying errors. */
final class FormValues
{
    public static function scalars(array $values): array
    {
        return array_map(static fn (mixed $value): mixed => is_scalar($value) || $value === null ? $value : '', $values);
    }

    public static function recipe(array $values): array
    {
        $result = self::scalars($values);
        $result['tags'] = self::labels($values['tags'] ?? []);
        $result['ingredients'] = [];
        foreach (is_array($values['ingredients'] ?? null) ? $values['ingredients'] : [] as $row) {
            $result['ingredients'][] = is_array($row) ? self::scalars($row) : [];
        }
        return $result;
    }

    public static function ingredient(array $values): array
    {
        return array_replace(self::scalars($values), ['aliases' => self::labels($values['aliases'] ?? [])]);
    }

    private static function labels(mixed $values): array|string
    {
        return is_array($values) ? array_values(array_filter($values, is_string(...))) : (is_string($values) ? $values : '');
    }
}
