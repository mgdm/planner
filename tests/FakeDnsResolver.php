<?php

declare(strict_types=1);

namespace Tests;

use App\Import\Http\DnsResolver;

final class FakeDnsResolver implements DnsResolver
{
    public array $calls = [];

    public function __construct(public array $hosts = []) {}

    public function resolve(string $host): array
    {
        $this->calls[] = $host;
        return $this->hosts[$host] ?? ['93.184.215.14'];
    }
}
