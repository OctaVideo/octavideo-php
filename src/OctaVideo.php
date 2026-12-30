<?php

declare(strict_types=1);

namespace OctaVideo;

use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\ConnectionException;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Exception\OctaVideoException;
use OctaVideo\Exception\TimeoutException;
use OctaVideo\Exception\UploadException;
use OctaVideo\Internal\Duration;
use OctaVideo\Internal\Errors;
use OctaVideo\Internal\Reader;
use OctaVideo\Internal\Retry;
use OctaVideo\Internal\Runtime;
use OctaVideo\Internal\Secret;
use OctaVideo\Internal\Source;
use OctaVideo\Internal\Text;
use OctaVideo\Internal\TransportFailure;
use OctaVideo\Internal\UploadEngine;
use OctaVideo\Internal\UploadHandler;
use OctaVideo\Internal\UploadPlan;

/**
 * OctaVideo's API, with your library's key: playback OTPs, the library's videos, and uploads.
 *
 * ```php
 * $octa = new OctaVideo(libraryId: (string) getenv('OCTAVIDEO_LIBRARY_ID'), apiKey: (string) getenv('OCTAVIDEO_API_KEY'));
 * $otp = $octa->createOtp(videoId: $videoId, watermark: $viewer->email);
 * $src = $octa->embedUrl($otp); // the player iframe's src
 * ```
 *
 * The key stays on your server: never send it to a browser. Every exception is an `Exception\OctaVideoException`.
 *
 * @phpstan-import-type UploadAnswer from UploadHandler
 */
final class OctaVideo
{
    /** This SDK's version, sent in the User-Agent. */
    public const VERSION = '0.4.0';
    public const DEFAULT_API_URL = 'https://api.octavideo.tech';
    public const DEFAULT_PLAYER_URL = 'https://player.octavideo.tech';

    private const DEFAULT_TIMEOUT = 10.0;
    private const MAX_TIMEOUT = 2_147_483.647; // cURL's *_MS options are a C long: 32 bits on some systems
    private const DEFAULT_MAX_RETRIES = 2;
    // Complete assembles the parts in storage before it answers: give it at least this long.
    private const MIN_COMPLETE_TIMEOUT = 60.0;
    private const MAX_PART_URLS = 100; // per getPartUrls call: the API's limit
    // Unfinished uploads with the same title and size that uploadFile compares with the file, newest first.
    private const MAX_ALIKE = 5;
    private const HEADER_SAFE = '/^[\x21-\x7e]+$/D'; // printable ASCII, no spaces: what a Bearer token can hold
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /** The library's ID. */
    public readonly string $libraryId;
    /** The API's address, without a trailing slash. */
    public readonly string $apiUrl;
    /** Where `embedUrl()` points, without a trailing slash. */
    public readonly string $playerUrl;
    /** How long each attempt of an API call may take, answer included, in seconds. */
    public readonly float $timeout;
    /** How many times a call is retried after a network failure, a timeout, or a 429, 502, 503 or 504. */
    public readonly int $maxRetries;

    private readonly Secret $apiKey;
    private readonly Runtime $runtime;

