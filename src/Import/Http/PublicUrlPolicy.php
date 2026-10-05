<?php

declare(strict_types=1);

namespace App\Import\Http;

use App\Service\ValidationException;
use App\Support\HttpUrl;

final class PublicUrlPolicy
{
    public function __construct(private DnsResolver $dns) {}

    /** Normalize before both validation and use by cURL, avoiding parser differences. */
    public function normalize(string $url): string
    {
        $normalized = HttpUrl::normalize($url);
        if ($normalized === null) {
            throw new ValidationException(['url' => 'Enter a valid public HTTP or HTTPS URL (up to 2048 characters).']);
        }
        $url = $normalized;
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new ValidationException(['url' => 'Enter a valid public HTTP or HTTPS URL (up to 2048 characters).']);
        }
        $host = strtolower(rtrim($parts['host'], '.'));
        $ip = trim($host, '[]');
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            // Reject alternate IP notation (127.1, integer/hex/octal hosts) before libcurl sees it.
            if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.') || preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]+)$/i', $host) || preg_match('/^(?:[0-9.]+|(?:0x[0-9a-f]+\.)*(?:0x[0-9a-f]+|[0-9]+))$/i', $host)) {
                throw new ValidationException(['url' => 'Use a public hostname or a standard IP address.']);
            }
            foreach (['localhost', 'local', 'internal', 'home', 'lan', 'test', 'invalid'] as $suffix) {
                if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                    throw new ValidationException(['url' => 'Local and internal recipe URLs are not allowed.']);
                }
            }
        }
        $port = $parts['port'] ?? null;
        return strtolower($parts['scheme']) . '://' . $host . ($port === null ? '' : ':' . $port)
            . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** @return list<string> Validated addresses to pin for this specific request. */
    public function addresses(string $url): array
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->dns->resolve($host);
        if ($addresses === []) {
            throw new ValidationException(['url' => 'The recipe host has no usable public IP addresses.']);
        }
        foreach ($addresses as $address) {
            if (!$this->isPublic($address)) {
                throw new ValidationException(['url' => 'The URL resolves to a private, local, reserved, or otherwise unsupported address.']);
            }
        }
        return array_values(array_unique($addresses));
    }

    public function isPublic(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }
        $binary = inet_pton($ip);
        if (strlen($binary) === 4) {
            // Multicast is not a unicast web destination, even on globally routed ranges.
            return ord($binary[0]) < 224;
        }
        // Only global unicast IPv6; exclude translation/tunnelling and special-purpose prefixes.
        $hex = bin2hex($binary);
        return (ord($binary[0]) & 0xe0) === 0x20
            && !str_starts_with($hex, '2002')
            && !str_starts_with($hex, '20010db8')
            && !(str_starts_with($hex, '2001') && hexdec(substr($hex, 4, 4)) < 0x0200)
            && !str_starts_with($hex, '3fff0');
    }
}
