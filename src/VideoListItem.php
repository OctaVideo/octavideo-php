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
        /**
         * Its cover, a JPEG that anyone with the address can open: for your own pages' lists. null until the video is
         * READY, and for a video with no cover. The address can change, so read it again rather than storing it.
         */
        public readonly ?string $posterUrl = null,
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

    /** A video serialized by 0.1.0 (in an app's cache, say) has no cover: null, not an uninitialized property. */
    public function __wakeup(): void
    {
        if (!array_key_exists('posterUrl', get_object_vars($this))) {
            // Allowed: it's still uninitialized here. PHPStan's rule knows constructors only.
            $this->posterUrl = null; // @phpstan-ignore property.readOnlyAssignNotInConstructor
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return parent::jsonSerialize() + [
            'error' => $this->error,
            'durationSeconds' => $this->durationSeconds,
            'posterUrl' => $this->posterUrl,
        ];
    }
}