    /**
     * @param string  $libraryId  The library's ID, from the console's **API & embeds** page.
     * @param string  $apiKey     The library's API key (`ovk_…`). Keep it on your server, in the environment or a
     *                            secret store: never in a page, an app or your repository.
     * @param string  $apiUrl     Default `https://api.octavideo.tech`. Plain `http` only for localhost (a local stack).
     * @param string  $playerUrl  Where `embedUrl()` points. Default `https://player.octavideo.tech`.
     * @param float   $timeout    Seconds each attempt may take, answer included. Default 10.
     * @param int     $maxRetries Retries after a network failure, a timeout, or a 429, 502, 503 or 504. Default 2.
     * @param Runtime|null $runtime For the SDK's own tests: leave it out.
     */
    public function __construct(
        string $libraryId,
        #[\SensitiveParameter] string $apiKey,
        string $apiUrl = self::DEFAULT_API_URL,
        string $playerUrl = self::DEFAULT_PLAYER_URL,
        float $timeout = self::DEFAULT_TIMEOUT,
        int $maxRetries = self::DEFAULT_MAX_RETRIES,
        ?Runtime $runtime = null,
    ) {
        // First, before anything can throw: the key leaves the argument, so no stack trace shows it. PHP 8.2 and later
        // hide it anyway (#[\SensitiveParameter]); 8.1 shows an argument's value as it is when the exception is made.
        $key = trim($apiKey);
        $apiKey = '';
        $libraryId = trim($libraryId);
        if ($libraryId === '') {
            throw new InvalidArgumentException('libraryId is required.');
        }
        if (self::isDotSegment($libraryId)) {
            throw new InvalidArgumentException('libraryId must be a library ID.');
        }
        if ($key === '') {
            throw new InvalidArgumentException('apiKey is required.');
        }
        if (preg_match(self::HEADER_SAFE, $key) !== 1) {
            // Never echo the key: this message ends up in logs.
            throw new InvalidArgumentException(
                'apiKey has a character a key never has (a line break, a space or a non-ASCII character). '
                    . 'Check how it was loaded, e.g. quotes in your .env file.',
            );
        }
        if (!is_finite($timeout) || $timeout <= 0 || $timeout > self::MAX_TIMEOUT) {
            throw new InvalidArgumentException(
                'timeout must be a number of seconds, above 0 and at most ' . Duration::text(self::MAX_TIMEOUT) . '.',
            );
        }
        if ($maxRetries < 0) {
            throw new InvalidArgumentException('maxRetries must be a whole number, 0 or more.');
        }

        $this->libraryId = $libraryId;
        $this->apiKey = new Secret($key);
        $this->apiUrl = self::baseUrl($apiUrl, 'apiUrl', true);
        $this->playerUrl = self::baseUrl($playerUrl, 'playerUrl', false);
        $this->timeout = $timeout;
        $this->maxRetries = $maxRetries;
        $this->runtime = $runtime ?? new Runtime();
    }

    /**
     * Creates a playback OTP for one viewer: `POST /v1/{libraryId}/otp`. Make a new one each time you serve the
     * page, and don't cache the page with it.
     *
     * @param string      $videoId   The video to play. It must be in this library, and READY.
     * @param int|null    $ttl       How long the OTP is valid, in seconds: 30 to 3600 (the API refuses others).
     *                               Null or 0: the API's default, 300. The OTP can be reused until it expires.
     * @param string|null $ip        Binds playback to one viewer IP. **Not available yet:** the API answers 400
     *                               `ip_binding_unavailable`.
     * @param string|null $watermark Text drawn over the video for this viewer, up to 255 characters.
     * @param string|int|null $userId     Your own ID for the viewer, up to 255 characters: the same one in every OTP
     *                                    you make for them. OctaVideo stores only its hash. Needed with `$maxScreens`.
     *                                    Leave it out for a visitor who isn't signed in: 0 is refused.
     * @param int|null        $maxScreens How many screens this `$userId` can watch on at once, across the library: 1
     *                                    to 10 (the API refuses others). Null: no limit. Past it the newest screens
     *                                    play, and the oldest stops within about a minute.
     */
    public function createOtp(
        string $videoId,
        ?int $ttl = null,
        ?string $ip = null,
        ?string $watermark = null,
        string|int|null $userId = null,
        ?int $maxScreens = null,
    ): PlaybackOtp {
        $body = ['video_id' => $videoId];
        if ($ttl !== null) {
            $body['ttl'] = $ttl;
        }
        if ($ip !== null) {
            $body['ip'] = $ip;
        }
        if ($watermark !== null) {
            $body['watermark'] = $watermark;
        }
        if ($userId !== null) {
            // 0 is what many systems call a signed-out visitor (and what PHP makes of false): all of them would be
            // one viewer, and share its screens.
            if ((string) $userId === '0') {
                throw new InvalidArgumentException(
                    "userId must be your own ID for the signed-in viewer, not 0. Leave it out for a visitor who isn't signed in.",
                );
            }
            $body['user_id'] = (string) $userId; // the API takes text only
        }
        if ($maxScreens !== null) {
            $body['max_screens'] = $maxScreens;
        }
        [$status, $answer] = $this->request('POST', "/v1/{$this->lib()}/otp", body: $body);
        return Reader::otp($status, $answer['data'] ?? null);
    }

