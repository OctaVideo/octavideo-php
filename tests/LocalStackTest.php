<?php

declare(strict_types=1);

namespace OctaVideo\Tests;

use OctaVideo\Exception\AuthenticationException;
use OctaVideo\Exception\BadRequestException;
use OctaVideo\Exception\ConflictException;
use OctaVideo\Exception\NotFoundException;
use OctaVideo\Exception\UploadException;
use OctaVideo\OctaVideo;
use OctaVideo\Upload;
use OctaVideo\UploadProgressEvent;
use OctaVideo\Video;
use PHPUnit\Framework\TestCase;

/**
 * Against a LOCAL octavideo-api stack only: set OCTAVIDEO_TEST_SEED to the JSON that a throwaway local account's seed
 * wrote ({ api_url, library, ready_video, uploading_video, api_key }). Skipped otherwise. Never production: each run
 * creates OTPs. OCTAVIDEO_TEST_UPLOADS=1 also uploads files (about 150 MiB a run): only when the local API's storage is
 * a local S3 store, never a shared bucket.
 */
final class LocalStackTest extends TestCase
{
    private const THREE_PARTS = 33 * 1024 * 1024; // 16 MiB, 16 MiB and 1 MiB

    /** @var array{api_url: string, library: string, ready_video: string, uploading_video: string, api_key: string} */
    private array $seed;
    private OctaVideo $octa;

    protected function setUp(): void
    {
        $path = getenv('OCTAVIDEO_TEST_SEED');
        if ($path === false || $path === '') {
            self::markTestSkipped('OCTAVIDEO_TEST_SEED is not set');
        }
        /** @var array{api_url: string, library: string, ready_video: string, uploading_video: string, api_key: string} $seed */
        $seed = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        // The host, not a prefix: http://localhost.example.com or http://127.0.0.1@host would pass a prefix check.
        $url = parse_url($seed['api_url']);
        if (($url['scheme'] ?? '') !== 'http' || !in_array($url['host'] ?? '', ['localhost', '127.0.0.1'], true) || isset($url['user'])) {
            throw new \RuntimeException("Local stack only, not {$seed['api_url']}");
        }
        $this->seed = $seed;
        $this->octa = new OctaVideo($seed['library'], $seed['api_key'], apiUrl: $seed['api_url']);
    }

    private function uploads(): void
    {
        if (getenv('OCTAVIDEO_TEST_UPLOADS') !== '1') {
            self::markTestSkipped('OCTAVIDEO_TEST_UPLOADS is not 1');
        }
    }

    public function testCreatesAnOtpThatExpiresAfterTheTtl(): void
    {
        $before = microtime(true);
        $otp = $this->octa->createOtp($this->seed['ready_video'], ttl: 120, watermark: 'sdk test');
        self::assertSame($this->seed['ready_video'], $otp->videoId);
        self::assertMatchesRegularExpression('/^[A-Z0-9]{20,}$/', $otp->otp);
        $seconds = (float) $otp->expiresAt->format('U.u') - $before;
        self::assertGreaterThan(110, $seconds);
        self::assertLessThan(130, $seconds);
        self::assertStringEndsWith('/embed/' . $this->seed['ready_video'] . '?otp=' . $otp->otp, $this->octa->embedUrl($otp));
    }

    /** The API ignores a field it doesn't know, so an OTP that's created proves nothing: these refusals name the fields. */
    public function testLimitsAViewersScreens(): void
    {
        $video = $this->seed['ready_video'];
        $this->octa->createOtp($video, userId: 'student-42', maxScreens: 10);
        $this->octa->createOtp($video, userId: 42);
        $refused = function (string|int|null $userId, ?int $maxScreens) use ($video): array {
            try {
                $this->octa->createOtp($video, userId: $userId, maxScreens: $maxScreens);
            } catch (BadRequestException $e) {
                return array_map(static fn ($field) => "{$field->field} {$field->code}", $e->fields);
            }
            self::fail('No exception.');
        };
        self::assertSame(['user_id required_with'], $refused(null, 2));
        self::assertSame(['user_id min'], $refused('', null));
        self::assertSame(['max_screens min'], $refused('student-42', 0));
        self::assertSame(['max_screens max'], $refused('student-42', 11));
    }

    public function testRefusesAVideoThatIsStillUploading(): void
    {
        try {
            $this->octa->createOtp($this->seed['uploading_video']);
            self::fail('No exception.');
        } catch (ConflictException $e) {
            self::assertSame('video_not_ready', $e->errorCode);
        }
    }

    public function testRefusesAWrongKey(): void
    {
        $wrong = new OctaVideo($this->seed['library'], 'ovk_wrong', apiUrl: $this->seed['api_url']);
        try {
            $wrong->createOtp($this->seed['ready_video']);
            self::fail('No exception.');
        } catch (AuthenticationException $e) {
            self::assertSame('invalid_api_key', $e->errorCode);
        }
    }

