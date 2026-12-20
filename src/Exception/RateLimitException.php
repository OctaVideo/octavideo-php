<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * 429: too many requests, after the retries.
 */
final class RateLimitException extends ApiException
{
}