    /**
     * The player's address for a viewer: the `src` of the embed iframe. Pass a PlaybackOtp, or a video ID and an OTP.
     * Put it in your page HTML-escaped (`htmlspecialchars`).
     */
    public function embedUrl(PlaybackOtp|string $otpOrVideoId, ?string $otp = null): string
    {
        [$videoId, $code] = $otpOrVideoId instanceof PlaybackOtp
            ? [$otpOrVideoId->videoId, $otpOrVideoId->otp]
            : [$otpOrVideoId, $otp];
        if ($videoId === '' || $code === null || $code === '') {
            throw new InvalidArgumentException('embedUrl needs a video ID and an OTP.');
        }
        return "{$this->playerUrl}/embed/" . rawurlencode($videoId) . '?otp=' . rawurlencode($code);
    }

    /**
     * The library's videos, a page at a time: `GET /v1/{libraryId}/videos`.
     *
     * @param int|null          $page         From 1. Default 1.
     * @param int|null          $perPage      1 to 100. Default 20.
     * @param string|null       $status       One of the `VideoStatus` constants.
     * @param string|null       $q            Searches the titles.
     * @param list<string>|null $ids          Only these videos, up to 100.
     * @param string|null       $cursor       The last page's `nextCursor`: replaces `page`.
     * @param string|null       $collectionId Only the videos in this collection, or `'none'` for those in none.
     */
    public function listVideos(
        ?int $page = null,
        ?int $perPage = null,
        ?string $status = null,
        ?string $q = null,
        ?array $ids = null,
        ?string $cursor = null,
        ?string $collectionId = null,
    ): VideoList {
        $query = [];
        if ($page !== null) {
            $query[] = ['page', (string) $page];
        }
        if ($perPage !== null) {
            $query[] = ['per_page', (string) $perPage];
        }
        if ($status !== null) {
            $query[] = ['status', $status];
        }
        if ($q !== null) {
            $query[] = ['q', $q];
        }
        foreach ($ids ?? [] as $id) {
            if (!is_string($id)) {
                throw new InvalidArgumentException('ids must be a list of video IDs (strings).');
            }
            $query[] = ['ids', $id]; // one parameter per ID: ids=a&ids=b
        }
        if ($cursor !== null) {
            $query[] = ['cursor', $cursor];
        }
        if ($collectionId !== null) {
            $query[] = ['collection_id', $collectionId];
        }
        [$status, $answer] = $this->request('GET', "/v1/{$this->lib()}/videos", $query);
        return Reader::videoList($status, $answer['data'] ?? null, $answer['meta'] ?? null);
    }

    /**
     * One video, with its renditions: `GET /v1/{libraryId}/videos/{videoId}`. Poll it after an upload until it's
     * READY or FAILED.
     */
    public function getVideo(string $videoId): VideoDetails
    {
        [$status, $answer] = $this->request('GET', "/v1/{$this->lib()}/videos/" . self::videoPath($videoId));
        return Reader::videoDetails($status, $answer['data'] ?? null);
    }

    /**
     * Starts an upload: `POST /v1/{libraryId}/videos`. The answer says how to split the file. Each call creates a
     * video, so it's retried only after a 429: after a timeout or a lost connection the video may exist already (look
     * for it with `listVideos(status: VideoStatus::UPLOADING)`).
     *
     * @param string      $title       1 to 255 characters.
     * @param int         $sizeBytes   The file's exact size, in bytes: at most 5 GB.
     * @param string|null $description Up to 5000 characters.
     * @param string|null $collectionId A collection of this library to put the video in.
     */
    public function createUpload(string $title, int $sizeBytes, ?string $description = null, ?string $collectionId = null): Upload
    {
        $body = ['title' => $title, 'size_bytes' => $sizeBytes];
        if ($description !== null) {
            $body['description'] = $description;
        }
        if ($collectionId !== null) {
            $body['collection_id'] = $collectionId;
        }
        [$status, $answer] = $this->request('POST', "/v1/{$this->lib()}/videos", body: $body, rateLimitOnly: true);
        return Reader::upload($status, $answer['data'] ?? null);
    }

