<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * 400: the request was refused (`validation_failed`, `bad_body`, `ip_binding_unavailable`, …).
 */
final class BadRequestException extends ApiException
{
}
