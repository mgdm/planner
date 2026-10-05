<?php

declare(strict_types=1);

namespace Tests;

use App\Import\Http\FetchResponse;
use App\Import\Http\HttpTransport;
use Throwable;

final class FakeHttpTransport implements HttpTransport
{
    public array $calls = [];

    public function __construct(public array $responses) {}

    public function get(string $url, array $addresses): FetchResponse
    {
        $this->calls[] = ['url' => $url, 'addresses' => $addresses];
        $response = array_shift($this->responses);
        if ($response instanceof Throwable) {
            throw $response;
        }
        if (!$response instanceof FetchResponse) {
            throw new \LogicException('Unexpected HTTP request: ' . $url);
        }
        return $response;
    }
}
