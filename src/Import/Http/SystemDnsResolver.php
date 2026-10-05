<?php

declare(strict_types=1);

namespace App\Import\Http;

use App\Service\ValidationException;

final class SystemDnsResolver implements DnsResolver
{
    public function resolve(string $host): array
    {
        // Resolve an absolute DNS name, without the operating system's search suffixes.
        $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
        if ($records === false) {
            throw new ValidationException(['url' => 'The recipe host could not be resolved. Check the URL or try again later.']);
        }
        $addresses = [];
        foreach ($records as $record) {
            if (isset($record['ip']) || isset($record['ipv6'])) {
                $addresses[] = $record['ip'] ?? $record['ipv6'];
            }
        }
        return array_values(array_unique($addresses));
    }
}