    /**
     * Addresses to PUT parts `$from` to `$to` (at most 100 at once): `GET …/upload/parts`. Each works for one hour,
     * and goes to storage, not to the API: send the part's bytes as the body, nothing else. Don't log them: anyone
     * who has one can write that part.
     *
     * @return list<PartUrl>
     */
    public function getPartUrls(string $videoId, int $from, int $to): array
    {
        return $this->partUrls($videoId, $from, $to, null);
    }

    /**
     * getPartUrls(), waiting out its retries with `$sleep` when given.
     *
     * @param (\Closure(float): void)|null $sleep
     * @return list<PartUrl>
     */
    private function partUrls(string $videoId, int $from, int $to, ?\Closure $sleep): array
    {
        [$status, $answer] = $this->request(
            'GET',
            $this->uploadPath($videoId) . '/parts',
            [['from', (string) $from], ['to', (string) $to]],
            secretAnswer: true,
            sleep: $sleep,
        );
        try {
            return Reader::partUrls($status, $answer['data'] ?? null);
        } catch (ApiException $e) {
            // A fresh exception, made here: the first one's trace holds the answer, signed addresses and all, among
            // its frames' arguments.
            throw new ApiException(
                $e->status,
                $e->errorCode,
                substr($e->getMessage(), strlen("{$e->status} {$e->errorCode}: ")),
            );
        }
    }

    /** What storage has of an upload so far, and which parts are missing: `GET …/upload`. */
    public function getUploadProgress(string $videoId): UploadProgress
    {
        [$status, $answer] = $this->request('GET', $this->uploadPath($videoId));
        return Reader::uploadProgress($status, $answer['data'] ?? null);
    }

    /**
     * Completes an upload with every part's ETag: `POST …/upload/complete`. The video is then QUEUED for encoding.
     * Safe to repeat: a second call gets the same answer.
     *
     * @param list<CompletedPart|array<string, mixed>> $parts CompletedPart objects, or arrays as a page posts them:
     *                                                        `['partNumber' => 1, 'etag' => '"…"']`.
     */
    public function completeUpload(string $videoId, array $parts): Video
    {
        $body = [];
        foreach ($parts as $part) {
            if ($part instanceof CompletedPart) {
                $body[] = ['part_number' => $part->partNumber, 'etag' => $part->etag];
            } elseif (is_array($part)) {
                // As they came: the API checks them.
                $body[] = array_filter(
                    ['part_number' => $part['partNumber'] ?? $part['part_number'] ?? null, 'etag' => $part['etag'] ?? null],
                    static fn (mixed $value): bool => $value !== null,
                );
            } else {
                throw new InvalidArgumentException("parts must be a list of CompletedPart, or of ['partNumber' => …, 'etag' => …].");
            }
        }
        [$status, $answer] = $this->request(
            'POST',
            $this->uploadPath($videoId) . '/complete',
            body: ['parts' => $body],
            timeout: max($this->timeout, self::MIN_COMPLETE_TIMEOUT),
        );
        return Reader::videoOf($status, $answer['data'] ?? null);
    }

    /**
     * Cancels an upload: `DELETE …/upload`. Storage drops its parts, and the video is FAILED (`CANCELLED`). Safe to
     * repeat. An upload that is already complete can't be cancelled: 409 `upload_closed`.
     */
    public function abortUpload(string $videoId): void
    {
        $this->request('DELETE', $this->uploadPath($videoId));
    }

    /**
     * Starts an upload that a browser (or an app) sends: creates it (`createUpload()`), then gets a signed address
     * for every part (`getPartUrls()`, 100 at a time). Answer your page with the result as it is
     * (`json_encode($start)`): @octavideo/uploader sends the parts, and calls your route again (`continueUpload()`)
     * when the addresses near their hour.
     *
     * Each call creates a video, so it's retried only after a 429. Once the video exists, it's returned even if some
     * addresses can't be fetched (the API failing after the create): those are left out, and the uploader asks for
     * them with `continueUpload()` before it sends their parts. That way the page always learns the video's ID.
     */
    public function startUpload(string $title, int $sizeBytes, ?string $description = null, ?string $collectionId = null): UploadStart
    {
        $upload = $this->createUpload($title, $sizeBytes, $description, $collectionId);
        $partUrls = [];
        try {
            foreach ($this->partUrlWindows($upload->id, $upload->partCount > 0 ? range(1, $upload->partCount) : []) as $window) {
                array_push($partUrls, ...$window);
            }
        } catch (OctaVideoException) {
            // The addresses fetched so far go back with the video; continueUpload() gets the rest.
        }
        return new UploadStart(
            $upload->id,
            $upload->status,
            $upload->declaredSizeBytes ?? $sizeBytes,
            $upload->partSizeBytes,
            $upload->partCount,
            $partUrls,
            [],
        );
    }

