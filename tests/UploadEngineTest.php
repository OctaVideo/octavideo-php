<?php

declare(strict_types=1);

namespace OctaVideo\Tests;

use OctaVideo\CompletedPart;
use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\ConnectionException;
use OctaVideo\Exception\InternalServerException;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Exception\StorageException;
use OctaVideo\Exception\TimeoutException;
use OctaVideo\Exception\UploadException;
use OctaVideo\Internal\PutResult;
use OctaVideo\Internal\Source;
use OctaVideo\Internal\UploadEngine;
use OctaVideo\Internal\UploadPlan;
use OctaVideo\PartUrl;
use OctaVideo\Tests\Support\FakeClock;
use OctaVideo\Tests\Support\FakePutter;
use OctaVideo\Upload;
use OctaVideo\UploadedPart;
use OctaVideo\UploadProgress;
use OctaVideo\UploadProgressEvent;
use OctaVideo\Video;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The part engine on its own: every part's answers, the addresses and the API's calls under the test's control. */
final class UploadEngineTest extends TestCase
{
    private const VIDEO_ID = '0f6c1f5e-9a3b-4c2d-8e7f-1a2b3c4d5e6f';

    private FakeClock $clock;
    /** @var list<array{int, int}> Each request for addresses: from, to. */
    private array $urlCalls = [];
    /** @var list<list<CompletedPart>> */
    private array $completes = [];
    private int $videoCalls = 0;
    /** @var (\Closure(int): ?\Throwable)|null The error the call-th request for addresses (from 1) fails with. */
    private ?\Closure $partUrlsError = null;
    /** @var (\Closure(int): ?float)|null How long the call-th request for addresses (from 1) waits between attempts. */
    private ?\Closure $partUrlsWait = null;
    /** @var list<string> What happened, in order: requests for addresses, and parts ending. */
    private array $log = [];
    /** @var (\Closure(list<CompletedPart>): Video)|null */
    private ?\Closure $complete = null;
    /** @var (\Closure(): Video)|null */
    private ?\Closure $getVideo = null;

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
    }

    private static function video(string $status, int $size): Video
    {
        return new Video(self::VIDEO_ID, 'lib', null, 'Lesson 1', null, $status, $size, $status === 'UPLOADING' ? null : $size, new \DateTimeImmutable('2026-12-04T10:00:00Z'));
    }

    private static function upload(int $size, int $partSize): Upload
    {
        return new Upload(self::VIDEO_ID, 'lib', null, 'Lesson 1', null, 'UPLOADING', $size, null, new \DateTimeImmutable('2026-12-04T10:00:00Z'), $partSize, (int) ceil($size / $partSize));
    }

    /** A source over these bytes, in memory. */
    private static function source(string $bytes): Source
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $bytes);
        return Source::open($stream);
    }

    private function engine(FakePutter $putter, int $maxRetries = 2): UploadEngine
    {
        return new UploadEngine(
            function (string $videoId, int $from, int $to, \Closure $sleep): array {
                $this->urlCalls[] = [$from, $to];
                $call = count($this->urlCalls);
                $wait = $this->partUrlsWait !== null ? ($this->partUrlsWait)($call) : null;
                if ($wait !== null) {
                    $this->log[] = "request {$call} waits";
                    $sleep($wait); // as the client waits out a 503's Retry-After
                    $this->log[] = "request {$call} answered";
                }
                $error = $this->partUrlsError !== null ? ($this->partUrlsError)($call) : null;
                if ($error !== null) {
                    throw $error;
                }
                return array_map(
                    static fn (int $n): PartUrl => new PartUrl($n, "https://storage.test/{$videoId}/{$n}?call={$call}&X-Amz-Signature=secret"),
                    range($from, $to),
                );
            },
            function (string $videoId, array $parts): Video {
                $this->completes[] = $parts;
                return $this->complete !== null ? ($this->complete)($parts) : self::video('QUEUED', 0);
            },
            function (string $videoId): Video {
                $this->videoCalls++;
                return $this->getVideo !== null ? ($this->getVideo)() : self::video('QUEUED', 0);
            },
            $putter,
            $this->clock,
            $maxRetries,
        );
    }

    /** @param (callable(UploadProgressEvent): mixed)|null $onProgress */
    private function send(FakePutter $putter, string $bytes, int $partSize, int $concurrency = 4, float $partTimeout = 1800.0, ?callable $onProgress = null, int $maxRetries = 2): Video
    {
        return $this->engine($putter, $maxRetries)->send(self::source($bytes), UploadPlan::fresh(self::upload(strlen($bytes), $partSize), strlen($bytes)), $concurrency, $partTimeout, $onProgress);
    }

    private static function failure(callable $call): UploadException
    {
        try {
            $call();
        } catch (UploadException $e) {
            self::assertSame(self::VIDEO_ID, $e->videoId);
            self::assertStringContainsString('Resume it with resumeUpload()', $e->getMessage());
            return $e;
        }
        self::fail('No UploadException.');
    }

    /** @return iterable<string, array{int, int}> */
    public static function sizes(): iterable
    {
        yield 'one part, smaller than a part' => [10, 16];
        yield 'exactly one part' => [16, 16];
        yield 'two parts, the last one byte' => [17, 16];
        yield 'many parts, the last one short' => [16 * 9 + 5, 16];
        yield 'many parts, all full' => [16 * 12, 16];
    }

    #[DataProvider('sizes')]
    public function testSendsEachPartsExactBytesThenCompletesWithEveryEtagInOrder(int $size, int $partSize): void
    {
        $bytes = random_bytes($size);
        $putter = new FakePutter();
        $video = $this->send($putter, $bytes, $partSize);

        self::assertSame('QUEUED', $video->status);
        $sent = [];
        foreach ($putter->started as $put) {
            $sent[$put['part']] = $put['bytes'];
        }
        ksort($sent);
        self::assertSame(str_split($bytes, $partSize), array_values($sent));
        self::assertCount(1, $this->completes);
        self::assertSame(
            array_map(static fn (string $part): string => '"' . md5($part) . '"', str_split($bytes, $partSize)),
            array_map(static fn (CompletedPart $p): string => $p->etag, $this->completes[0]),
        );
        self::assertSame(range(1, (int) ceil($size / $partSize)), array_map(static fn (CompletedPart $p): int => $p->partNumber, $this->completes[0]));
    }

    public function testReadsAFileOnDiskAtTheRightOffsets(): void
    {
        $bytes = random_bytes(100);
        $path = tempnam(sys_get_temp_dir(), 'octa');
        self::assertIsString($path);
        file_put_contents($path, $bytes);
        try {
            $putter = new FakePutter();
            $this->engine($putter)->send(Source::open($path), UploadPlan::fresh(self::upload(100, 30), 100), 2, 60.0, null);
            $sent = [];
            foreach ($putter->started as $put) {
                $sent[$put['part']] = $put['bytes'];
            }
            ksort($sent);
            self::assertSame(str_split($bytes, 30), array_values($sent));
        } finally {
            unlink($path);
        }
    }

    public function testNeverHasMoreThanConcurrencyPartsInFlight(): void
    {
        foreach ([1, 3, 16] as $concurrency) {
            $putter = new FakePutter();
            $this->send($putter, random_bytes(40 * 4), 4, $concurrency);
            self::assertSame(min($concurrency, 40), $putter->maxInFlight);
        }
    }

    public function testAsksForPartAddressesAWindowAtATimeJustBeforeTheyAreNeeded(): void
    {
        $putter = new FakePutter();
        $this->send($putter, random_bytes(20 * 4), 4, 2); // 20 parts, a window of 8 (twice the concurrency, at least 8)
        self::assertSame([[1, 8], [9, 16], [17, 20]], $this->urlCalls);
        self::assertSame(range(1, 20), $putter->parts());
    }

    public function testAsksAgainForAnAddressThatGotTooOld55MinutesMinusThePartTimeout(): void
    {
        // Part 1 waits so long on the fake clock that part 2's address, fetched with it, is too old by then.
        $putter = new FakePutter(function (int $n, int $attempt, string $url, string $bytes): PutResult {
            if ($n === 1) {
                $this->clock->time += 3300 - 600 + 1; // 55 minutes minus a 10-minute part timeout, and a second
            }
            return FakePutter::ok($n, $bytes);
        });
        $this->send($putter, random_bytes(8), 4, 1, 600.0);
        self::assertSame([[1, 2], [2, 2]], $this->urlCalls);
        self::assertStringContainsString('call=2', $putter->started[1]['url']);
    }

    public function testAnAddressAskedForWithRetriesLongerThanTheAgeAllowedIsUsedTheOthersAreAskedForAgain(): void
    {
        // A part timeout of 54 minutes leaves an address 1 minute. The first request for addresses waits 61 s between
        // attempts: part 1's address, made by the attempt that answered, goes; part 2's is asked for again.
        $this->partUrlsWait = static fn (int $call): ?float => $call === 1 ? 61.0 : null;
        $putter = new FakePutter();
        $this->send($putter, random_bytes(8), 4, 1, 3240.0);
        self::assertSame([[1, 2], [2, 2]], $this->urlCalls);
        self::assertStringContainsString('call=1', $putter->started[0]['url']);
        self::assertStringContainsString('call=2', $putter->started[1]['url']);
    }

    public function testA403AsksForAFreshAddressAndSendsThePartAgainAtOnce(): void
    {
        $putter = new FakePutter(static fn (int $n, int $attempt, string $url, string $bytes): PutResult => $n === 2 && $attempt === 0
            ? new PutResult($n, 403, null, 'AccessDenied')
            : FakePutter::ok($n, $bytes));
        $this->send($putter, random_bytes(12), 4, 1);
        self::assertSame([1, 2, 2, 3], $putter->parts());
        self::assertStringContainsString('call=1', $putter->started[1]['url']);
        self::assertStringContainsString('call=2', $putter->started[2]['url']);
        self::assertSame([], $this->clock->sleeps, 'no wait before the fresh address');
        self::assertCount(3, $this->completes[0]);
    }

    public function testRetriesA503OnTheSameAddressAndALostConnectionWithAFreshOneThePartCountsOnce(): void
    {
        $events = [];
        $putter = new FakePutter(static fn (int $n, int $attempt, string $url, string $bytes): PutResult => match (true) {
            $n === 1 && $attempt === 0 => new PutResult($n, 503, null, 'SlowDown'),
            $n === 2 && $attempt === 0 => new PutResult($n, failure: new ConnectionException('Part 2: couldn\'t reach storage.')),
            default => FakePutter::ok($n, $bytes),
        });
        $this->send($putter, random_bytes(8), 4, 1, onProgress: static function (UploadProgressEvent $p) use (&$events): void {
            $events[] = [$p->uploadedParts, $p->uploadedBytes];
        });
        self::assertSame([1, 1, 2, 2], $putter->parts());
        self::assertSame($putter->started[0]['url'], $putter->started[1]['url'], 'a 503: the same address');
        self::assertNotSame($putter->started[2]['url'], $putter->started[3]['url'], 'a lost connection: a fresh address');
        self::assertCount(2, $this->clock->sleeps, 'a backoff before each');
        self::assertSame([[1, 4], [2, 8]], $events);
        self::assertCount(2, $this->completes[0]);
    }

    public function testGivesUpAfterMaxRetriesAnUploadExceptionWithTheVideoIdItsCauseAStorageException(): void
    {
        $putter = new FakePutter(static fn (int $n): PutResult => new PutResult($n, 503, null, 'SlowDown'));
        $e = self::failure(fn () => $this->send($putter, random_bytes(4), 4, maxRetries: 2));
        $cause = $e->getPrevious();
        self::assertInstanceOf(StorageException::class, $cause);
        self::assertSame(503, $cause->status);
        self::assertSame('SlowDown', $cause->errorCode);
        self::assertSame(1, $cause->partNumber);
        self::assertCount(3, $putter->started);
        self::assertSame([], $this->completes);
    }

    public function testARefusalStopsEveryPartAtOnceAndNothingIsCompleted(): void
    {
        $putter = new FakePutter(static fn (int $n, int $attempt, string $url, string $bytes): PutResult => $n === 2
            ? new PutResult($n, 400, null, 'InvalidPart')
            : FakePutter::ok($n, $bytes));
        $e = self::failure(fn () => $this->send($putter, random_bytes(40), 4, 4));
        self::assertInstanceOf(StorageException::class, $e->getPrevious());
        self::assertSame('Storage refused part 2: HTTP 400 InvalidPart.', $e->getPrevious()->getMessage());
        self::assertSame(1, $putter->stops);
        self::assertLessThanOrEqual(5, count($putter->started), 'no new part after the refusal');
        self::assertSame([], $this->completes);
    }

    public function testA200WithoutAnEtagIsAStorageExceptionCompleteWouldNeedIt(): void
    {
        $putter = new FakePutter(static fn (int $n): PutResult => new PutResult($n, 200, null));
        $e = self::failure(fn () => $this->send($putter, random_bytes(4), 4));
        $cause = $e->getPrevious();
        self::assertInstanceOf(StorageException::class, $cause);
        self::assertSame('NoETag', $cause->errorCode);
    }

    public function testStoragesRequestTimeoutAPartThatCameInTooSlowlyIsRetried(): void
    {
        $putter = new FakePutter(static fn (int $n, int $attempt, string $url, string $bytes): PutResult => $attempt === 0
            ? new PutResult($n, 400, null, 'RequestTimeout')
            : FakePutter::ok($n, $bytes));
        $this->send($putter, random_bytes(4), 4);
        self::assertSame([1, 1], $putter->parts());
    }

    public function testATimeoutIsRetriedThenStopsAsAnUploadExceptionWithTheTimeoutException(): void
    {
        $putter = new FakePutter(static fn (int $n): PutResult => new PutResult($n, failure: new TimeoutException('Part 1: no answer from storage within 1800 s.')));
        $e = self::failure(fn () => $this->send($putter, random_bytes(4), 4, maxRetries: 1));
        self::assertInstanceOf(TimeoutException::class, $e->getPrevious());
        self::assertCount(2, $putter->started);
    }

    public function testA500WhenAskingForAddressesIsRetriedAndThePartGoesOn(): void
    {
        $this->partUrlsError = static fn (int $call): ?\Throwable => $call === 1 ? new InternalServerException(500, 'internal_error', 'Boom.') : null;
        $putter = new FakePutter();
        $this->send($putter, random_bytes(4), 4);
        self::assertCount(2, $this->urlCalls);
        self::assertSame([1], $putter->parts());
        self::assertCount(1, $this->clock->sleeps);
    }

    public function testThePartsInFlightGoOnWhileARequestForAddressesWaitsBetweenAttempts(): void
    {
        // 12 parts, two at a time, addresses 8 at a time. Part 9's request for addresses waits 2 s between attempts,
        // with part 8 in flight: part 8 ends during that wait, not after it.
        $this->partUrlsWait = static fn (int $call): ?float => $call === 2 ? 2.0 : null;
        $putter = new FakePutter(function (int $n, int $attempt, string $url, string $bytes): PutResult {
            $this->log[] = "part {$n} ended";
            return FakePutter::ok($n, $bytes);
        });
        $bytes = random_bytes(12 * 4);
        $this->send($putter, $bytes, 4, 2);

        $at = array_search('request 2 waits', $this->log, true);
        self::assertSame(['request 2 waits', 'part 8 ended', 'request 2 answered', 'part 9 ended'], array_slice($this->log, (int) $at, 4));
        self::assertSame([2.0], $this->clock->sleeps); // the wait's rest, once nothing was in flight
        self::assertSame(range(1, 12), array_map(static fn (CompletedPart $p): int => $p->partNumber, $this->completes[0]));
    }

    public function testAnUploadClosedMeanwhileStopsAtOnceNoRetry(): void
    {
        $this->partUrlsError = static fn (): \Throwable => new \OctaVideo\Exception\ConflictException(409, 'upload_closed', 'The upload is closed.');
        $this->getVideo = static fn (): Video => self::video('FAILED', 4); // cancelled
        $putter = new FakePutter();
        $e = self::failure(fn () => $this->send($putter, random_bytes(4), 4));
        self::assertInstanceOf(\OctaVideo\Exception\ConflictException::class, $e->getPrevious());
        self::assertCount(1, $this->urlCalls);
        self::assertSame([], $putter->started);
        self::assertSame(1, $this->videoCalls);
        self::assertSame([], $this->clock->sleeps);
    }

    private static function noSuchUpload(): FakePutter
    {
        return new FakePutter(static fn (int $n): PutResult => new PutResult($n, 404, null, 'NoSuchUpload'));
    }

    /** @return iterable<string, array{'parts'|'addresses'|'complete'}> */
    public static function closings(): iterable
    {
        yield 'storage says NoSuchUpload' => ['parts'];
        yield 'the API says upload_closed, asked for addresses' => ['addresses'];
        yield 'the API says upload_closed, asked to complete' => ['complete'];
    }

    #[DataProvider('closings')]
    public function testAnUploadAnotherRunCompletedGivesItsVideoOnceTheApiNotesIt(string $where): void
    {
        $closed = static fn (): \Throwable => new \OctaVideo\Exception\ConflictException(409, 'upload_closed', 'The upload is closed.');
        $this->partUrlsError = $where === 'addresses' ? $closed : null;
        $this->complete = $where === 'complete' ? static fn (): Video => throw $closed() : null;
        foreach (['QUEUED', 'PROCESSING', 'READY'] as $status) {
            $this->videoCalls = 0;
            $this->clock->sleeps = [];
            $this->completes = [];
            $this->getVideo = fn (): Video => self::video($this->videoCalls < 3 ? 'UPLOADING' : $status, 8);
            $video = $this->send($where === 'parts' ? self::noSuchUpload() : new FakePutter(), random_bytes(8), 4);
            self::assertSame($status, $video->status);
            self::assertSame(3, $this->videoCalls);
            self::assertSame([0.25, 0.25], $this->clock->sleeps);
            self::assertCount($where === 'complete' ? 1 : 0, $this->completes);
        }
    }

    public function testNoSuchUploadOnACancelledUploadIsStoragesErrorAtOnce(): void
    {
        $this->getVideo = static fn (): Video => self::video('FAILED', 4);
        $e = self::failure(fn () => $this->send(self::noSuchUpload(), random_bytes(4), 4));
        $cause = $e->getPrevious();
        self::assertInstanceOf(StorageException::class, $cause);
        self::assertSame('NoSuchUpload', $cause->errorCode);
        self::assertSame(1, $this->videoCalls);
        self::assertSame([], $this->clock->sleeps);
    }

    public function testNoSuchUploadOnAnUploadNobodyCompletesIsStoragesErrorAfter5Seconds(): void
    {
        $this->getVideo = static fn (): Video => self::video('UPLOADING', 4);
        $e = self::failure(fn () => $this->send(self::noSuchUpload(), random_bytes(4), 4));
        self::assertInstanceOf(StorageException::class, $e->getPrevious());
        self::assertSame(5.0, array_sum($this->clock->sleeps));
        self::assertSame(21, $this->videoCalls);
    }

    public function testNoSuchUploadWhenTheVideoCantBeReadIsStoragesErrorNotThatOne(): void
    {
        $this->getVideo = static fn (): Video => throw new ConnectionException("Couldn't reach https://api.octavideo.tech.");
        $e = self::failure(fn () => $this->send(self::noSuchUpload(), random_bytes(4), 4));
        self::assertInstanceOf(StorageException::class, $e->getPrevious());
        self::assertSame(1, $this->videoCalls);
    }

    public function testAnotherRefusalFromStorageNeverLooksTheVideoUp(): void
    {
        $e = self::failure(fn () => $this->send(new FakePutter(static fn (int $n): PutResult => new PutResult($n, 404, null, 'NoSuchKey')), random_bytes(4), 4));
        self::assertInstanceOf(StorageException::class, $e->getPrevious());
        self::assertSame(0, $this->videoCalls);
    }

    public function testAnAddressThatIsNotAnHttpUrlStopsTheUpload(): void
    {
        $putter = new FakePutter(static fn (int $n): PutResult => new PutResult($n, failure: new ApiException(200, 'unexpected_response', "The address for part {$n} isn't an http(s) URL.")));
        $e = self::failure(fn () => $this->send($putter, random_bytes(4), 4));
        self::assertInstanceOf(ApiException::class, $e->getPrevious());
        self::assertCount(1, $putter->started, 'not retried');
    }

    public function testALostAnswerToCompleteTheVideosStatusSaysItWentThrough(): void
    {
        $this->complete = static fn (): Video => throw new ConnectionException("Couldn't reach https://api.octavideo.tech.");
        $video = $this->send(new FakePutter(), random_bytes(4), 4);
        self::assertSame('QUEUED', $video->status);
        self::assertSame(1, $this->videoCalls);
    }

    public function testALostAnswerToCompleteAndTheVideoStillUploadingAnUploadException(): void
    {
        $this->complete = static fn (): Video => throw new ConnectionException("Couldn't reach https://api.octavideo.tech.");
        $this->getVideo = static fn (): Video => self::video('UPLOADING', 4);
        $e = self::failure(fn () => $this->send(new FakePutter(), random_bytes(4), 4));
        self::assertInstanceOf(ConnectionException::class, $e->getPrevious());
    }

    public function testCompleteAnswering500TheVideosStatusSaysItWentThrough(): void
    {
        $this->complete = static fn (): Video => throw new InternalServerException(500, 'internal_error', 'Boom.');
        $video = $this->send(new FakePutter(), random_bytes(4), 4);
        self::assertSame('QUEUED', $video->status);
        self::assertSame(1, $this->videoCalls);
    }

    public function testTheApisRefusalOfCompleteIsFinalNoLookup(): void
    {
        $this->complete = static fn (): Video => throw new \OctaVideo\Exception\BadRequestException(400, 'invalid_parts', 'Bad parts.');
        $e = self::failure(fn () => $this->send(new FakePutter(), random_bytes(4), 4));
        self::assertInstanceOf(\OctaVideo\Exception\BadRequestException::class, $e->getPrevious());
        self::assertSame(0, $this->videoCalls);
    }

    public function testAnOnProgressThatThrowsStopsTheUploadAsAnUploadException(): void
    {
        $putter = new FakePutter();
        $e = self::failure(fn () => $this->send($putter, random_bytes(40), 4, 1, onProgress: static function (UploadProgressEvent $p): void {
            if ($p->uploadedParts === 2) {
                throw new \RuntimeException('The disk is full.');
            }
        }));
        self::assertStringContainsString('The disk is full.', $e->getMessage());
        self::assertSame([1, 2], $putter->parts());
        self::assertSame([], $this->completes);
    }

    public function testAFileThatGetsShorterWhileItUploadsStopsTheUpload(): void
    {
        $putter = new FakePutter(static fn (int $n): PutResult => new PutResult($n, failure: new InvalidArgumentException('The file got shorter while it was uploading.')));
        $e = self::failure(fn () => $this->send($putter, random_bytes(4), 4));
        self::assertInstanceOf(InvalidArgumentException::class, $e->getPrevious());
        self::assertCount(1, $putter->started);
    }

    public function testResumingSendsOnlyTheMissingPartsAndCompletesWithTheStoredOnesToo(): void
    {
        $bytes = random_bytes(50);
        $progress = new UploadProgress(self::VIDEO_ID, 'UPLOADING', 50, 10, 5, 20, 2, 40, [new UploadedPart(1, '"s1"', 10), new UploadedPart(3, '"s3"', 10)], [2, 4, 5]);
        $putter = new FakePutter();
        $events = [];
        $this->engine($putter)->send(self::source($bytes), UploadPlan::resume($progress, 50), 4, 60.0, static function (UploadProgressEvent $p) use (&$events): void {
            $events[] = $p->uploadedBytes;
        });
        self::assertSame([2, 4, 5], $putter->parts());
        self::assertSame(substr($bytes, 10, 10), $putter->started[0]['bytes']);
        self::assertSame(substr($bytes, 40, 10), $putter->started[2]['bytes']);
        self::assertSame([1, 2, 3, 4, 5], array_map(static fn (CompletedPart $p): int => $p->partNumber, $this->completes[0]));
        self::assertSame('"s1"', $this->completes[0][0]->etag);
        self::assertSame([30, 40, 50], $events);
    }

    public function testResumingRefusesAFileOfAnotherSizeBeforeAnythingIsSent(): void
    {
        $progress = new UploadProgress(self::VIDEO_ID, 'UPLOADING', 50, 10, 5, 0, 0, 0, [], [1, 2, 3, 4, 5]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The file is 49 bytes, but the upload of video ' . self::VIDEO_ID . ' declared 50');
        UploadPlan::resume($progress, 49);
    }

    public function testRefusesAConcurrencyOrAPartTimeoutOutOfRange(): void
    {
        foreach ([[0, 60.0], [17, 60.0], [4, 0.0], [4, -1.0], [4, 3240.001], [4, INF], [4, NAN]] as [$concurrency, $timeout]) {
            try {
                UploadEngine::checkSettings($concurrency, $timeout);
                self::fail("accepted {$concurrency}, {$timeout}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        UploadEngine::checkSettings(16, 3240.0);
        UploadEngine::checkSettings(1, 0.001);
    }
}
