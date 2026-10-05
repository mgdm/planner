<?php

declare(strict_types=1);

namespace App\Import\Http;

use App\Service\ValidationException;
use Opis\Uri\Uri;

final class PageFetcher
{
    public const MAX_REDIRECTS = 3;

    public function __construct(private PublicUrlPolicy $policy, private HttpTransport $transport) {}

    /** @return array{url: string, html: string} */
    public function fetch(string $input): array
    {
        $url = $this->policy->normalize($input);
        $visited = [];
        for ($redirects = 0; ; ++$redirects) {
            if (isset($visited[$url])) {
                throw new ValidationException(['url' => 'The page redirects in a loop. Use its final public recipe URL instead.']);
            }
            $visited[$url] = true;
            $response = $this->transport->get($url, $this->policy->addresses($url));
            if (strlen($response->body) > CurlTransport::MAX_BYTES) {
                throw new ValidationException(['url' => 'The page is larger than the 2 MiB download limit.']);
            }
            if (in_array($response->status, [301, 302, 303, 307, 308], true)) {
                if ($redirects >= self::MAX_REDIRECTS) {
                    throw new ValidationException(['url' => 'The page redirects too many times. Paste the final recipe URL instead.']);
                }
                $location = $response->headers['location'] ?? '';
                if ($location === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $location)) {
                    throw new ValidationException(['url' => 'The page returned an invalid redirect.']);
                }
                $reference = Uri::create($location);
                if ($reference === null) {
                    throw new ValidationException(['url' => 'The page returned an invalid redirect URL.']);
                }
                $url = $this->policy->normalize((string) $reference->resolve($url));
                continue;
            }
            if ($response->status !== 200) {
                throw new ValidationException(['url' => 'The recipe site returned HTTP ' . $response->status . '. It may require login or block automated requests. Try paste/upload instead.']);
            }
            $type = strtolower(trim(explode(';', $response->headers['content-type'] ?? '')[0]));
            if (!in_array($type, ['text/html', 'application/xhtml+xml'], true)) {
                throw new ValidationException(['url' => 'The URL did not return an HTML webpage. Use paste/upload for a JSON document.']);
            }
            return ['url' => $url, 'html' => $response->body];
        }
    }
}
