<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

use OctaVideo\CompletedPart;
use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\ConnectionException;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Exception\OctaVideoException;
use OctaVideo\Exception\StorageException;
use OctaVideo\Exception\UploadException;
use OctaVideo\PartUrl;
use OctaVideo\UploadProgressEvent;
use OctaVideo\Video;
use OctaVideo\VideoStatus;

/**
 * Sends an upload's missing parts, several at once, each retried, then completes it.
 *
 * @internal
 */
final class UploadEngine
{
    public const DEFAULT_CONCURRENCY = 4;
    public const MAX_CONCURRENCY = 16;
    public const DEFAULT_PART_TIMEOUT = 1800.0;
    // A part's address works for one hour. An address is used only while its age plus the part's timeout stays under
    // 55 minutes, so a PUT always ends within the hour, whenever storage checks the expiry.
    private const URL_LIFE = 3300.0;
    public const MAX_PART_TIMEOUT = self::URL_LIFE - 60.0;
    private const SETTLE = 5.0;
    private const SETTLE_POLL = 0.25;

    /** @var list<PutResult> PUTs that ended while the engine waited on something else, for the loop to see. */
    private array $ended = [];

    /**
     * @param \Closure(string, int, int, \Closure(float): void): list<PartUrl> $getPartUrls Gets parts' addresses; it
     *        waits out its retries with the closure it's given.
     * @param \Closure(string, list<CompletedPart>): Video        $completeUpload
     * @param \Closure(string): Video                             $getVideo
     */
    public function __construct(
        private readonly \Closure $getPartUrls,
        private readonly \Closure $completeUpload,
        private readonly \Closure $getVideo,
        private readonly PartPutter $putter,
        private readonly Clock $clock,
        private readonly int $maxRetries,
    ) {
    }

    /** Checks the upload options once, before anything is sent. */
    public static function checkSettings(int $concurrency, float $partTimeout): void
    {
        if ($concurrency < 1 || $concurrency > self::MAX_CONCURRENCY) {
            throw new InvalidArgumentException('concurrency must be a whole number from 1 to ' . self::MAX_CONCURRENCY . '.');
        }
        if (!is_finite($partTimeout) || $partTimeout <= 0 || $partTimeout > self::MAX_PART_TIMEOUT) {
            throw new InvalidArgumentException(
                'partTimeout must be a number of seconds, above 0 and at most ' . Duration::text(self::MAX_PART_TIMEOUT) . '.',
            );
        }
    }

    /**
     * Sends the missing parts, then completes the upload. Any failure is an UploadException carrying the video's ID.
     *
     * @param (callable(UploadProgressEvent): mixed)|null $onProgress
     */
    public function send(Source $source, UploadPlan $plan, int $concurrency, float $partTimeout, ?callable $onProgress): Video
    {
        self::checkSettings($concurrency, $partTimeout);
        try {
            $parts = $this->sendMissing($source, $plan, $concurrency, $partTimeout, $onProgress);
            return $this->complete($plan->videoId, $parts);
        } catch (\Throwable $e) {
            $video = self::isUploadGone($e) ? $this->completedElsewhere($plan->videoId) : null;
            if ($video !== null) {
                return $video;
            }
            throw $e instanceof UploadException ? $e : new UploadException($plan->videoId, $e);
        }
    }

    /** Storage or the API no longer has the upload: cancelled, dropped, or completed by another run of the same upload. */
    private static function isUploadGone(\Throwable $e): bool
    {
        return ($e instanceof StorageException && $e->errorCode === 'NoSuchUpload')
            || ($e instanceof ApiException && $e->errorCode === 'upload_closed');
    }

    /**
     * The video, if another run completed it. Storage closes the upload a moment before the API notes it: waits up to
     * 5 s.
     */
    private function completedElsewhere(string $videoId): ?Video
    {
        for ($end = $this->clock->now() + self::SETTLE; ; $this->clock->sleep(self::SETTLE_POLL)) {
            try {
                $video = ($this->getVideo)($videoId);
            } catch (OctaVideoException) {
                return null;
            }
            if (VideoStatus::isHandedOff($video->status)) {
                return $video;
            }
            if ($video->status !== VideoStatus::UPLOADING || $this->clock->now() >= $end) {
                return null;
            }
        }
    }

