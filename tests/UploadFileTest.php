<?php

declare(strict_types=1);

namespace OctaVideo\Tests;

use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\BadRequestException;
use OctaVideo\Exception\ConflictException;
use OctaVideo\Exception\ConnectionException;
use OctaVideo\Exception\InternalServerException;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Exception\StorageException;
use OctaVideo\Exception\TimeoutException;
use OctaVideo\Exception\UploadException;
use OctaVideo\Internal\Answer;
use OctaVideo\Internal\PutResult;
use OctaVideo\Internal\Runtime;
use OctaVideo\Internal\SystemClock;
use OctaVideo\Internal\Transport;
use OctaVideo\OctaVideo;
use OctaVideo\Tests\Support\FakeApi;
use OctaVideo\Tests\Support\FakeClock;
use OctaVideo\Tests\Support\FakePutter;
use OctaVideo\Tests\Support\FakeTransport;
use OctaVideo\Tests\Support\Fixtures;
use OctaVideo\Tests\Support\SeenRequest;
use OctaVideo\Tests\Support\TestServer;
use OctaVideo\Upload;
use OctaVideo\UploadProgressEvent;
use PHPUnit\Framework\TestCase;

/**
 * uploadFile and resumeUpload end to end: the API is a fake, storage a real HTTP server, and the parts go over real
 * cURL, as they would to R2.
 */
final class UploadFileTest extends TestCase
{
    private TestServer $storage;
    private string $dir;
    private string|false $ignoreArgs = false;

    protected function setUp(): void
    {
        $this->storage = new TestServer();
        $this->dir = sys_get_temp_dir() . '/octa-php-files-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        // Traces with their arguments, as a server with the development php.ini prints them: no address may be in one.
        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        $this->storage->stop();
        foreach (glob("{$this->dir}/*") ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        ini_set('zend.exception_ignore_args', $this->ignoreArgs === false ? '1' : $this->ignoreArgs);
    }

    private function client(Transport $api, int $maxRetries = 2): OctaVideo
    {
        return new OctaVideo(Fixtures::LIBRARY_ID, Fixtures::API_KEY, maxRetries: $maxRetries, runtime: new Runtime($api, new SystemClock()));
    }

    private function api(int $size, int $partSize, string $route = '/put/ok', ?\Closure $progress = null, ?\Closure $parts = null): FakeApi
    {
        return new FakeApi($size, $partSize, $this->storage->url($route), $progress, $parts);
    }

    /**
     * The API's answer to GET …/upload for a 10-byte file cut in 4s, of which storage has these parts.
     *
     * @param array<int, string> $md5s Each part's MD5, by its number.
     * @param array<string, mixed> $over
     * @return \Closure(): Answer
     */
    private static function progressWith(array $md5s, array $over = []): \Closure
    {
        $parts = [];
        foreach ($md5s as $n => $md5) {
            $parts[] = ['part_number' => $n, 'etag' => "\"{$md5}\"", 'size_bytes' => $n === 3 ? 2 : 4];
        }
        return static fn (): Answer => Fixtures::json(200, ['data' => [
            'video_id' => FakeApi::VIDEO_ID,
            'status' => 'UPLOADING',
            'declared_size_bytes' => 10,
            'part_size_bytes' => 4,
            'part_count' => 3,
            'uploaded_bytes' => array_sum(array_column($parts, 'size_bytes')),
            'uploaded_part_count' => count($parts),
            'progress_percent' => 40,
            'parts' => $parts,
            'missing_parts' => array_values(array_diff([1, 2, 3], array_keys($md5s))),
            ...$over,
        ]]);
    }

    private function file(string $name, string $bytes): string
    {
        $path = "{$this->dir}/{$name}";
        file_put_contents($path, $bytes);
        return $path;
    }

    /** @return list<string> */
    private static function slices(string $bytes, int $size): array
    {
        return str_split($bytes, $size);
    }

    /** The PUTs storage got, by part number. @return array<int, array{method: string, target: string, headers: list<string>, length: int, md5: string}> */
    private function puts(): array
    {
        $puts = [];
        foreach ($this->storage->requests() as $request) {
            parse_str((string) parse_url($request['target'], PHP_URL_QUERY), $query);
            $puts[(int) $query['partNumber']] = $request;
        }
        ksort($puts);
        return $puts;
    }

    /**
     * Fails when the address's signature is anywhere in the exception: its messages, or the arguments of the SDK's
     * frames in its traces (the test's own frames hold what the test gave, such as a data provider's answer).
     */
    private static function assertNoAddress(\Throwable $e): void
    {
        $src = dirname(__DIR__) . '/src/';
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            $frames = array_filter($x->getTrace(), static fn (array $frame): bool => str_starts_with($frame['file'] ?? '', $src)
                || (str_starts_with($frame['class'] ?? '', 'OctaVideo\\') && !str_starts_with($frame['class'] ?? '', 'OctaVideo\\Tests\\')));
            self::assertNotSame([], $frames, 'the trace has the SDK\'s frames');
            foreach ([$x->getMessage(), $x->getTraceAsString(), print_r(array_values($frames), true)] as $text) {
                self::assertStringNotContainsString(FakeApi::SIGNATURE, $text);
                self::assertStringNotContainsString('partNumber=', $text);
            }
        }
    }

