<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * @internal
 */
final class Duration
{
    /** Whole milliseconds, rounded up, for cURL's *_MS options. */
    public static function milliseconds(float $seconds): int
    {
        return max(1, (int) ceil($seconds * 1000));
    }

    /** Seconds as they read best in a message: `10`, `0.25`. */
    public static function text(float $seconds): string
    {
        return rtrim(rtrim(sprintf('%.3f', $seconds), '0'), '.');
    }

    private function __construct()
    {
    }
}