    /**
     * @param (callable(UploadProgressEvent): mixed)|null $onProgress
     * @return list<CompletedPart>
     */
    private function sendMissing(Source $source, UploadPlan $plan, int $concurrency, float $partTimeout, ?callable $onProgress): array
    {
        $window = min(100, max(8, 2 * $concurrency));
        $urls = new PartUrlCache(
            // Its retries wait with pause(), so the parts in flight go on meanwhile.
            fn (int $from, int $to): array => ($this->getPartUrls)($plan->videoId, $from, $to, $this->pause(...)),
            $plan->partCount,
            $window,
            self::URL_LIFE - $partTimeout,
            $this->clock,
        );
        $queue = $plan->missing;
        sort($queue);
        $parts = $plan->done;
        $uploadedBytes = $plan->doneBytes;
        /** @var array<int, array{at: float, attempt: int}> $waiting Parts to try again, not before `at`. */
        $waiting = [];
        /** @var array<int, int> $running Each part in flight, with its attempt. */
        $running = [];
        $this->ended = [];

        try {
            while (true) {
                // Start parts: those whose wait is over first, then new ones while fewer than `concurrency` are in
                // flight or waiting. A part waiting out its backoff keeps its place, so a storage that asks to slow
                // down gets fewer requests.
                while (($next = $this->next($queue, $waiting, $concurrency - count($running) - count($waiting))) !== null) {
                    [$n, $attempt] = $next;
                    try {
                        $url = $urls->get($n);
                    } catch (OctaVideoException $e) {
                        if ($attempt >= $this->maxRetries || !self::isTransient($e)) {
                            throw $e;
                        }
                        $urls->forget($n);
                        $waiting[$n] = ['at' => $this->clock->now() + Retry::backoff($attempt), 'attempt' => $attempt + 1];
                        continue;
                    }
                    $this->putter->start($n, $url, $source, $plan->offsetOf($n), $plan->lengthOf($n), $partTimeout);
                    $running[$n] = $attempt;
                }

                if ($running === []) {
                    if ($waiting === []) {
                        break; // every part is sent
                    }
                    $this->clock->sleep(max(0.0, self::earliest($waiting) - $this->clock->now()));
                    continue;
                }

                // The parts that ended while the engine waited for addresses, if any. Else wake up when a part ends, or
                // when a waiting part may go again.
                $results = $this->takeEnded();
                if ($results === []) {
                    $maxWait = $waiting === [] ? 1.0 : min(1.0, max(0.0, self::earliest($waiting) - $this->clock->now()));
                    $results = $this->putter->wait($maxWait);
                }
                foreach ($results as $result) {
                    $n = $result->partNumber;
                    $attempt = $running[$n] ?? 0;
                    unset($running[$n]);

                    if ($result->failure !== null) {
                        // No answer. Storage may have refused the part before reading it all and closed, so its answer
                        // (a 403 for an old address, say) is lost: the next try asks for a fresh address too.
                        if (!$result->failure instanceof ConnectionException || $attempt >= $this->maxRetries) {
                            throw $result->failure;
                        }
                        $urls->forget($n);
                        $waiting[$n] = ['at' => $this->clock->now() + Retry::backoff($attempt), 'attempt' => $attempt + 1];
                        continue;
                    }
                    $status = $result->status;
                    if ($status >= 200 && $status < 300) {
                        if ($result->etag === null || $result->etag === '') {
                            throw new StorageException($status, 'NoETag', $n);
                        }
                        $parts[] = new CompletedPart($n, $result->etag);
                        $uploadedBytes += $plan->lengthOf($n);
                        if ($onProgress !== null) {
                            $onProgress(new UploadProgressEvent(
                                $plan->videoId,
                                $uploadedBytes,
                                $plan->size,
                                count($parts),
                                $plan->partCount,
                            ));
                        }
                        continue;
                    }
                    if ($attempt < $this->maxRetries) {
                        // A 403 is most often an address that expired: ask for a fresh one, at once.
                        if ($status === 403) {
                            $urls->forget($n);
                            $waiting[$n] = ['at' => $this->clock->now(), 'attempt' => $attempt + 1];
                            continue;
                        }
                        // S3's RequestTimeout: storage gave up on a part that came in too slowly.
                        if ($status === 429 || $status >= 500 || ($status === 400 && $result->code === 'RequestTimeout')) {
                            $waiting[$n] = ['at' => $this->clock->now() + Retry::backoff($attempt), 'attempt' => $attempt + 1];
                            continue;
                        }
                    }
                    throw new StorageException($status, $result->code, $n);
                }
            }
        } finally {
            // One failed part stops the others.
            $this->putter->stopAll();
            $this->ended = [];
        }

        usort($parts, static fn (CompletedPart $a, CompletedPart $b): int => $a->partNumber <=> $b->partNumber);
        return $parts;
    }