    private static function uploadFailure(callable $call): UploadException
    {
        try {
            $call();
        } catch (UploadException $e) {
            self::assertSame(FakeApi::VIDEO_ID, $e->videoId);
            self::assertNoAddress($e);
            return $e;
        }
        self::fail('No UploadException.');
    }

    public function testSendsThePartsStraightToStorageWithTheirLengthAndNothingElseNeverTheKey(): void
    {
        $bytes = random_bytes(10);
        $api = $this->api(10, 4);
        $created = [];
        $events = [];
        $video = $this->client($api)->uploadFile(
            $this->file('lesson.mp4', $bytes),
            'Lesson 1',
            description: 'The first one.',
            concurrency: 2,
            onCreated: function (Upload $upload) use (&$created): void {
                self::assertSame([], $this->storage->requests(), 'onCreated comes before any part');
                $created[] = $upload;
            },
            onProgress: static function (UploadProgressEvent $event) use (&$events): void {
                $events[] = $event;
            },
        );

        self::assertSame('QUEUED', $video->status);
        self::assertSame(FakeApi::VIDEO_ID, $created[0]->id ?? null);
        $expected = self::slices($bytes, 4);
        $puts = $this->puts();
        self::assertSame([1, 2, 3], array_keys($puts));
        foreach ($puts as $n => $put) {
            self::assertSame('PUT', $put['method']);
            self::assertSame(strlen($expected[$n - 1]), $put['length']);
            self::assertSame(md5($expected[$n - 1]), $put['md5']);
            $headers = TestServer::headers($put);
            ksort($headers);
            self::assertSame(['content-length', 'host'], array_keys($headers), 'no key, no content type, no Expect');
            self::assertSame((string) strlen($expected[$n - 1]), $headers['content-length']);
        }

        // First it looks for an unfinished upload of this file, then it starts one.
        $list = $api->seen[0];
        self::assertSame('GET /v1/' . Fixtures::LIBRARY_ID . '/videos', "{$list->method} {$list->path()}");
        self::assertSame([['per_page', '100'], ['q', 'Lesson 1'], ['status', 'UPLOADING']], $list->queryPairs());
        $create = $api->seen[1];
        self::assertSame('POST /v1/' . Fixtures::LIBRARY_ID . '/videos', "{$create->method} {$create->path()}");
        self::assertSame(['title' => 'Lesson 1', 'size_bytes' => 10, 'description' => 'The first one.'], $create->json());
        $complete = $api->calls('/upload/complete')[0];
        // Each ETag as storage sent it, quotes included.
        self::assertSame(
            ['parts' => array_map(static fn (int $n): array => ['part_number' => $n, 'etag' => '"' . md5($expected[$n - 1]) . '"'], [1, 2, 3])],
            $complete->json(),
        );
        foreach ($api->seen as $call) {
            self::assertSame('Bearer ' . Fixtures::API_KEY, $call->header('authorization'));
        }

        self::assertCount(3, $events);
        $last = $events[2];
        self::assertSame([10, 10, 3, 3], [$last->uploadedBytes, $last->totalBytes, $last->uploadedParts, $last->totalParts]);
        self::assertSame([1, 2, 3], array_map(static fn (UploadProgressEvent $e): int => $e->uploadedParts, $events));
    }

    public function testEachPartsCurlHandleIsFreedWhenItEndsNotLeftForTheGarbageCollector(): void
    {
        $path = $this->file('lesson.mp4', random_bytes(20 * 1024));
        $octa = $this->client($this->api(20 * 1024, 1024));
        gc_collect_cycles();
        gc_disable();
        try {
            $octa->uploadFile($path, 'x');
            self::assertSame(0, gc_collect_cycles());
        } finally {
            gc_enable();
        }
        self::assertCount(20, $this->storage->requests());
    }

