<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * A video in the library's list.
 */
class VideoListItem extends Video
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
        /** Why it failed (FAILED only): `ENCODING_FAILED`, `NOT_A_VIDEO`, `CANCELLED` or `SIZE_MISMATCH`. */
        public readonly ?string $error,
        /** Its length, once the encoder has read it. */
        public readonly int|float|null $durationSeconds,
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
        return parent::jsonSerialize() + ['error' => $this->error, 'durationSeconds' => $this->durationSeconds];
    }
}
