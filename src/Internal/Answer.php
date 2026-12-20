<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * An HTTP answer, read in full.
 *
 * @internal
 */
final class Answer
{
    /** @param array<string, string> $headers Names in lower case. */
    public function __construct(
        public readonly int $status,
        public readonly string $reason,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
