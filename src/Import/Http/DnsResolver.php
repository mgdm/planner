<?php

declare(strict_types=1);

namespace App\Import\Http;

interface DnsResolver
{
    /** @return list<string> All returned A/AAAA addresses. */
    public function resolve(string $host): array;
}