    /**
     * Waits `$seconds`, letting the parts in flight go on (a sleep would stall them): those that end are kept in
     * `ended` for the loop.
     */
    private function pause(float $seconds): void
    {
        $until = $this->clock->now() + $seconds;
        while (($left = $until - $this->clock->now()) > 0) {
            $results = $this->putter->wait($left);
            if ($results === []) {
                // Nothing in flight, or the time is up.
                $this->clock->sleep(max(0.0, $until - $this->clock->now()));
                return;
            }
            array_push($this->ended, ...$results);
        }
    }

    /** @return list<PutResult> The PUTs that ended during a pause(), taken from the buffer. */
    private function takeEnded(): array
    {
        $ended = $this->ended;
        $this->ended = [];
        return $ended;
    }

    /**
     * The next part to start: a part waiting to try again whose time has come (it has a place already), else the next
     * one in the queue if there's a free place.
     *
     * @param list<int>                                   $queue
     * @param array<int, array{at: float, attempt: int}>  $waiting
     * @return array{int, int}|null The part and its attempt.
     */
    private function next(array &$queue, array &$waiting, int $free): ?array
    {
        $now = $this->clock->now();
        $due = null;
        foreach ($waiting as $n => $wait) {
            if ($wait['at'] <= $now && ($due === null || $n < $due)) {
                $due = $n;
            }
        }
        if ($due !== null) {
            $attempt = $waiting[$due]['attempt'];
            unset($waiting[$due]);
            return [$due, $attempt];
        }
        if ($free <= 0) {
            return null;
        }
        $n = array_shift($queue);
        return $n === null ? null : [$n, 0];
    }

    /** @param non-empty-array<int, array{at: float, attempt: int}> $waiting */
    private static function earliest(array $waiting): float
    {
        return min(array_column($waiting, 'at'));
    }

    /**
     * Completes the upload. Complete is safe to repeat, so the client retries it; if it still fails without the
     * API's own refusal, the video's status says whether an attempt went through.
     *
     * @param list<CompletedPart> $parts
     */
    private function complete(string $videoId, array $parts): Video
    {
        try {
            return ($this->completeUpload)($videoId, $parts);
        } catch (ConnectionException | ApiException $e) {
            if ($e instanceof ApiException && $e->status < 500) {
                throw $e;
            }
            try {
                $video = ($this->getVideo)($videoId);
            } catch (OctaVideoException) {
                throw $e;
            }
            if (VideoStatus::isHandedOff($video->status)) {
                return $video;
            }
            throw $e;
        }
    }

    /** A failure worth another try: no answer, or the API's 429 or 5xx (when asking for an address). */
    private static function isTransient(\Throwable $e): bool
    {
        return $e instanceof ConnectionException || ($e instanceof ApiException && ($e->status === 429 || $e->status >= 500));
    }
}
