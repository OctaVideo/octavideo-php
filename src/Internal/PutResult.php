<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * How one part's PUT ended: storage's answer, or a failure.
 *
 * @internal
 */
final class PutResult
{
    public function __construct(
        public readonly int $partNumber,
        public readonly int $status = 0,
        /** The ETag header as it came, quotes included; null when there was none. */
        public readonly ?string $etag = null,
        /** Storage's error code from its XML answer, if any. */
        public readonly string $code = '',
        /** No answer (a ConnectionException, worth another try), or a reason to stop (anything else). */
        public readonly ?\Throwable $failure = null,
    ) {
    }
}
