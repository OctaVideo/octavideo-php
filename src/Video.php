<?php

declare(strict_types=1);

namespace OctaVideo;

use OctaVideo\Internal\Json;

/**
 * A video of the library.
 */
class Video implements \JsonSerializable
{
    public function __construct(
        public readonly string $id,
        public readonly string $libraryId,
        /** The collection it's in, or null at the library's top level. */
        public readonly ?string $collectionId,
        public readonly string $title,
        public readonly ?string $description,
        /** One of the `VideoStatus` constants. */
        public readonly string $status,
        /** The size the upload declared, in bytes. */
        public readonly ?int $declaredSizeBytes,
        /** The size storage holds, once the upload is complete. */
        public readonly ?int $sourceSizeBytes,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'libraryId' => $this->libraryId,
            'collectionId' => $this->collectionId,
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status,
            'declaredSizeBytes' => $this->declaredSizeBytes,
            'sourceSizeBytes' => $this->sourceSizeBytes,
            'createdAt' => Json::date($this->createdAt),
        ];
    }
}