    /**
     * The same answer as `startUpload()`, for an upload that exists: fresh addresses for the parts storage doesn't
     * have yet, and the parts it has. Call it when the page asks again (its addresses are near their hour), or to
     * resume an upload that stopped. An upload that is already complete comes back with its status and no
     * addresses; a cancelled one is a ConflictException, `upload_closed`.
     */
    public function continueUpload(string $videoId): UploadStart
    {
        $progress = $this->getUploadProgress($videoId);
        $partUrls = [];
        $missing = $progress->status === VideoStatus::UPLOADING ? $progress->missingParts : [];
        foreach ($this->partUrlWindows($progress->videoId, $missing) as $window) {
            array_push($partUrls, ...$window);
        }
        return new UploadStart(
            $progress->videoId,
            $progress->status,
            $progress->declaredSizeBytes,
            $progress->partSizeBytes,
            $progress->partCount,
            $partUrls,
            $progress->parts,
        );
    }

    /**
     * Answers @octavideo/uploader's `createUploader`: the one route your server needs for uploads from a page. Check
     * first that the signed-in user may upload here, then answer the page with the result as it is, as JSON:
     *
     * ```php
     * echo json_encode($octa->handleUpload(
     *     file_get_contents('php://input'),
     *     userId: $user->id,
     *     onUploaded: fn (Video $video) => save($lesson, $video->id),
     * ));
     * ```
     *
     * The file never passes through your server, and there's nothing to store for the upload: the page keeps its name,
     * signed with your API key for this user. A refusal comes back as `['error' => ['code' => …, 'message' => …]]` for
     * the page. An error of yours or a passing one (a wrong key, the API restarting) is thrown. Don't log the answer:
     * it holds the parts' signed addresses.
     *
     * @param mixed           $request      The request's JSON body: its text, or decoded (an array or a stdClass).
     * @param string|int      $userId       Your own ID for the signed-in user, from your session, never from the page.
     *                                      An upload can be continued, completed or cancelled only by the user who
     *                                      started it.
     * @param string|null     $title        The video's title, 1 to 255 characters. Default: the one the page sends.
     * @param string|null     $description  Up to 5000 characters. Default: the one the page sends, if any.
     * @param string|null     $collectionId A collection of this library to put the video in.
     * @param int|null        $maxSizeBytes Refuses a larger file, before anything is sent. The API's own limit is 5 GB.
     * @param (callable(Video): mixed)|null $onUploaded Called once OctaVideo has the whole file, before the page is
     *                                      told: save `$video->id` here. If it throws, so does handleUpload, and the
     *                                      page asks again: it can be called more than once for the same video.
     * @return array<string, mixed>
     * @phpstan-return UploadAnswer
     */
    public function handleUpload(
        mixed $request,
        mixed $userId, // checked by UploadHandler: PHP would turn a false (nobody signed in) into the user "0"
        ?string $title = null,
        ?string $description = null,
        ?string $collectionId = null,
        ?int $maxSizeBytes = null,
        ?callable $onUploaded = null,
    ): array {
        return (new UploadHandler($this, $this->apiKey))
            ->answer($request, $userId, $title, $description, $collectionId, $maxSizeBytes, $onUploaded);
    }

