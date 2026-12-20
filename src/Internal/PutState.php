<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * One running PUT.
 *
 * @internal
 */
final class PutState
{
    public ?\CurlHandle $handle = null;
    public ?string $etag = null;
    public string $answer = '';
    /** The last status line was a final answer's (2xx or more), not a 100 Continue's. */
    public bool $final = false;
    /** A final answer's headers came in full. */
    public bool $answered = false;
    public bool $shrunk = false;

    public function __construct(
        public readonly int $partNumber,
        public readonly string $url,
        public readonly float $timeout,
    ) {
    }
}
