<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * 5xx: a problem on OctaVideo's side, after the retries for 502, 503 and 504.
 */
final class InternalServerException extends ApiException
{
}
