<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * 401: the key is wrong, or the library doesn't exist (`invalid_api_key`), or no key was sent.
 */
final class AuthenticationException extends ApiException
{
}
