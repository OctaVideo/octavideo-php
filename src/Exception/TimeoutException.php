<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * No answer within the timeout, after the retries.
 */
final class TimeoutException extends ConnectionException
{
}
