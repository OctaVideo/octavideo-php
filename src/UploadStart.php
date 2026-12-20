<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * What `startUpload()` and `continueUpload()` return: everything a browser (or an app) needs to send an upload's
 * parts straight to storage. Answer your page with it as it is, `json_encode($start)`: @octavideo/uploader's `start`
 * callback reads that JSON.
 */
final class UploadStart implements \JsonSerializable
{
    /**
     * @param list<PartUrl>      $partUrls      A signed address for every part storage doesn't have yet. Each works
     *                                          for one hour.
     * @param list<UploadedPart> $uploadedParts The parts storage already has: none for a new upload.
     */
    public function __construct(
        public readonly string $videoId,
        /**
         * UPLOADING while parts can be sent. From continueUpload(), an upload that is already complete is QUEUED,
         * PROCESSING or READY, with no addresses.
         */
        public readonly string $status,
        /** The file's size, as the upload declared it. */
        public readonly int $declaredSizeBytes,
        /** Every part but the last is exactly this size. */
        public readonly int $partSizeBytes,
        /** Parts are numbered from 1 to partCount. */
        public readonly int $partCount,
        public readonly array $partUrls,
        public readonly array $uploadedParts,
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
            'partUrls' => $this->partUrls,
            'uploadedParts' => $this->uploadedParts,
        ];
    }
}
