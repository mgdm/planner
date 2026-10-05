<?php

declare(strict_types=1);

namespace App\Import\Http;

/** Small libcurl boundary so transport options and streaming limits can be tested without a network. */
interface CurlExecutor
{
    /** @return array{status: int, error: int} */
    public function execute(array $options): array;
}
