<?php

declare(strict_types=1);

namespace Tests;

use App\Support\HttpUrl;
use PHPUnit\Framework\TestCase;

final class HttpUrlTest extends TestCase
{
    public function testNormalizesSupportedUrlsWithoutPerformingNetworkChecks(): void
    {
        self::assertSame('https://Example.org/recipe', HttpUrl::normalize('  HTTPS://Example.org/recipe  '));
        self::assertSame('http://127.0.0.1/path', HttpUrl::normalize('http://127.0.0.1/path'));
    }

    public function testRejectsUnsupportedMalformedAndCredentialedUrls(): void
    {
        foreach ([null, [], '', 'relative/path', 'javascript:alert(1)', 'ftp://example.org/', 'https://user:password@example.org/', 'https://example.org:0/', 'https://example.org:99999/', "https://example.org/\r\nHost: local"] as $url) {
            self::assertNull(HttpUrl::normalize($url));
        }
    }
}
