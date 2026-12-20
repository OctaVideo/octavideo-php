<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * Something the SDK refuses before it sends anything: a missing library ID, a timeout out of range, a file it can't
 * read, text that isn't valid UTF-8…
 */
final class InvalidArgumentException extends \InvalidArgumentException implements OctaVideoException
{
}
