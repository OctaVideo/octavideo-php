<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * The request got no answer: the network failed, after the retries.
 */
class ConnectionException extends \RuntimeException implements OctaVideoException
{
}