    public function testReadsAStreamTheCallerOpenedAndLeavesItOpen(): void
    {
        $bytes = random_bytes(9);
        $stream = fopen($this->file('lesson.mp4', $bytes), 'rb');
        self::assertIsResource($stream);
        $this->client($this->api(9, 4))->uploadFile($stream, 'Lesson 1');
        self::assertSame(array_map('md5', self::slices($bytes, 4)), array_column($this->puts(), 'md5'));
        self::assertIsResource($stream, 'still open');
        fclose($stream);
    }

    public function testRefusesWhatItCantUploadBeforeAnyRequest(): void
    {
        $api = $this->api(9, 4);
        $octa = $this->client($api);
        $empty = $this->file('empty.mp4', '');
        $cases = [
            'The file is empty' => fn () => $octa->uploadFile($empty, 'x'),
            "isn't a file" => fn () => $octa->uploadFile($this->dir, 'x'),
            "Can't open" => fn () => $octa->uploadFile("{$this->dir}/missing.mp4", 'x'),
            'a path or a stream' => fn () => $octa->uploadFile(42, 'x'),
            'concurrency must be' => fn () => $octa->uploadFile($empty, 'x', concurrency: 0),
            'partTimeout must be' => fn () => $octa->uploadFile($empty, 'x', partTimeout: 3241.0),
        ];
        foreach ($cases as $message => $call) {
            try {
                $call();
                self::fail("Accepted: {$message}");
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        $write = fopen("{$this->dir}/write-only.mp4", 'wb');
        self::assertIsResource($write);
        try {
            $octa->uploadFile($write, 'x');
            self::fail('Accepted a write-only stream.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('readable and seekable', $e->getMessage());
        } finally {
            fclose($write);
        }
        self::assertSame([], $api->seen);
        self::assertSame([], $this->storage->requests());
    }

    public function testARefusalOfTheUploadItselfIsTheApisErrorNoVideoExists(): void
    {
        $none = Fixtures::json(200, ['data' => [], 'meta' => ['page' => 1, 'per_page' => 100, 'total' => 0, 'next_cursor' => null, 'counts' => []]]);
        $transport = new FakeTransport($none, Fixtures::answer(Fixtures::video('create-upload-too-large')));
        try {
            $this->client($transport)->uploadFile($this->file('lesson.mp4', random_bytes(4)), 'x');
            self::fail('No exception.');
        } catch (\Throwable $e) {
            self::assertInstanceOf(BadRequestException::class, $e);
        }
        self::assertSame(['GET', 'POST'], array_map(static fn (SeenRequest $r): string => $r->method, $transport->seen));
    }

    public function testAListThatFailsIsTheApisErrorAndNothingIsCreated(): void
    {
        $transport = new FakeTransport(Fixtures::json(500, ['error' => ['code' => 'internal_error', 'message' => 'Boom.']]));
        try {
            $this->client($transport)->uploadFile($this->file('lesson.mp4', random_bytes(4)), 'x');
            self::fail('No exception.');
        } catch (\Throwable $e) {
            self::assertInstanceOf(InternalServerException::class, $e);
        }
        self::assertCount(1, $transport->seen);
    }

    /** @return iterable<string, array{string, class-string<\Throwable>, int}> */
    public static function titlesThatAreNotOne(): iterable
    {
        yield 'empty' => ['', BadRequestException::class, 1];
        yield 'over 255 characters' => [str_repeat('é', 256), BadRequestException::class, 1];
        yield 'not UTF-8' => ["\xff", InvalidArgumentException::class, 0];
    }

    /** @param class-string<\Throwable> $class */
    #[\PHPUnit\Framework\Attributes\DataProvider('titlesThatAreNotOne')]
    public function testATitleTheApiWouldRefuseIsNeverLookedForTheCreateSaysWhy(string $title, string $class, int $requests): void
    {
        $transport = new FakeTransport(Fixtures::json(400, ['error' => ['code' => 'validation_failed', 'message' => 'title.']]));
        try {
            $this->client($transport)->uploadFile($this->file('lesson.mp4', random_bytes(4)), $title);
            self::fail('No exception.');
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e);
        }
        self::assertSame(array_fill(0, $requests, 'POST'), array_map(static fn (SeenRequest $r): string => $r->method, $transport->seen));
    }

    // ---- The same call again --------------------------------------------------------------------------------------

    public function testTheSameCallAgainContinuesTheUnfinishedUploadNoSecondVideoOnlyTheMissingParts(): void
    {
        $bytes = random_bytes(10);
        $md5s = array_map('md5', self::slices($bytes, 4));
        $api = $this->api(10, 4, progress: self::progressWith([1 => $md5s[0]]));
        $api->list = [$api->row()];
        $created = [];
        $events = [];
        $video = $this->client($api)->uploadFile(
            $this->file('lesson.mp4', $bytes),
            'Lesson 1',
            onCreated: function (Upload $upload) use (&$created): void {
                self::assertSame([], $this->storage->requests(), 'onCreated comes before any part');
                $created[] = [$upload->id, $upload->title, $upload->partSizeBytes, $upload->partCount];
            },
            onProgress: static function (UploadProgressEvent $event) use (&$events): void {
                $events[] = [$event->uploadedBytes, $event->uploadedParts];
            },
        );

        self::assertSame('QUEUED', $video->status);
        self::assertSame(0, $api->creates());
        self::assertSame([2 => $md5s[1], 3 => $md5s[2]], array_map(static fn (array $put): string => $put['md5'], $this->puts()));
        self::assertSame([[FakeApi::VIDEO_ID, 'Lesson 1', 4, 3]], $created);
        self::assertSame([10, 3], end($events), 'progress counts the parts storage already had');
        self::assertSame(
            ['parts' => array_map(static fn (int $n): array => ['part_number' => $n, 'etag' => '"' . $md5s[$n - 1] . '"'], [1, 2, 3])],
            $api->calls('/upload/complete')[0]->json(),
        );
    }

    public function testEveryPartThereAlreadyOnlyTheCompleteIsLeft(): void
    {
        $bytes = random_bytes(10);
        [$one, $two, $three] = array_map('md5', self::slices($bytes, 4));
        // As R2 writes them, and as another S3 store might.
        $api = $this->api(10, 4, progress: self::progressWith([1 => $one, 2 => strtoupper($two), 3 => $three]));
        $api->list = [$api->row()];
        $stream = fopen($this->file('lesson.mp4', $bytes), 'rb');
        self::assertIsResource($stream);
        self::assertSame('QUEUED', $this->client($api)->uploadFile($stream, 'Lesson 1')->status);
        fclose($stream);
        self::assertSame(0, $api->creates());
        self::assertSame([], $this->storage->requests());
        self::assertCount(1, $api->calls('/upload/complete'));
    }

    public function testAnotherFileWithTheSameTitleAndSizeIsANewVideo(): void
    {
        // Part 1 is the same in both files (the same intro), part 2 isn't.
        $bytes = random_bytes(10);
        $api = $this->api(10, 4, progress: self::progressWith([1 => md5(substr($bytes, 0, 4)), 2 => md5(random_bytes(4))]));
        $api->list = [$api->row()];
        $this->client($api)->uploadFile($this->file('lesson.mp4', $bytes), 'Lesson 1');
        self::assertSame(1, $api->creates());
        self::assertCount(3, $this->storage->requests());
    }

    public function testAnUploadWithNoPartYetIsLeftAloneAnotherProcessMayJustHaveStartedIt(): void
    {
        $api = $this->api(10, 4, progress: self::progressWith([]));
        $api->list = [$api->row()];
        $this->client($api)->uploadFile($this->file('lesson.mp4', random_bytes(10)), 'Lesson 1');
        self::assertSame(1, $api->creates());
    }

    /** @return iterable<string, array{\Closure(): Answer}> */
    public static function uploadsThatAreOver(): iterable
    {
        yield 'storage has dropped it: its day is over' => [static fn (): Answer => Fixtures::answer(Fixtures::video('upload-progress-cancelled'))];
        yield 'deleted meanwhile' => [static fn (): Answer => Fixtures::json(404, ['error' => ['code' => 'video_not_found', 'message' => 'No such video.']])];
        yield 'completed meanwhile' => [self::progressWith([1 => md5('aaaa')], ['status' => 'QUEUED'])];
    }

    /** @param \Closure(): Answer $progress */
    #[\PHPUnit\Framework\Attributes\DataProvider('uploadsThatAreOver')]
    public function testAnUploadThatIsOverIsPassedOver(\Closure $progress): void
    {
        $api = $this->api(10, 4, progress: $progress);
        $api->list = [$api->row()];
        $video = $this->client($api)->uploadFile($this->file('lesson.mp4', str_repeat('a', 10)), 'Lesson 1');
        self::assertSame('QUEUED', $video->status);
        self::assertSame(1, $api->creates());
        self::assertCount(3, $this->storage->requests());
    }

    public function testAnotherErrorAboutAnUploadIsThrownNotTakenForNone(): void
    {
        $api = $this->api(10, 4, progress: static fn (): Answer => Fixtures::json(500, ['error' => ['code' => 'internal_error', 'message' => 'Boom.']]));
        $api->list = [$api->row()];
        try {
            $this->client($api)->uploadFile($this->file('lesson.mp4', random_bytes(10)), 'Lesson 1');
            self::fail('No exception.');
        } catch (\Throwable $e) {
            self::assertInstanceOf(InternalServerException::class, $e);
        }
        self::assertSame(0, $api->creates());
    }

    public function testAsksAboutAnUploadOnlyWhenItsTitleSizeDescriptionAndCollectionAreThisOnes(): void
    {
        $collection = '11111111-2222-4333-8444-aaaaaaaaaaaa';
        $bytes = random_bytes(10);
        $path = $this->file('lesson.mp4', $bytes);
        $progress = self::progressWith([1 => md5(substr($bytes, 0, 4))]);

        $api = $this->api(10, 4, progress: $progress);
        $api->list = array_map($api->row(...), [
            ['title' => 'Lesson 10'],
            ['title' => 'lesson 1'],
            ['declared_size_bytes' => 11],
            ['description' => 'Another one.'],
            ['collection_id' => $collection],
        ]);
        $this->client($api)->uploadFile($path, 'Lesson 1');
        self::assertSame([], $api->calls('/upload'));
        self::assertSame(1, $api->creates());

        $api = $this->api(10, 4, progress: $progress);
        $api->list = [$api->row(['description' => 'The first one.', 'collection_id' => $collection])];
        $this->client($api)->uploadFile($path, 'Lesson 1', description: 'The first one.', collectionId: strtoupper($collection));
        self::assertSame(0, $api->creates());

        // No description and an empty one are the same.
        $api = $this->api(10, 4, progress: $progress);
        $api->list = [$api->row()];
        $this->client($api)->uploadFile($path, 'Lesson 1', description: '');
        self::assertSame(0, $api->creates());
    }

    public function testLooksAtNoMoreThanFive(): void
    {
        $api = $this->api(10, 4, progress: self::progressWith([]));
        $api->list = array_fill(0, 9, $api->row());
        $this->client($api)->uploadFile($this->file('lesson.mp4', random_bytes(10)), 'Lesson 1');
        self::assertCount(5, $api->calls('/upload'));
        self::assertSame(1, $api->creates());
    }

    public function testComparesABigPartWithoutHoldingItInMemory(): void
    {
        $part = 64 * 1024 * 1024;
        $path = "{$this->dir}/big.mp4";
        $handle = fopen($path, 'wb');
        self::assertIsResource($handle);
        ftruncate($handle, $part + 1);
        fclose($handle);
        $zeros = hash_init('md5');
        for ($i = 0; $i < 64; $i++) {
            hash_update($zeros, str_repeat("\0", 1024 * 1024));
        }
        $api = $this->api($part + 1, $part, progress: self::progressWith([1 => hash_final($zeros)], [
            'declared_size_bytes' => $part + 1,
            'part_size_bytes' => $part,
            'part_count' => 2,
            'missing_parts' => [2],
        ]));
        $api->list = [$api->row()];
        if (PHP_VERSION_ID >= 80200) {
            memory_reset_peak_usage();
        }
        $before = memory_get_usage();
        $this->client($api)->uploadFile($path, 'Lesson 1');
        self::assertSame([2], array_keys($this->puts()));
        if (PHP_VERSION_ID >= 80200) {
            self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
        }
    }

    public function testAnOnCreatedThatThrowsIsAnUploadExceptionWithTheVideoId(): void
    {
        $e = self::uploadFailure(fn () => $this->client($this->api(4, 4))->uploadFile(
            $this->file('lesson.mp4', random_bytes(4)),
            'x',
            onCreated: static function (): void {
                throw new \RuntimeException('database down');
            },
        ));
        self::assertSame('database down', $e->getPrevious()?->getMessage());
        self::assertSame([], $this->storage->requests());
    }

    public function testAnOnProgressThatThrowsStopsTheUploadThePartsSentStay(): void
    {
        $api = $this->api(12, 4);
        $e = self::uploadFailure(fn () => $this->client($api)->uploadFile(
            $this->file('lesson.mp4', random_bytes(12)),
            'x',
            concurrency: 1,
            onProgress: static function (): void {
                throw new \RuntimeException('progress bar broke');
            },
        ));
        self::assertSame('progress bar broke', $e->getPrevious()?->getMessage());
        self::assertCount(1, $this->storage->requests());
        self::assertSame([], $api->calls('/upload/complete'));
    }

    public function testThePartsInFlightGoOnWhileTheClientWaitsOutA503ForAddresses(): void
    {
        // 12 parts, two at a time, addresses 8 at a time. The request for parts 9 to 12 gets a 503 with Retry-After: 2
        // first. Part 8, in flight, ends during those 2 seconds.
        $log = [];
        $calls = 0;
        $api = null;
        $api = $this->api(48, 4, parts: function (int $from, int $to) use (&$log, &$calls, &$api): Answer {
            if ($from === 9 && $calls++ === 0) {
                $log[] = '503';
                return Fixtures::json(503, ['error' => ['code' => 'unavailable', 'message' => 'Busy.']], ['retry-after' => '2']);
            }
            $log[] = "addresses {$from}-{$to}";
            return Fixtures::json(200, ['data' => array_map(
                static fn (int $n): array => ['part_number' => $n, 'url' => $api?->partUrl($n)],
                range($from, $to),
            )]);
        });
        $putter = new FakePutter(static function (int $n, int $attempt, string $url, string $bytes) use (&$log): PutResult {
            $log[] = "part {$n} ended";
            return FakePutter::ok($n, $bytes);
        });
        $clock = new FakeClock();
        $octa = new OctaVideo(Fixtures::LIBRARY_ID, Fixtures::API_KEY, runtime: new Runtime($api, $clock, static fn () => $putter));

        $video = $octa->uploadFile($this->file('lesson.mp4', random_bytes(48)), 'x', concurrency: 2);

        self::assertSame('QUEUED', $video->status);
        $at = (int) array_search('503', $log, true);
        self::assertSame(['503', 'part 8 ended', 'addresses 9-12', 'part 9 ended'], array_slice($log, $at, 4));
        self::assertSame([2.0], $clock->sleeps);
    }

    public function testStoragesRefusalIsAnUploadExceptionWithStoragesCodeThatNeverShowsTheAddress(): void
    {
        $api = $this->api(4, 4, '/put/refuse-early');
        $e = self::uploadFailure(fn () => $this->client($api)->uploadFile($this->file('lesson.mp4', random_bytes(4)), 'x'));
        $storage = $e->getPrevious();
        self::assertInstanceOf(StorageException::class, $storage);
        self::assertSame([403, 'AccessDenied', 1], [$storage->status, $storage->errorCode, $storage->partNumber]);
        // A 403 means an old address: each try asked for a fresh one.
        self::assertCount(3, $this->storage->requests());
        self::assertCount(3, $api->calls('/upload/parts'));
        self::assertSame([], $api->calls('/upload/complete'));
    }

    public function testStorageRefusingABigPartBeforeReadingItThenClosingItsAnswerDecides(): void
    {
        // 32 MiB: far more than the sockets' buffers, so cURL is still sending when storage answers and hangs up.
        $size = 32 * 1024 * 1024;
        $path = "{$this->dir}/big.mp4";
        $handle = fopen($path, 'wb');
        self::assertIsResource($handle);
        ftruncate($handle, $size);
        fclose($handle);
        // Under load, and often on Linux, the closed connection takes the answer with it. Then it's a lost connection,
        // and the engine's next try asks for a fresh address. So: up to 20 uploads, until one gets the answer. Never
        // getting it is a failure.
        for ($i = 0; $i < 20; $i++) {
            $e = self::uploadFailure(fn () => $this->client($this->api($size, $size, '/put/refuse-early'), maxRetries: 0)->uploadFile($path, 'x'));
            $cause = $e->getPrevious();
            if (!$cause instanceof ConnectionException) {
                break;
            }
        }
        self::assertInstanceOf(StorageException::class, $cause, (string) $cause?->getMessage());
        self::assertSame([403, 'AccessDenied'], [$cause->status, $cause->errorCode]);
    }

    public function testStoragesRefusalCutOffAfterItsHeadersStillDecidesA200CutOffDoesNot(): void
    {
        $path = $this->file('lesson.mp4', random_bytes(4));
        $upload = fn (int $status) => self::uploadFailure(
            fn () => $this->client($this->api(4, 4, "/put/cut/{$status}"), maxRetries: 0)->uploadFile($path, 'x'),
        )->getPrevious();
        $refusal = $upload(403);
        self::assertInstanceOf(StorageException::class, $refusal, (string) $refusal?->getMessage());
        self::assertSame([403, 'AccessDenied'], [$refusal->status, $refusal->errorCode]);
        self::assertInstanceOf(ConnectionException::class, $upload(200));
    }

    public function testNoAnswerFromStorageIsATimeoutExceptionAfterPartTimeoutWithoutTheAddress(): void
    {
        $started = microtime(true);
        $e = self::uploadFailure(fn () => $this->client($this->api(4, 4, '/put/hang'), maxRetries: 0)
            ->uploadFile($this->file('lesson.mp4', random_bytes(4)), 'x', partTimeout: 0.5));
        $timeout = $e->getPrevious();
        self::assertInstanceOf(TimeoutException::class, $timeout, (string) $timeout?->getMessage());
        self::assertStringContainsString('Part 1: no answer from storage within 0.5 s', $timeout->getMessage());
        self::assertLessThan(5.0, microtime(true) - $started);
    }

    public function testStorageUnreachableIsAConnectionExceptionWithoutTheAddress(): void
    {
        $api = new FakeApi(4, 4, 'http://127.0.0.1:' . TestServer::closedPort() . '/put/ok');
        $e = self::uploadFailure(fn () => $this->client($api, maxRetries: 0)->uploadFile($this->file('lesson.mp4', random_bytes(4)), 'x'));
        $connection = $e->getPrevious();
        self::assertInstanceOf(ConnectionException::class, $connection);
        self::assertNotInstanceOf(TimeoutException::class, $connection);
        self::assertStringContainsString("Part 1: couldn't reach storage (cURL error 7", $connection->getMessage());
    }

    public function testA200WithoutAnEtagIsAStorageExceptionCompleteWouldNeedIt(): void
    {
        $api = $this->api(4, 4, '/put/no-etag');
        $e = self::uploadFailure(fn () => $this->client($api)->uploadFile($this->file('lesson.mp4', random_bytes(4)), 'x'));
        $storage = $e->getPrevious();
        self::assertInstanceOf(StorageException::class, $storage);
        self::assertSame([200, 'NoETag'], [$storage->status, $storage->errorCode]);
        self::assertSame([], $api->calls('/upload/complete'));
    }

    public function testAFileThatGotShorterWhileUploadingStopsIt(): void
    {
        $path = $this->file('lesson.mp4', random_bytes(10));
        $e = self::uploadFailure(fn () => $this->client($this->api(10, 4))->uploadFile(
            $path,
            'x',
            concurrency: 1,
            onCreated: static function () use ($path): void {
                file_put_contents($path, random_bytes(6)); // cut after its size was read
            },
        ));
        self::assertInstanceOf(InvalidArgumentException::class, $e->getPrevious());
        self::assertSame('The file got shorter while it was uploading.', $e->getPrevious()->getMessage());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedPartUrls(): iterable
    {
        $url = 'http://127.0.0.1:9/put/ok/bucket/key?partNumber=1&X-Amz-Signature=' . FakeApi::SIGNATURE;
        yield 'a field of the wrong type' => [['data' => [['part_number' => '1', 'url' => $url]]]];
        yield 'no data' => [['urls' => [['part_number' => 1, 'url' => $url]]]];
        yield 'not a URL' => [['data' => [['part_number' => 1, 'url' => "not an address {$url}"]]]];
        yield 'not http(s)' => [['data' => [['part_number' => 1, 'url' => str_replace('http:', 'ftp:', $url)]]]];
    }

    /** @param array<string, mixed> $answer */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedPartUrls')]
    public function testAMalformedAnswerForPartAddressesNeverShowsThem(array $answer): void
    {
        $api = $this->api(4, 4, parts: static fn (): \OctaVideo\Internal\Answer => Fixtures::json(200, $answer));
        $e = self::uploadFailure(fn () => $this->client($api)->uploadFile($this->file('lesson.mp4', random_bytes(4)), 'x'));
        $api_error = $e->getPrevious();
        self::assertInstanceOf(ApiException::class, $api_error);
        self::assertSame('unexpected_response', $api_error->errorCode);
        self::assertNull($api_error->body);
        self::assertSame([], $this->storage->requests());
        // Not retried: it's the API's answer, not a lost one.
        self::assertCount(1, $api->calls('/upload/parts'));
    }

    public function testResumeUploadSendsOnlyWhatStorageLacksFromTheSameFile(): void
    {
        $bytes = random_bytes(10);
        $api = $this->api(10, 4, progress: static fn () => Fixtures::json(200, ['data' => [
            'video_id' => FakeApi::VIDEO_ID,
            'status' => 'UPLOADING',
            'declared_size_bytes' => 10,
            'part_size_bytes' => 4,
            'part_count' => 3,
            'uploaded_bytes' => 4,
            'uploaded_part_count' => 1,
            'progress_percent' => 40,
            'parts' => [['part_number' => 2, 'etag' => '"kept-2"', 'size_bytes' => 4]],
            'missing_parts' => [1, 3],
        ]]));
        $events = [];
        $video = $this->client($api)->resumeUpload(
            FakeApi::VIDEO_ID,
            $this->file('lesson.mp4', $bytes),
            onProgress: static function (UploadProgressEvent $event) use (&$events): void {
                $events[] = $event;
            },
        );

        self::assertSame('QUEUED', $video->status);
        $expected = self::slices($bytes, 4);
        $puts = $this->puts();
        self::assertSame([1, 3], array_keys($puts));
        self::assertSame([md5($expected[0]), md5($expected[2])], array_column($puts, 'md5'));
        self::assertSame(['parts' => [
            ['part_number' => 1, 'etag' => '"' . md5($expected[0]) . '"'],
            ['part_number' => 2, 'etag' => '"kept-2"'],
            ['part_number' => 3, 'etag' => '"' . md5($expected[2]) . '"'],
        ]], $api->calls('/upload/complete')[0]->json());
        // Progress counts the parts storage already had.
        self::assertSame([10, 3], [end($events)->uploadedBytes, end($events)->uploadedParts]);
    }

    public function testResumeUploadOfAnUploadAlreadyCompleteReturnsItsVideoSendingNothing(): void
    {
        $api = $this->api(64, 4, progress: static fn () => Fixtures::answer(Fixtures::video('upload-progress-complete')));
        $video = $this->client($api)->resumeUpload(FakeApi::VIDEO_ID, $this->file('lesson.mp4', random_bytes(64)));
        self::assertSame('QUEUED', $video->status);
        self::assertSame([], $this->storage->requests());
        self::assertSame('/v1/' . Fixtures::LIBRARY_ID . '/videos/' . FakeApi::VIDEO_ID, end($api->seen)->path());
    }

    public function testResumeUploadOfACancelledUploadIsAConflictException(): void
    {
        $api = $this->api(64, 4, progress: static fn () => Fixtures::answer(Fixtures::video('upload-progress-cancelled')));
        try {
            $this->client($api)->resumeUpload(FakeApi::VIDEO_ID, $this->file('lesson.mp4', random_bytes(64)));
            self::fail('No exception.');
        } catch (ConflictException $e) {
            self::assertSame('upload_closed', $e->errorCode);
        }
        self::assertSame([], $this->storage->requests());
    }

    public function testResumeUploadRefusesAnotherFileOrABadIdBeforeSendingAnything(): void
    {
        $api = $this->api(64, 4, progress: static fn () => Fixtures::answer(Fixtures::video('upload-progress-empty')));
        $octa = $this->client($api);
        try {
            $octa->resumeUpload(FakeApi::VIDEO_ID, $this->file('short.mp4', random_bytes(63)));
            self::fail('Accepted a file of another size.');
        } catch (InvalidArgumentException $e) {
            self::assertMatchesRegularExpression('/63 bytes.*declared 64/s', $e->getMessage());
        }
        $calls = count($api->seen);
        foreach (['..', '.', ' '] as $id) {
            try {
                $octa->resumeUpload($id, $this->file('lesson.mp4', random_bytes(64)));
                self::fail("Accepted the ID '{$id}'.");
            } catch (InvalidArgumentException) {
            }
        }
        self::assertCount($calls, $api->seen);
        self::assertSame([], $this->storage->requests());
    }
}
