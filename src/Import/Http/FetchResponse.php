<?php

declare(strict_types=1);

namespace App\Import\Http;

final readonly class FetchResponse
{
    /** @param array<string, string> $headers Lowercase header names. */
    public function __construct(public int $status, public array $headers, public string $body) {}
}
