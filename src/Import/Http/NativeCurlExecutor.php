<?php

declare(strict_types=1);

namespace App\Import\Http;

final class NativeCurlExecutor implements CurlExecutor
{
    public function execute(array $options): array
    {
        $handle = curl_init();
        try {
            curl_setopt_array($handle, $options);
            curl_exec($handle);
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'error' => curl_errno($handle)];
        } finally {
            curl_close($handle);
        }
    }
}
