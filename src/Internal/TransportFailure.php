<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * A request that got no answer.
 *
 * @internal
 */
final class TransportFailure
{
    public function __construct(
        /** Our own timeout ended it. */
        public readonly bool $timedOut,
        /** What went wrong, e.g. `cURL error 7: Failed to connect to …`. */
        public readonly string $detail,
    ) {
    }
}
