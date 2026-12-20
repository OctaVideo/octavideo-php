<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * A part storage has, as `completeUpload()` needs it.
 */
class CompletedPart implements \JsonSerializable
{
    public function __construct(
        public readonly int $partNumber,
        /** The ETag storage answered the part's PUT with, as it came (quotes included). */
        public readonly string $etag,
    ) {
    }

    /** @return array<string, int|string> */
    public function jsonSerialize(): array
    {
        return ['partNumber' => $this->partNumber, 'etag' => $this->etag];
    }
}
