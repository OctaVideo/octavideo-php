<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * An upload that had started stopped. `$videoId` is the video it was uploading: call `uploadFile()` again to continue
 * it (or `resumeUpload()` with this ID), or cancel it with `abortUpload()`. `getPrevious()` is what stopped it.
 */
final class UploadException extends \RuntimeException implements OctaVideoException
{
    public function __construct(public readonly string $videoId, \Throwable $previous)
    {
        parent::__construct(
            "The upload of video {$videoId} stopped: {$previous->getMessage()} "
                . 'Resume it with resumeUpload(), or cancel it with abortUpload().',
            0,
            $previous,
        );
    }
}
