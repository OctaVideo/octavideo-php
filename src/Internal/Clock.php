<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * Time, replaceable in the SDK's tests.
 *
 * @internal
 */
interface Clock
{
    /** Seconds on a clock that never goes back. */
    public function now(): float;

    public function sleep(float $seconds): void;
}
