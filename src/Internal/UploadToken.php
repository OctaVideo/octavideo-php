<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * handleUpload's name for an upload, which the page keeps: `<video ID>.<signature>`. It works only for the user who
 * started the upload. Every OctaVideo SDK makes the same one (fixtures/upload-token.json).
 *
 * The key comes in as a Secret, and leaves it only for hash_hmac(): no stack trace shows it.
 *
 * @internal
 */
final class UploadToken
{
    // \z, not $: that one matches before a line break at the end too.
    private const SHAPE = '/^([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\.[A-Za-z0-9_-]{43}\z/';

    public static function sign(Secret $apiKey, string $libraryId, string $videoId, string $user): string
    {
        // The user last: it's the only one of the three that may hold a line break.
        $signature = hash_hmac('sha256', "octavideo:upload\n{$libraryId}\n{$videoId}\n{$user}", $apiKey->value(), true);
        return $videoId . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /** The video's ID when `$upload` was signed with this key, for this library and user; else null. */
    public static function videoId(Secret $apiKey, string $libraryId, mixed $upload, string $user): ?string
    {
        if (!is_string($upload) || preg_match(self::SHAPE, $upload, $match) !== 1) {
            return null;
        }
        return hash_equals(self::sign($apiKey, $libraryId, $match[1], $user), $upload) ? $match[1] : null;
    }

    private function __construct()
    {
    }
}
