<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

use OctaVideo\CompletedPart;
use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\BadRequestException;
use OctaVideo\Exception\ConflictException;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\FieldError;
use OctaVideo\OctaVideo;
use OctaVideo\PartUrl;
use OctaVideo\UploadedPart;
use OctaVideo\UploadStart;
use OctaVideo\Video;
use OctaVideo\VideoStatus;

/**
 * The server's half of @octavideo/uploader's createUploader: one route on your server answers every step of an upload
 * from a page. Nothing is stored here. The page keeps a signed name for its upload (UploadToken).
 *
 * @internal
 *
 * @phpstan-type UploadAnswer array{
 *     videoId?: string,
 *     status?: string,
 *     declaredSizeBytes?: int,
 *     partSizeBytes?: int,
 *     partCount?: int,
 *     partUrls?: list<array{partNumber: int, url: string}>,
 *     uploadedParts?: list<array{partNumber: int, etag: string, sizeBytes: int}>,
 *     upload?: string,
 *     ok?: true,
 *     error?: array{code: string, message: string},
 * }
 */
final class UploadHandler
{
    // The API's refusals the page has to know about. Any other error is yours (a wrong key, a collection that isn't
    // there) or passes (the API restarting): it's thrown.
    private const REFUSALS = [
        'validation_failed',
        'video_not_found',
        'upload_closed',
        'upload_incomplete',
        'invalid_parts',
        'file_too_large',
    ];
    private const MAX_SIZE = 9_007_199_254_740_991; // 2^53 - 1: a page's numbers are exact up to here

    public function __construct(private readonly OctaVideo $octa, private readonly Secret $apiKey)
    {
    }

    /**
     * @param (callable(Video): mixed)|null $onUploaded
     * @return UploadAnswer
     */
    public function answer(
        mixed $request,
        mixed $userId,
        ?string $title,
        ?string $description,
        ?string $collectionId,
        ?int $maxSizeBytes,
        ?callable $onUploaded,
    ): array {
        $user = self::user($userId);
        $body = self::body($request);
        if ($body === null) {
            return self::refuse(
                'invalid_request',
                "The request has no JSON body. Give handleUpload the body as it came, file_get_contents('php://input'), or decoded.",
            );
        }

        try {
            $action = $body['action'] ?? null;
            $answer = match ($action) {
                'ping' => ['ok' => true], // the page asks whether your server can be reached
                'start' => $this->start($body, $user, $title, $description, $collectionId, $maxSizeBytes),
                default => $this->goOn($action, $body['upload'] ?? null, $user),
            };
        } catch (ApiException $e) {
            // Your server gave these, not the page: thrown, so that you find it in your log.
            $yours = array_keys(array_filter(['title' => $title !== null, 'description' => $description !== null, 'collection_id' => true]));
            if (!in_array($e->errorCode, self::REFUSALS, true) || array_intersect(array_column($e->fields, 'field'), $yours) !== []) {
                throw $e;
            }
            $reasons = implode(' ', array_map(static fn (FieldError $f): string => "{$f->field}: {$f->message}", $e->fields));
            return self::refuse($e->errorCode, $reasons !== '' ? $reasons : substr($e->getMessage(), strlen("{$e->status} {$e->errorCode}: ")));
        }
        if (!$answer instanceof Video) {
            return $answer;
        }
        // Complete. Outside the try: whatever onUploaded throws is yours, the API's refusals of its own calls included.
        if ($onUploaded !== null) {
            $onUploaded($answer);
        }
        return ['videoId' => $answer->id, 'status' => $answer->status];
    }

    /**
     * @param array<mixed> $body
     * @return UploadAnswer
     */
    private function start(array $body, string $user, ?string $title, ?string $description, ?string $collectionId, ?int $maxSizeBytes): array
    {
        $sizeBytes = self::size($body['sizeBytes'] ?? null);
        if ($sizeBytes === null) {
            return self::refuse('invalid_request', "start needs the file's size, in bytes.");
        }
        if ($maxSizeBytes !== null && $sizeBytes > $maxSizeBytes) {
            return self::refuse('file_too_large', "The file is larger than {$maxSizeBytes} bytes.");
        }
        $started = $this->octa->startUpload(
            $title ?? self::text($body['title'] ?? null) ?? 'Untitled',
            $sizeBytes,
            $description ?? self::text($body['description'] ?? null),
            $collectionId,
        );
        return self::started($started, UploadToken::sign($this->apiKey, $this->octa->libraryId, $started->videoId, $user));
    }

