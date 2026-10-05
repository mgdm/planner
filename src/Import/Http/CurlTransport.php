<?php

declare(strict_types=1);

namespace App\Import\Http;

use App\Service\ValidationException;
use CurlHandle;

final class CurlTransport implements HttpTransport
{
    public const MAX_BYTES = 2097152;
    public const MAX_HEADER_BYTES = 65536;
    public const TIMEOUT_SECONDS = 15;

    public function __construct(private CurlExecutor $executor = new NativeCurlExecutor()) {}

    public function get(string $url, array $addresses): FetchResponse
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT) ?: (parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80);
        $body = '';
        $headers = [];
        $headerBytes = 0;
        $tooLarge = false;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'MealPlanner/1.0 (recipe metadata import)',
            CURLOPT_HTTPHEADER => ['Accept: text/html, application/xhtml+xml'],
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $curl, string $line) use (&$headers, &$headerBytes, &$tooLarge): int {
                $length = strlen($line);
                $headerBytes += $length;
                if ($headerBytes > self::MAX_HEADER_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    if (in_array($name, ['location', 'content-type', 'content-length'], true)) {
                        $headers[$name] = trim($value);
                    }
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $curl, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (!filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            $ips = array_map(static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $addresses);
            $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . implode(',', $ips)];
        }
        $result = $this->executor->execute($options);
        if ($tooLarge) {
            throw new ValidationException(['url' => 'The page exceeds the download limit (2 MiB of HTML or 64 KiB of headers). Paste or upload the recipe JSON instead.']);
        }
        if ($result['error'] !== CURLE_OK) {
            $message = $result['error'] === CURLE_OPERATION_TIMEDOUT
                ? 'The recipe page timed out. Try again or paste/upload its JSON.'
                : 'The recipe page could not be fetched securely. Check the URL or use paste/upload instead.';
            throw new ValidationException(['url' => $message]);
        }
        return new FetchResponse($result['status'], $headers, $body);
    }
}
