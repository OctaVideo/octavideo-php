<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

use OctaVideo\CompletedPart;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Upload;
use OctaVideo\UploadProgress;

/**
 * What an upload still has to send.
 *
 * @internal
 */
final class UploadPlan
{
    /**
     * @param list<CompletedPart> $done    Parts storage already has.
     * @param list<int>           $missing Part numbers still to send.
     */
    public function __construct(
        public readonly string $videoId,
        public readonly int $size,
        public readonly int $partSizeBytes,
        public readonly int $partCount,
        public readonly array $done,
        public readonly int $doneBytes,
        public readonly array $missing,
    ) {
    }

    /** The plan for an upload storage has nothing of yet. */
    public static function fresh(Upload $upload, int $size): self
    {
        return new self(
            $upload->id,
            $size,
            $upload->partSizeBytes,
            $upload->partCount,
            [],
            0,
            $upload->partCount > 0 ? range(1, $upload->partCount) : [],
        );
    }

    /** The plan to finish an upload from what storage already has. */
    public static function resume(UploadProgress $progress, int $size): self
    {
        if ($size !== $progress->declaredSizeBytes) {
            throw new InvalidArgumentException(
                "The file is {$size} bytes, but the upload of video {$progress->videoId} declared "
                    . "{$progress->declaredSizeBytes}: resume it with the same file.",
            );
        }
        $done = [];
        $doneBytes = 0;
        foreach ($progress->parts as $part) {
            $done[] = new CompletedPart($part->partNumber, $part->etag);
            $doneBytes += $part->sizeBytes;
        }
        return new self(
            $progress->videoId,
            $size,
            $progress->partSizeBytes,
            $progress->partCount,
            $done,
            $doneBytes,
            $progress->missingParts,
        );
    }

    /**
     * Whether the parts storage has are this file's: a part's ETag is the MD5 of its bytes. False when it has none yet
     * (there's nothing to win), or when any differs: another file with the same title and size.
     */
    public function matches(Source $source): bool
    {
        foreach ($this->done as $part) {
            $md5 = strtolower(str_replace('"', '', $part->etag));
            if ($source->md5($this->offsetOf($part->partNumber), $this->lengthOf($part->partNumber)) !== $md5) {
                return false;
            }
        }
        return $this->done !== [];
    }

    public function offsetOf(int $part): int
    {
        return ($part - 1) * $this->partSizeBytes;
    }

    public function lengthOf(int $part): int
    {
        return max(0, min($this->partSizeBytes, $this->size - $this->offsetOf($part)));
    }
}
