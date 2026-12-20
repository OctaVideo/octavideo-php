<?php

declare(strict_types=1);

namespace OctaVideo\Exception;

/**
 * Storage refused a part's PUT, after the retries. `$errorCode` is storage's own (`AccessDenied`, `NoSuchUpload`, …),
 * or an empty string when its answer had none. The part's address is never in the message: it holds a signature.
 */
final class StorageException extends \RuntimeException implements OctaVideoException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly int $partNumber,
    ) {
        parent::__construct(
            "Storage refused part {$partNumber}: HTTP {$status}" . ($errorCode !== '' ? " {$errorCode}" : '') . '.',
        );
    }
}