    /**
     * Uploads a whole file: a path on disk, or a readable, seekable stream. Starts the upload, sends the parts
     * (several at once, each retried), then completes it, and returns the video, QUEUED for encoding.
     *
     * If it stops, or the process dies, the same call again continues: it looks in the library for an unfinished upload
     * with the same title, description, collection and size, compares the parts storage has with the file (MD5), and
     * sends only the others. Storage keeps an unfinished upload's parts for one day.
     *
     * An upload takes as long as the file needs: run it in a CLI script or a queue worker, not in a web request.
     *
     * @param string|resource                              $file
     * @param string                                       $title        1 to 255 characters.
     * @param int                                          $concurrency  Parts sent at once: 1 to 16. Default 4.
     * @param float                                        $partTimeout  Seconds one part's PUT may take: at most 3240
     *                                                                   (54 minutes; a part's address works for an
     *                                                                   hour). Default 1800. On a slow uplink, lower
     *                                                                   `concurrency`.
     * @param (callable(Upload): mixed)|null               $onCreated    Called once the video exists (a new one, or the
     *                                                                   unfinished one being continued), before any part
     *                                                                   is sent: keep `$upload->id` to resume or cancel
     *                                                                   it later. If it throws, uploadFile throws an
     *                                                                   UploadException with the video's ID.
     * @param (callable(UploadProgressEvent): mixed)|null  $onProgress   Called after each part storage accepted. If it
     *                                                                   throws, the upload stops with an
     *                                                                   UploadException: the parts sent stay.
     *
     * @throws UploadException once the video exists; before, the API's own exception.
     */
    public function uploadFile(
        mixed $file,
        string $title,
        ?string $description = null,
        ?string $collectionId = null,
        int $concurrency = UploadEngine::DEFAULT_CONCURRENCY,
        float $partTimeout = UploadEngine::DEFAULT_PART_TIMEOUT,
        ?callable $onCreated = null,
        ?callable $onProgress = null,
    ): Video {
        UploadEngine::checkSettings($concurrency, $partTimeout);
        $source = Source::open($file);
        try {
            if ($source->size === 0) {
                throw new InvalidArgumentException('The file is empty.');
            }
            $found = $this->unfinished($source, $title, $description, $collectionId);
            if ($found !== null) {
                [$upload, $plan] = $found;
            } else {
                $upload = $this->createUpload($title, $source->size, $description, $collectionId);
                $plan = UploadPlan::fresh($upload, $source->size);
            }
            if ($onCreated !== null) {
                try {
                    $onCreated($upload);
                } catch (\Throwable $e) {
                    throw new UploadException($upload->id, $e); // the video exists: its ID must reach the caller
                }
            }
            return $this->engine()->send($source, $plan, $concurrency, $partTimeout, $onProgress);
        } finally {
            $source->close();
        }
    }

    /**
     * Continues an upload that stopped, with the same file: sends only the parts storage doesn't have, then
     * completes it. An upload that is already complete returns its video; a cancelled one is a ConflictException,
     * `upload_closed`.
     *
     * @param string|resource                              $file
     * @param (callable(UploadProgressEvent): mixed)|null  $onProgress
     */
    public function resumeUpload(
        string $videoId,
        mixed $file,
        int $concurrency = UploadEngine::DEFAULT_CONCURRENCY,
        float $partTimeout = UploadEngine::DEFAULT_PART_TIMEOUT,
        ?callable $onProgress = null,
    ): Video {
        self::videoPath($videoId);
        UploadEngine::checkSettings($concurrency, $partTimeout);
        $source = Source::open($file);
        try {
            $progress = $this->getUploadProgress($videoId);
            if (VideoStatus::isHandedOff($progress->status)) {
                return $this->getVideo($videoId);
            }
            return $this->engine()->send($source, UploadPlan::resume($progress, $source->size), $concurrency, $partTimeout, $onProgress);
        } finally {
            $source->close();
        }
    }

