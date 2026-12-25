<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * A video with its chapters and renditions. While it's UPLOADING, also how its upload is split.
 */
final class VideoDetails extends VideoListItem
{
    /**
     * @param list<Chapter>   $chapters
     * @param list<Rendition> $renditions
     */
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
        ?string $error,
        int|float|null $durationSeconds,
        public readonly string $transcriptStatus,
        public readonly array $chapters,
        public readonly array $renditions,
        /** UPLOADING only: every part but the last is exactly this size. */
        public readonly ?int $partSizeBytes = null,
        /** UPLOADING only. */
        public readonly ?int $partCount = null,
        ?string $posterUrl = null,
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
            $error,
            $durationSeconds,
            $posterUrl,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $json = parent::jsonSerialize() + [
            'transcriptStatus' => $this->transcriptStatus,
            'chapters' => $this->chapters,
            'renditions' => $this->renditions,
        ];
        // Left out, not null, when the video isn't uploading: as @octavideo/node answers it.
        if ($this->partSizeBytes !== null) {
            $json['partSizeBytes'] = $this->partSizeBytes;
        }
        if ($this->partCount !== null) {
            $json['partCount'] = $this->partCount;
        }
        return $json;
    }
}
