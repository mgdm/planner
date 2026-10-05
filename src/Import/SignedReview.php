<?php

declare(strict_types=1);

namespace App\Import;

use App\Service\ValidationException;
use Closure;
use JsonException;

/** Session-bound review proof; the signing secret is never included in HTML. */
final class SignedReview
{
    public function __construct(private string $secret, private ?Closure $clock = null) {}

    public function issue(array $recipe): string
    {
        $payload = base64_encode(json_encode([
            'id' => bin2hex(random_bytes(24)), 'expires' => $this->now() + 3600, 'recipe' => $recipe,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $payload . '.' . hash_hmac('sha256', $payload, $this->secret);
    }

    public function read(string $token): array
    {
        $invalid = static fn () => new ValidationException(['review' => 'This import review is invalid or expired. Preview the document again.']);
        if (strlen($token) > 2 * CanonicalRecipe::MAX_BYTES) {
            throw $invalid();
        }
        $parts = explode('.', $token);
        if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', $parts[0], $this->secret), $parts[1])) {
            throw $invalid();
        }
        try {
            $payload = base64_decode($parts[0], true);
            $review = $payload === false ? null : json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $invalid();
        }
        if (!is_array($review) || !is_string($review['id'] ?? null) || !is_int($review['expires'] ?? null) || $review['expires'] <= $this->now() || !is_array($review['recipe'] ?? null)) {
            throw $invalid();
        }
        return $review;
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