    /**
     * An unfinished upload of this very file, from an earlier call that stopped: the newest one whose parts match, and
     * what's left to send.
     *
     * @return array{Upload, UploadPlan}|null
     */
    private function unfinished(Source $source, string $title, ?string $description, ?string $collectionId): ?array
    {
        if (preg_match('/^.{1,255}\z/su', $title) !== 1) {
            return null; // empty, too long or not UTF-8: createUpload() refuses it, and says why
        }
        $alike = array_filter(
            $this->listVideos(perPage: 100, status: VideoStatus::UPLOADING, q: $title)->videos,
            static fn (VideoListItem $v): bool => $v->title === $title
                && $v->declaredSizeBytes === $source->size
                && ($v->description ?? '') === ($description ?? '')
                && ($v->collectionId ?? '') === strtolower($collectionId ?? ''),
        );
        foreach (array_slice($alike, 0, self::MAX_ALIKE) as $video) {
            try {
                $progress = $this->getUploadProgress($video->id);
            } catch (ApiException $e) {
                // Over: storage has dropped its parts, or someone cancelled it.
                if ($e->errorCode === 'upload_closed' || $e->errorCode === 'video_not_found') {
                    continue;
                }
                throw $e;
            }
            if ($progress->status !== VideoStatus::UPLOADING || $progress->declaredSizeBytes !== $source->size) {
                continue;
            }
            $plan = UploadPlan::resume($progress, $source->size);
            if (!$plan->matches($source)) {
                continue;
            }
            $upload = new Upload(
                $video->id,
                $video->libraryId,
                $video->collectionId,
                $video->title,
                $video->description,
                $video->status,
                $video->declaredSizeBytes,
                $video->sourceSizeBytes,
                $video->createdAt,
                $progress->partSizeBytes,
                $progress->partCount,
            );
            return [$upload, $plan];
        }
        return null;
    }

    /** @return array<string, mixed> What var_dump and print_r show: the settings, never the key. */
    public function __debugInfo(): array
    {
        return [
            'libraryId' => $this->libraryId,
            'apiUrl' => $this->apiUrl,
            'playerUrl' => $this->playerUrl,
            'timeout' => $this->timeout,
            'maxRetries' => $this->maxRetries,
        ];
    }

    /**
     * The addresses of these parts, in as few calls as the API's limit of 100 a call allows: one list a call. A
     * generator, so the addresses gathered so far stay with the caller, never in an argument a stack trace would show.
     *
     * @param list<int> $numbers
     * @return \Generator<int, list<PartUrl>>
     */
    private function partUrlWindows(string $videoId, array $numbers): \Generator
    {
        $wanted = array_values(array_unique($numbers));
        sort($wanted);
        $count = count($wanted);
        for ($i = 0; $i < $count;) {
            $from = $wanted[$i];
            $to = min($from + self::MAX_PART_URLS - 1, $wanted[$count - 1]);
            $window = [];
            while ($i < $count && $wanted[$i] <= $to) {
                $window[$wanted[$i++]] = true;
            }
            $urls = [];
            foreach ($this->getPartUrls($videoId, $from, $to) as $url) {
                if (isset($window[$url->partNumber])) {
                    $urls[] = $url;
                }
            }
            yield $urls;
        }
    }

    private function engine(): UploadEngine
    {
        return new UploadEngine(
            fn (string $videoId, int $from, int $to, \Closure $sleep): array => $this->partUrls($videoId, $from, $to, $sleep),
            fn (string $videoId, array $parts): Video => $this->completeUpload($videoId, $parts),
            fn (string $videoId): Video => $this->getVideo($videoId),
            $this->runtime->putter(),
            $this->runtime->clock,
            $this->maxRetries,
        );
    }

    private function lib(): string
    {
        return rawurlencode($this->libraryId);
    }

    private function uploadPath(string $videoId): string
    {
        return "/v1/{$this->lib()}/videos/" . self::videoPath($videoId) . '/upload';
    }

