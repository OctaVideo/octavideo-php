<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\AuthenticationException;
use OctaVideo\Exception\BadRequestException;
use OctaVideo\Exception\ConflictException;
use OctaVideo\Exception\InternalServerException;
use OctaVideo\Exception\NotFoundException;
use OctaVideo\Exception\PermissionDeniedException;
use OctaVideo\Exception\RateLimitException;
use OctaVideo\FieldError;

/**
 * @internal
 */
final class Errors
{
    /** Turns an answer that isn't 2xx into the matching ApiException. */
    public static function from(Answer $answer): ApiException
    {
        $parsed = self::decode($answer->body);
        $error = is_array($parsed) && isset($parsed['error']) && is_array($parsed['error']) ? $parsed['error'] : [];

        $code = isset($error['code']) && is_string($error['code']) ? $error['code'] : 'unexpected_response';
        $statusLine = $answer->reason !== '' ? "HTTP {$answer->status} {$answer->reason}" : "HTTP {$answer->status}";
        $message = isset($error['message']) && is_string($error['message']) ? $error['message'] : $statusLine;
        $fields = [];
        if (isset($error['field']) && is_array($error['field']) && array_is_list($error['field'])) {
            foreach ($error['field'] as $field) {
                if (
                    is_array($field)
                    && is_string($field['field'] ?? null)
                    && is_string($field['code'] ?? null)
                    && is_string($field['message'] ?? null)
                ) {
                    $fields[] = new FieldError($field['field'], $field['code'], $field['message']);
                }
            }
        }
        $body = $parsed ?? Text::start($answer->body);

        return match (true) {
            $answer->status === 400 => new BadRequestException($answer->status, $code, $message, $fields, $body),
            $answer->status === 401 => new AuthenticationException($answer->status, $code, $message, $fields, $body),
            $answer->status === 403 => new PermissionDeniedException($answer->status, $code, $message, $fields, $body),
            $answer->status === 404 => new NotFoundException($answer->status, $code, $message, $fields, $body),
            $answer->status === 409 => new ConflictException($answer->status, $code, $message, $fields, $body),
            $answer->status === 429 => new RateLimitException($answer->status, $code, $message, $fields, $body),
            $answer->status >= 500 => new InternalServerException($answer->status, $code, $message, $fields, $body),
            default => new ApiException($answer->status, $code, $message, $fields, $body),
        };
    }

    /** The decoded JSON, or null when the text isn't JSON. */
    public static function decode(string $text): mixed
    {
        try {
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /** A JSON object, decoded: an array that isn't a non-empty list. */
    public static function isRecord(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    private function __construct()
    {
    }
}
