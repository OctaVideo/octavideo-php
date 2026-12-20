<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * A started upload: the new video, and how to split the file.
 */
final class Upload extends Video
{
    public function __construct(
        string $id,
        string $libraryId,
        ?string $collectionId,
        string $title,
        ?string $description,
        string $status,
        ?int $declaredSizeBytes,
        ?int $sourceSizeBytes,
        \DateTimeImmutable $createdAt,
        /** Every part but the last is exactly this size. */
        public readonly int $partSizeBytes,
        /** Parts are numbered from 1 to partCount. */
        public readonly int $partCount,
    ) {
        parent::__construct(
            $id,
            $libraryId,
            $collectionId,
            $title,
            $description,
            $status,
            $declaredSizeBytes,
            $sourceSizeBytes,
            $createdAt,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return parent::jsonSerialize() + ['partSizeBytes' => $this->partSizeBytes, 'partCount' => $this->partCount];
    }
}
