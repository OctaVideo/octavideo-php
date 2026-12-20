<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * 409: e.g. `video_not_ready` (a video still uploading or encoding), or `upload_closed`.
 */
final class ConflictException extends ApiException
{
}