    public function testListsVideosByIdAndReadsOne(): void
    {
        $ids = [$this->seed['ready_video'], $this->seed['uploading_video']];
        $covers = [];
        foreach ($this->octa->listVideos(ids: $ids)->videos as $v) {
            $covers[$v->id] = $v->posterUrl;
        }
        $listed = array_keys($covers);
        sort($listed);
        sort($ids);
        self::assertSame($ids, $listed);
        $ready = $this->octa->getVideo($this->seed['ready_video']);
        self::assertSame('READY', $ready->status);
        self::assertStringEndsWith("/{$ready->id}/poster/1.jpg", (string) $ready->posterUrl);
        self::assertSame($ready->posterUrl, $covers[$ready->id]);
        self::assertNull($covers[$this->seed['uploading_video']]);
        $this->expectException(NotFoundException::class);
        $this->octa->getVideo('00000000-0000-4000-8000-000000000000');
    }

    /** A file of random bytes on disk, a MiB at a time. */
    private static function randomFile(int $size): string
    {
        $path = tempnam(sys_get_temp_dir(), 'octa-php-');
        self::assertIsString($path);
        $file = fopen($path, 'wb');
        self::assertIsResource($file);
        for ($written = 0; $written < $size; $written += 1024 * 1024) {
            fwrite($file, random_bytes(1024 * 1024));
        }
        fclose($file);
        return $path;
    }

