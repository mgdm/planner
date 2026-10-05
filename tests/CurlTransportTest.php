<?php

declare(strict_types=1);

namespace Tests;

use App\Import\Http\CurlExecutor;
use App\Import\Http\CurlTransport;
use App\Service\ValidationException;
use PHPUnit\Framework\TestCase;

final class CurlTransportTest extends TestCase
{
    private function executor(array $headers = [], array $chunks = [], int $error = CURLE_OK): CurlExecutor
    {
        return new class($headers, $chunks, $error) implements CurlExecutor {
            public array $options = [];
            public function __construct(private array $headers, private array $chunks, private int $error) {}
            public function execute(array $options): array
            {
                $this->options = $options;
                $handle = curl_init();
                try {
                    foreach ($this->headers as $line) {
                        if ($options[CURLOPT_HEADERFUNCTION]($handle, $line) === 0) {
                            return ['status' => 200, 'error' => CURLE_WRITE_ERROR];
                        }
                    }
                    foreach ($this->chunks as $chunk) {
                        if ($options[CURLOPT_WRITEFUNCTION]($handle, $chunk) === 0) {
                            return ['status' => 200, 'error' => CURLE_WRITE_ERROR];
                        }
                    }
                    return ['status' => 200, 'error' => $this->error];
                } finally {
                    curl_close($handle);
                }
            }
        };
    }

    public function testPinsDnsDisablesProxyAndRedirectsAndVerifiesTls(): void
    {
        $executor = $this->executor(["HTTP/1.1 200 OK\r\n", "Content-Type: text/html\r\n"], ['<html>', '</html>']);
        $response = (new CurlTransport($executor))->get('https://recipes.example.org/recipe', ['93.184.215.14', '2606:4700:4700::1111']);
        self::assertSame('<html></html>', $response->body);
        self::assertSame('text/html', $response->headers['content-type']);
        self::assertSame(['recipes.example.org:443:93.184.215.14,[2606:4700:4700::1111]'], $executor->options[CURLOPT_RESOLVE]);
        self::assertFalse($executor->options[CURLOPT_FOLLOWLOCATION]);
        self::assertSame('', $executor->options[CURLOPT_PROXY]);
        self::assertSame('*', $executor->options[CURLOPT_NOPROXY]);
        self::assertTrue($executor->options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $executor->options[CURLOPT_SSL_VERIFYHOST]);
        self::assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $executor->options[CURLOPT_PROTOCOLS]);
        self::assertSame(5, $executor->options[CURLOPT_CONNECTTIMEOUT]);
        self::assertSame(15, $executor->options[CURLOPT_TIMEOUT]);
    }

    public function testStreamingBodyLimitAbortsBeforeCollectingExcessData(): void
    {
        $executor = $this->executor([], [str_repeat('x', CurlTransport::MAX_BYTES), 'x']);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('download limit');
        (new CurlTransport($executor))->get('https://recipes.example.org/', ['93.184.215.14']);
    }

    public function testStreamingHeaderLimitAborts(): void
    {
        $executor = $this->executor([str_repeat('x', CurlTransport::MAX_HEADER_BYTES + 1)]);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('download limit');
        (new CurlTransport($executor))->get('https://recipes.example.org/', ['93.184.215.14']);
    }

    public function testTimeoutAndTlsFailuresAreReported(): void
    {
        foreach ([CURLE_OPERATION_TIMEDOUT => 'timed out', CURLE_SSL_CONNECT_ERROR => 'securely'] as $error => $message) {
            try {
                (new CurlTransport($this->executor(error: $error)))->get('https://recipes.example.org/', ['93.184.215.14']);
                self::fail('Expected fetch error.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }
}
