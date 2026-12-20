<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * How far an upload is, after each part storage accepted: what `onProgress` receives.
 */
final class UploadProgressEvent
{
    public function __construct(
        public readonly string $videoId,
        public readonly int $uploadedBytes,
        public readonly int $totalBytes,
        public readonly int $uploadedParts,
        public readonly int $totalParts,
    ) {
    }
}
