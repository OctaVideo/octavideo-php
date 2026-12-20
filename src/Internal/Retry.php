<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * When to try again, and how long to wait first.
 *
 * @internal
 */
final class Retry
{
    /** The answers worth another try, besides no answer at all. */
    public const STATUSES = [429, 502, 503, 504];
    private const MAX_WAIT = 30;

    /** 0.5 s, 1 s, 2 s, … up to 8 s, with ±25 % jitter. */
    public static function backoff(int $attempt): float
    {
        $base = min(0.5 * 2 ** min($attempt, 10), 8.0);
        return $base * (0.75 + mt_rand() / mt_getrandmax() * 0.5);
    }

    /**
     * Retry-After in seconds: whole seconds, capped at 30. Null if absent or anything else (an HTTP date included),
     * which falls back to the backoff. Seconds only, as the other SDKs read it (fixtures/retry-after.json).
     */
    public static function retryAfter(?string $header): ?float
    {
        if ($header === null) {
            return null;
        }
        $value = trim($header);
        if (preg_match('/^\d+$/D', $value) !== 1) {
            return null;
        }
        $digits = ltrim($value, '0');
        // Compared as text first: a long number would overflow an int.
        return (float) (strlen($digits) > 2 ? self::MAX_WAIT : min((int) $value, self::MAX_WAIT));
    }

    private function __construct()
    {
    }
}