    /**
     * An action on an upload that exists. The video, once it's complete; else the page's answer.
     *
     * @return UploadAnswer|Video
     */
    private function goOn(mixed $action, mixed $upload, string $user): array|Video
    {
        $videoId = UploadToken::videoId($this->apiKey, $this->octa->libraryId, $upload, $user);
        if ($videoId === null || !is_string($upload)) {
            return self::refuse('invalid_upload', "This isn't an upload this user started.");
        }
        if ($action === 'cancel') {
            $this->octa->abortUpload($videoId);
            return ['ok' => true];
        }
        return match ($action) {
            'continue' => self::started($this->orFinish($videoId, fn () => $this->octa->continueUpload($videoId)), $upload),
            'complete' => $this->complete($videoId),
            default => self::refuse('invalid_request', 'Unknown action.'),
        };
    }

    /** @return UploadAnswer|Video */
    private function complete(string $videoId): array|Video
    {
        $progress = $this->orFinish($videoId, fn () => $this->octa->getUploadProgress($videoId));
        if (VideoStatus::isHandedOff($progress->status)) {
            return $this->octa->getVideo($videoId);
        }
        // Storage's own list, not the page's word: every part there, and the whole size.
        if ($progress->missingParts !== [] || $progress->uploadedBytes !== $progress->declaredSizeBytes) {
            return self::refuse('upload_incomplete', "Storage doesn't have the whole file yet.");
        }
        return $this->octa->completeUpload($videoId, $progress->parts);
    }

    /**
     * $ask, and once more when it says upload_closed though the upload is whole: an earlier complete can stop after
     * storage has put the file together and before the API notes it (a restart, say). Completing again is safe, and
     * finishes it.
     *
     * @template T
     * @param callable(): T $ask
     * @return T
     */
    private function orFinish(string $videoId, callable $ask): mixed
    {
        try {
            return $ask();
        } catch (ConflictException $closed) {
            if ($closed->errorCode !== 'upload_closed') {
                throw $closed;
            }
        }
        $video = $this->octa->getVideo($videoId);
        if ($video->status === VideoStatus::UPLOADING) {
            // Storage has closed this upload, so the ETags are no longer compared: the API looks at the file itself.
            $parts = array_map(static fn (int $n): CompletedPart => new CompletedPart($n, '"closed"'), range(1, $video->partCount ?? 1));
            try {
                $this->octa->completeUpload($videoId, $parts);
            } catch (BadRequestException $e) {
                throw $e->errorCode === 'upload_incomplete' ? $closed : $e; // no file: storage has dropped the parts
            }
        } elseif (!VideoStatus::isHandedOff($video->status)) {
            throw $closed; // cancelled
        }
        return $ask();
    }

    /** @return UploadAnswer Arrays all the way down: any JSON writer gives the page the same answer. */
    private static function started(UploadStart $start, string $upload): array
    {
        return [
            'videoId' => $start->videoId,
            'status' => $start->status,
            'declaredSizeBytes' => $start->declaredSizeBytes,
            'partSizeBytes' => $start->partSizeBytes,
            'partCount' => $start->partCount,
            'partUrls' => array_map(static fn (PartUrl $p): array => ['partNumber' => $p->partNumber, 'url' => $p->url], $start->partUrls),
            'uploadedParts' => array_map(
                static fn (UploadedPart $p): array => ['partNumber' => $p->partNumber, 'etag' => $p->etag, 'sizeBytes' => $p->sizeBytes],
                $start->uploadedParts,
            ),
            'upload' => $upload,
        ];
    }

    /** @return array{error: array{code: string, message: string}} */
    private static function refuse(string $code, string $message): array
    {
        return ['error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * The user's ID as text. Refused when nobody is signed in, which WordPress and others call user 0: every visitor
     * would be the same user.
     */
    private static function user(mixed $userId): string
    {
        if (is_int($userId) && $userId !== 0) {
            return (string) $userId;
        }
        // Blank: no character but spaces, of any language, as the other SDKs see them.
        if (!is_string($userId) || $userId === '0' || preg_match('/[^\x09-\x0D\p{Z}\x{FEFF}]/u', $userId) === 0) {
            throw new InvalidArgumentException(
                'handleUpload needs userId: your own ID for the signed-in user, a string or a whole number.',
            );
        }
        return $userId;
    }

    /** @return array<mixed>|null The request's fields: from its JSON text, or decoded already. */
    private static function body(mixed $request): ?array
    {
        $body = is_string($request) ? Errors::decode($request) : $request;
        if ($body instanceof \stdClass) {
            $body = get_object_vars($body);
        }
        return is_array($body) ? $body : null;
    }

    private static function size(mixed $value): ?int
    {
        if (is_float($value) && floor($value) === $value && $value >= 1 && $value <= self::MAX_SIZE) {
            $value = (int) $value; // 64.0 is a whole number in JSON too
        }
        return is_int($value) && $value >= 1 && $value <= self::MAX_SIZE ? $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
