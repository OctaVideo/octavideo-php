<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * One field the API refused, from a `validation_failed` answer.
 */
final class FieldError implements \JsonSerializable
{
    public function __construct(
        /** The field as you sent it, e.g. `video_id` or `ttl`. */
        public readonly string $field,
        /** Why, e.g. `required`, `uuid`, `min`, `max`. */
        public readonly string $code,
        public readonly string $message,
    ) {
    }

    /** @return array{field: string, code: string, message: string} */
    public function jsonSerialize(): array
    {
        return ['field' => $this->field, 'code' => $this->code, 'message' => $this->message];
    }
}
