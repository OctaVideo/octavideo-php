<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * 404: e.g. `video_not_found`, a video that isn't in this library.
 */
final class NotFoundException extends ApiException
{
}
