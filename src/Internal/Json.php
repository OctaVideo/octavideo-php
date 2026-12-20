<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * @internal
 */
final class Json
{
    /** A date as @octavideo/node writes it (JavaScript's toISOString): UTC, milliseconds, `Z`. */
    public static function date(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    private function __construct()
    {
    }
}
