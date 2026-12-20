<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

use OctaVideo\FieldError;

/**
 * The API answered with an error. `$errorCode` is the API's own (`invalid_api_key`, `video_not_found`,
 * `video_not_ready`, `validation_failed`, …): check it rather than the message. An answer that isn't the API's JSON
 * (a proxy's HTML page, say) has the code `unexpected_response`.
 *
 * Each HTTP status has its own subclass (`NotFoundException` for 404, …); other statuses are an `ApiException`.
 * `getCode()` is the HTTP status too.
 */
class ApiException extends \RuntimeException implements OctaVideoException
{
    /**
     * @param int               $status    The HTTP status.
     * @param string            $errorCode The API's code, e.g. `video_not_found`.
     * @param list<FieldError>  $fields    The fields the API refused, for `validation_failed`; empty otherwise.
     * @param mixed             $body      The answer's body: decoded JSON, or the start of its text.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        public readonly mixed $body = null,
    ) {
        parent::__construct("{$status} {$errorCode}: {$message}", $status);
    }
}
