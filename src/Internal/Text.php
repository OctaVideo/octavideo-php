<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * @internal
 */
final class Text
{
    private const LIMIT = 1000;

    /** The start of an answer's text, for an exception's `$body`: at most 1000 bytes, never half a UTF-8 character. */
    public static function start(string $text): string
    {
        if (strlen($text) <= self::LIMIT) {
            return $text;
        }
        // Back off while the first byte left out continues a character (10xxxxxx): at most 3 bytes in UTF-8.
        $end = self::LIMIT;
        while ($end > self::LIMIT - 3 && (ord($text[$end]) & 0xC0) === 0x80) {
            $end--;
        }
        return substr($text, 0, $end);
    }

    private function __construct()
    {
    }
}
