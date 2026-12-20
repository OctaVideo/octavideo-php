<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * What storage has of an upload so far. After the upload is complete: 100 %, with no parts listed.
 */
final class UploadProgress implements \JsonSerializable
{
    /**
     * @param list<UploadedPart> $parts
     * @param list<int>          $missingParts The part numbers storage doesn't have yet.
     */
    public function __construct(
        public readonly string $videoId,
        /** One of the `VideoStatus` constants. */
        public readonly string $status,
        public readonly int $declaredSizeBytes,
        public readonly int $partSizeBytes,
        public readonly int $partCount,
        public readonly int $uploadedBytes,
        public readonly int $uploadedPartCount,
        /** 0 to 100, two decimals. */
        public readonly int|float $progressPercent,
        public readonly array $parts,
        public readonly array $missingParts,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'videoId' => $this->videoId,
            'status' => $this->status,
            'declaredSizeBytes' => $this->declaredSizeBytes,
            'partSizeBytes' => $this->partSizeBytes,
            'partCount' => $this->partCount,
            'uploadedBytes' => $this->uploadedBytes,
            'uploadedPartCount' => $this->uploadedPartCount,
            'progressPercent' => $this->progressPercent,
            'parts' => $this->parts,
            'missingParts' => $this->missingParts,
        ];
    }
}
