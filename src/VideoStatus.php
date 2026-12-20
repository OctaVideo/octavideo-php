<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * Where a video is: uploading, waiting for the encoder, encoding, playable, or failed. A video's `$status` is one of
 * these strings.
 */
final class VideoStatus
{
    public const UPLOADING = 'UPLOADING';
    public const QUEUED = 'QUEUED';
    public const PROCESSING = 'PROCESSING';
    public const READY = 'READY';
    public const FAILED = 'FAILED';

    /** Handed off to the encoder: its upload is complete. */
    public static function isHandedOff(string $status): bool
    {
        return $status === self::QUEUED || $status === self::PROCESSING || $status === self::READY;
    }

    private function __construct()
    {
    }
}
