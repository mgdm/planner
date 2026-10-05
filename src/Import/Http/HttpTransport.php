<?php

declare(strict_types=1);

namespace App\Import\Http;

interface HttpTransport
{
    /** A single request, with no redirects or proxies, pinned to the supplied public IPs. */
    public function get(string $url, array $addresses): FetchResponse;
}
