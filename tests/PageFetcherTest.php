<?php

declare(strict_types=1);

namespace Tests;

use App\Import\Http\CurlTransport;
use App\Import\Http\FetchResponse;
use App\Import\Http\PageFetcher;
use App\Import\Http\PublicUrlPolicy;
use App\Service\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageFetcherTest extends TestCase
{
    public function testRelativeRedirectsResolveAndPinEveryDestination(): void
    {
        $dns = new FakeDnsResolver(['recipes.example.org' => ['93.184.215.14'], 'cdn.example.org' => ['8.8.8.8']]);
        $http = new FakeHttpTransport([
            new FetchResponse(302, ['location' => '../dish?print=1'], ''),
            new FetchResponse(301, ['location' => '//cdn.example.org/final'], ''),
            new FetchResponse(200, ['content-type' => 'text/html; charset=utf-8'], '<html>Recipe</html>'),
        ]);
        $page = (new PageFetcher(new PublicUrlPolicy($dns), $http))->fetch('https://recipes.example.org/recipes/start');
        self::assertSame('https://cdn.example.org/final', $page['url']);
        self::assertSame('https://recipes.example.org/dish?print=1', $http->calls[1]['url']);
        self::assertSame(['8.8.8.8'], $http->calls[2]['addresses']);
        self::assertSame(['recipes.example.org', 'recipes.example.org', 'cdn.example.org'], $dns->calls);
    }

    #[DataProvider('unsafeRedirects')]
    public function testRedirectCannotReachPrivateOrUnsupportedDestinations(string $location): void
    {
        $http = new FakeHttpTransport([new FetchResponse(302, ['location' => $location], '')]);
        $fetcher = new PageFetcher(new PublicUrlPolicy(new FakeDnsResolver(['private.example.org' => ['10.0.0.1']])), $http);
        try {
            $fetcher->fetch('https://recipes.example.org/start');
            self::fail('Expected blocked redirect.');
        } catch (ValidationException) {
            self::assertCount(1, $http->calls);
        }
    }

    public static function unsafeRedirects(): iterable
    {
        foreach (['http://127.0.0.1/admin', '//169.254.169.254/latest', 'https://private.example.org/recipe', 'file:///etc/passwd', 'http://user:pass@example.org/', 'http://0x7f.0.0.1/', "https://example.org/\n", ''] as $url) {
            yield [$url];
        }
    }

    public function testRedirectLoopsAndLimit(): void
    {
        foreach ([
            [new FetchResponse(302, ['location' => '/start'], '')],
            array_map(static fn (int $i): FetchResponse => new FetchResponse(302, ['location' => '/hop' . $i], ''), range(1, 4)),
        ] as $responses) {
            $http = new FakeHttpTransport($responses);
            try {
                (new PageFetcher(new PublicUrlPolicy(new FakeDnsResolver()), $http))->fetch('https://recipes.example.org/start');
                self::fail('Expected redirect failure.');
            } catch (ValidationException $error) {
                self::assertStringContainsString('redirect', $error->getMessage());
                self::assertLessThanOrEqual(4, count($http->calls));
            }
        }
    }

    public function testSizeStatusAndContentTypeFailures(): void
    {
        foreach ([
            new FetchResponse(200, ['content-type' => 'text/html'], str_repeat('x', CurlTransport::MAX_BYTES + 1)),
            new FetchResponse(403, ['content-type' => 'text/html'], 'Forbidden'),
            new FetchResponse(429, ['content-type' => 'text/html'], 'Too many requests'),
            new FetchResponse(404, ['content-type' => 'text/html'], 'Not found'),
            new FetchResponse(200, ['content-type' => 'application/pdf'], '%PDF'),
            new FetchResponse(200, [], '<html></html>'),
        ] as $response) {
            try {
                (new PageFetcher(new PublicUrlPolicy(new FakeDnsResolver()), new FakeHttpTransport([$response])))->fetch('https://recipes.example.org/');
                self::fail('Expected response rejection.');
            } catch (ValidationException $error) {
                self::assertNotEmpty($error->errors);
            }
        }
    }

    public function testTimeoutDoesNotRetryOrFollowOtherLinks(): void
    {
        $http = new FakeHttpTransport([new ValidationException(['url' => 'The recipe page timed out.'])]);
        try {
            (new PageFetcher(new PublicUrlPolicy(new FakeDnsResolver()), $http))->fetch('https://recipes.example.org/');
            self::fail('Expected timeout.');
        } catch (ValidationException $error) {
            self::assertStringContainsString('timed out', $error->getMessage());
            self::assertCount(1, $http->calls);
        }
    }
}
