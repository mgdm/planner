<?php

declare(strict_types=1);

namespace App\Support;

/** Syntax-only HTTP URL handling. Network destination checks belong to PublicUrlPolicy. */
final class HttpUrl
{
    public static function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $url = trim($value);
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || !self::validPort($parts['port'] ?? null)) {
            return null;
        }
        return preg_replace('/^https?/i', strtolower((string) $parts['scheme']), $url);
    }

    private static function validPort(mixed $port): bool
    {
        return $port === null || (is_int($port) && $port >= 1 && $port <= 65535);
    }
}