    /**
     * Sends one API request, with the retries it allows. Returns the status and the decoded answer, which holds
     * `data` (and `meta` for lists); a 204 has none.
     *
     * @param 'GET'|'POST'|'DELETE'       $method
     * @param list<array{string, string}> $query
     * @param array<string, mixed>|null   $body
     * @param bool $rateLimitOnly Retry a 429 only: the call isn't safe to repeat (it creates something).
     * @param bool $secretAnswer  The answer holds signed addresses: an exception about it never carries it.
     * @param (\Closure(float): void)|null $sleep How to wait between attempts. Default: the clock's sleep.
     * @return array{int, array<string, mixed>|null}
     */
    private function request(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        bool $rateLimitOnly = false,
        ?float $timeout = null,
        bool $secretAnswer = false,
        ?\Closure $sleep = null,
    ): array {
        $url = $this->apiUrl . $path;
        if ($query !== []) {
            $url .= '?' . implode('&', array_map(
                static fn (array $pair): string => rawurlencode($pair[0]) . '=' . rawurlencode($pair[1]),
                $query,
            ));
        }
        $json = null;
        if ($body !== null) {
            try {
                $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (\JsonException $e) {
                throw new InvalidArgumentException("The request can't be sent as JSON: {$e->getMessage()} (text must be UTF-8).", 0, $e);
            }
        }
        $timeout ??= $this->timeout;
        $transport = $this->runtime->transport;
        $sleep ??= $this->runtime->clock->sleep(...);

        // One attempt after another, each waiting for the last.
        for ($attempt = 0; ; $attempt++) {
            $answer = $transport->send($method, $url, $this->headers($json !== null), $json, $timeout);
            if ($answer instanceof TransportFailure) {
                if ($rateLimitOnly || $attempt >= $this->maxRetries) {
                    throw $answer->timedOut
                        ? new TimeoutException("No answer from {$this->apiUrl} within " . Duration::text($timeout) . " s ({$answer->detail}).")
                        : new ConnectionException("Couldn't reach {$this->apiUrl} ({$answer->detail}).");
                }
                $sleep(Retry::backoff($attempt));
                continue;
            }
            if ($answer->status >= 200 && $answer->status < 300) {
                if ($answer->status === 204) {
                    return [$answer->status, null];
                }
                $parsed = Errors::decode($answer->body);
                if (!is_array($parsed) || !array_key_exists('data', $parsed)) {
                    throw new ApiException(
                        $answer->status,
                        'unexpected_response',
                        'The answer had no data.',
                        [],
                        $secretAnswer ? null : Text::start($answer->body),
                    );
                }
                /** @var array<string, mixed> $parsed */
                return [$answer->status, $parsed];
            }
            $retryable = $rateLimitOnly ? $answer->status === 429 : in_array($answer->status, Retry::STATUSES, true);
            if (!$retryable || $attempt >= $this->maxRetries) {
                throw Errors::from($answer);
            }
            $sleep(Retry::retryAfter($answer->header('retry-after')) ?? Retry::backoff($attempt));
        }
    }

    /** @return list<string> */
    private function headers(bool $json): array
    {
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->apiKey->value(),
            'User-Agent: octavideo-php/' . self::VERSION,
        ];
        if ($json) {
            $headers[] = 'Content-Type: application/json';
        }
        return $headers;
    }

    /** A video ID for a path: refused when empty, "." or ".." (each would turn the address into another one). */
    private static function videoPath(string $videoId): string
    {
        $id = trim($videoId);
        if ($id === '') {
            throw new InvalidArgumentException('videoId is required.');
        }
        if (self::isDotSegment($id)) {
            throw new InvalidArgumentException('videoId must be a video ID.');
        }
        return rawurlencode($id);
    }

    /** "." and ".." aren't changed by rawurlencode, and a URL resolves them: /videos/../upload is /upload. */
    private static function isDotSegment(string $value): bool
    {
        return $value === '.' || $value === '..';
    }

    /**
     * An absolute http(s) address without a trailing slash, a query, a fragment or a user name. The API's address
     * carries the key, so plain http is allowed only for localhost, 127.0.0.1 or [::1].
     */
    private static function baseUrl(string $value, string $name, bool $carriesKey): string
    {
        // Printable ASCII only: no spaces or line breaks, which would end up in a request line.
        $parts = preg_match('/^[\x21-\x7e]+$/D', $value) === 1 ? parse_url($value) : false;
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new InvalidArgumentException("{$name} must be an absolute address, like https://api.octavideo.tech.");
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            throw new InvalidArgumentException("{$name} must be an http or https address.");
        }
        if ($carriesKey && $scheme === 'http' && !in_array(strtolower($parts['host']), self::LOOPBACK_HOSTS, true)) {
            throw new InvalidArgumentException("{$name} must use https: over plain http the API key would travel unencrypted.");
        }
        if (str_contains($value, '?') || str_contains($value, '#')) {
            throw new InvalidArgumentException("{$name} can't have a query or a fragment.");
        }
        // Refused, not stripped: the address goes into exception messages.
        if (isset($parts['user']) || isset($parts['pass']) || str_contains($value, '@')) {
            throw new InvalidArgumentException("{$name} can't have a user name or a password.");
        }
        return rtrim($value, '/');
    }
}