    public function testUploadsASmallFileWhichIsThenQueuedWithItsSize(): void
    {
        $this->uploads();
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, random_bytes(64));
        $video = $this->octa->uploadFile($stream, 'SDK test (PHP): small');
        self::assertSame('QUEUED', $video->status);
        self::assertSame(64, $video->sourceSizeBytes);
        self::assertEquals(100, $this->octa->getUploadProgress($video->id)->progressPercent);
        self::assertSame([$video->id], array_map(static fn ($v) => $v->id, $this->octa->listVideos(ids: [$video->id])->videos));
    }

    public function testResumesAnUploadThatStoppedAfterItsFirstPartSendingOnlyTheRest(): void
    {
        $this->uploads();
        $size = self::THREE_PARTS;
        $path = self::randomFile($size);
        try {
            $videoId = '';
            try {
                $this->octa->uploadFile(
                    $path,
                    'SDK test (PHP): resumed',
                    concurrency: 2,
                    onCreated: static function (Upload $upload) use (&$videoId): void {
                        $videoId = $upload->id;
                        self::assertSame(3, $upload->partCount);
                    },
                    onProgress: static function (): void {
                        throw new \RuntimeException('stop after the first part');
                    },
                );
                self::fail('No exception.');
            } catch (UploadException $e) {
                self::assertSame($videoId, $e->videoId);
            }
            $stopped = $this->octa->getUploadProgress($videoId);
            self::assertSame('UPLOADING', $stopped->status);
            self::assertGreaterThanOrEqual(1, $stopped->uploadedPartCount);
            self::assertLessThan(3, $stopped->uploadedPartCount);

            $events = [];
            $video = $this->octa->resumeUpload($videoId, $path, onProgress: static function (UploadProgressEvent $e) use (&$events): void {
                $events[] = $e;
            });
            self::assertSame('QUEUED', $video->status);
            self::assertSame($size, $video->sourceSizeBytes);
            self::assertCount(3 - $stopped->uploadedPartCount, $events);
            self::assertSame($size, end($events)->uploadedBytes);
        } finally {
            unlink($path);
        }
    }

    public function testUploadFileAgainContinuesByItselfForAwkwardTitlesTooAndNeverWithAnotherFile(): void
    {
        $this->uploads();
        $title = '100%_off \\ "Lesson" درس \'ü\' ' . bin2hex(random_bytes(8));
        $path = self::randomFile(self::THREE_PARTS);
        $other = "{$path}-other";
        $stop = function () use ($path, $title): string {
            try {
                $this->octa->uploadFile($path, $title, concurrency: 1, onProgress: static fn () => throw new \RuntimeException('stop after the first part'));
            } catch (UploadException $e) {
                return $e->videoId;
            }
            self::fail('No exception.');
        };
        try {
            $first = $stop();
            copy($path, $other);
            $file = fopen($other, 'r+b');
            self::assertIsResource($file);
            $byte = (string) fread($file, 1);
            rewind($file);
            fwrite($file, $byte ^ "\x01");
            fclose($file);
            self::assertNotSame($first, $this->octa->uploadFile($other, $title)->id);

            $created = [];
            $parts = 0;
            $video = $this->octa->uploadFile(
                $path,
                $title,
                onCreated: static function (Upload $upload) use (&$created): void {
                    $created[] = [$upload->id, $upload->partCount];
                },
                onProgress: static function () use (&$parts): void {
                    $parts++;
                },
            );
            self::assertSame([$first, 'QUEUED', self::THREE_PARTS], [$video->id, $video->status, $video->sourceSizeBytes]);
            self::assertSame([[$first, 3]], $created);
            self::assertSame(2, $parts);

            // Complete: the same call is a new video, and so is one whose upload was cancelled.
            $cancelled = $stop();
            self::assertNotSame($first, $cancelled);
            $this->octa->abortUpload($cancelled);
            self::assertNotContains($this->octa->uploadFile($path, $title)->id, [$first, $cancelled]);
        } finally {
            foreach ([$path, $other] as $made) {
                if (is_file($made)) {
                    unlink($made);
                }
            }
        }
    }

    public function testAnswersAPagesUploadFromStartToCompleteAndRefusesAnotherUser(): void
    {
        $this->uploads();
        $uploaded = [];
        $post = function (array $body, int $userId = 7) use (&$uploaded): array {
            $answer = $this->octa->handleUpload(
                json_encode($body, JSON_THROW_ON_ERROR),
                userId: $userId,
                onUploaded: static function (Video $video) use (&$uploaded): void {
                    $uploaded[] = $video->id;
                },
            );
            /** @var array<string, mixed> */
            return json_decode(json_encode($answer, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        };
        $start = $post(['action' => 'start', 'sizeBytes' => 64, 'title' => 'SDK test (PHP): one route']);
        self::assertSame([1], array_column($start['partUrls'], 'partNumber'));
        $upload = $start['upload'];
        self::assertSame('upload_incomplete', $post(['action' => 'complete', 'upload' => $upload])['error']['code'] ?? null);
        self::assertSame('invalid_upload', $post(['action' => 'continue', 'upload' => $upload], 8)['error']['code'] ?? null);

        // What the page does: the part's bytes to its address, nothing else.
        $put = curl_init($start['partUrls'][0]['url']);
        self::assertNotFalse($put);
        curl_setopt_array($put, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => random_bytes(64),
            CURLOPT_HTTPHEADER => ['Content-Type:', 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
        ]);
        curl_exec($put);
        self::assertSame(200, curl_getinfo($put, CURLINFO_RESPONSE_CODE));

        $again = $post(['action' => 'continue', 'upload' => $upload]);
        self::assertSame([[], [1]], [$again['partUrls'], array_column($again['uploadedParts'], 'partNumber')]);
        self::assertSame(['videoId' => $start['videoId'], 'status' => 'QUEUED'], $post(['action' => 'complete', 'upload' => $upload]));
        self::assertSame($start['videoId'], $post(['action' => 'complete', 'upload' => $upload])['videoId'] ?? null);
        self::assertSame([$start['videoId'], $start['videoId']], $uploaded);
        self::assertSame('upload_closed', $post(['action' => 'cancel', 'upload' => $upload])['error']['code'] ?? null);
    }

    public function testStartsAndContinuesAnUploadForTheBrowserThenCancelsIt(): void
    {
        $this->uploads();
        $start = $this->octa->startUpload('SDK test (PHP): browser', 40 * 1024 * 1024);
        self::assertSame([3, [1, 2, 3], []], [$start->partCount, array_map(static fn ($p) => $p->partNumber, $start->partUrls), $start->uploadedParts]);
        $again = $this->octa->continueUpload($start->videoId);
        self::assertSame([1, 2, 3], array_map(static fn ($p) => $p->partNumber, $again->partUrls));
        $json = json_decode((string) json_encode($again), true);
        self::assertIsArray($json);
        self::assertSame(['videoId', 'status', 'declaredSizeBytes', 'partSizeBytes', 'partCount', 'partUrls', 'uploadedParts'], array_keys($json));
        $this->octa->abortUpload($start->videoId);
    }

    public function testCancelsAnUploadFailedCancelledOutOfTheListAndClosedToResume(): void
    {
        $this->uploads();
        $upload = $this->octa->createUpload('SDK test (PHP): cancelled', 64);
        $this->octa->abortUpload($upload->id);
        $this->octa->abortUpload($upload->id);
        $video = $this->octa->getVideo($upload->id);
        self::assertSame(['FAILED', 'CANCELLED'], [$video->status, $video->error]);
        self::assertSame([], $this->octa->listVideos(ids: [$upload->id])->videos);
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, str_repeat("\0", 64));
        try {
            $this->octa->resumeUpload($upload->id, $stream);
            self::fail('No exception.');
        } catch (ConflictException $e) {
            self::assertSame('upload_closed', $e->errorCode);
        }
    }
}
