<?php

declare(strict_types=1);

namespace Tests;

use App\Import\Http\PublicUrlPolicy;
use App\Service\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicUrlPolicyTest extends TestCase
{
    #[DataProvider('unsafeUrls')]
    public function testRejectsUnsafeUrlsBeforeHttp(string $url): void
    {
        $policy = new PublicUrlPolicy(new FakeDnsResolver());
        $this->expectException(ValidationException::class);
        $policy->addresses($policy->normalize($url));
    }

    public static function unsafeUrls(): iterable
    {
        foreach (['file:///etc/passwd', 'ftp://example.org/recipe', 'https://user:password@example.org/', 'http://localhost/', 'http://printer.local/', 'http://127.0.0.1/', 'http://127.1/', 'http://2130706433/', 'http://0x7f000001/', 'http://0x7f.0.0.1/', 'http://0177.0.0.1/', 'http://127.0.0.1./', 'http://10.0.0.1/', 'http://172.16.0.1/', 'http://192.168.1.1/', 'http://169.254.169.254/', 'http://100.64.0.1/', 'http://0.0.0.0/', 'http://224.0.0.1/', 'http://198.18.0.1/', 'http://192.0.2.1/', 'http://[::1]/', 'http://[::ffff:127.0.0.1]/', 'http://[fc00::1]/', 'http://[fe80::1]/', 'http://[64:ff9b::7f00:1]/', 'http://[2002:7f00:1::]/', 'http://[2001:db8::1]/', 'http://[ff02::1]/', 'http://[::]/', 'http://example.org:0/', "http://example.org/\r\nHost: localhost", 'http://example.org\@127.0.0.1/', 'http://127%2e0%2e0%2e1/'] as $url) {
            yield [$url];
        }
    }

    public function testMixedDnsAnswersAreRejected(): void
    {
        $policy = new PublicUrlPolicy(new FakeDnsResolver(['recipes.example.org' => ['93.184.215.14', '127.0.0.1']]));
        $this->expectException(ValidationException::class);
        $policy->addresses($policy->normalize('https://recipes.example.org/recipe'));
    }

    public function testPublicIpsAndNormalizedHost(): void
    {
        $dns = new FakeDnsResolver();
        $policy = new PublicUrlPolicy($dns);
        $url = $policy->normalize('HTTPS://Recipes.Example.ORG./recipe?q=1#steps');
        self::assertSame('https://recipes.example.org/recipe?q=1', $url);
        self::assertSame(['93.184.215.14'], $policy->addresses($url));
        self::assertSame(['recipes.example.org'], $dns->calls);
        self::assertTrue($policy->isPublic('2606:4700:4700::1111'));
        self::assertSame(['8.8.8.8'], $policy->addresses('https://8.8.8.8/'));
    }

    public function testEmptyDnsFailsClosed(): void
    {
        $policy = new PublicUrlPolicy(new FakeDnsResolver(['recipes.example.org' => []]));
        $this->expectException(ValidationException::class);
        $policy->addresses('https://recipes.example.org/');
    }
}
