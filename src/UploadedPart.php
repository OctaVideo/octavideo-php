<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * A part storage has, with its size.
 */
final class UploadedPart extends CompletedPart
{
    public function __construct(int $partNumber, string $etag, public readonly int $sizeBytes)
    {
        parent::__construct($partNumber, $etag);
    }

    /** @return array<string, int|string> */
    public function jsonSerialize(): array
    {
        return parent::jsonSerialize() + ['sizeBytes' => $this->sizeBytes];
    }
}
