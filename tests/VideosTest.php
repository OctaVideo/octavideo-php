<?php

declare(strict_types=1);

namespace OctaVideo\Tests;

use OctaVideo\CompletedPart;
use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\AuthenticationException;
use OctaVideo\Exception\BadRequestException;
use OctaVideo\Exception\ConflictException;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Exception\NotFoundException;
use OctaVideo\Internal\Answer;
use OctaVideo\Internal\TransportFailure;
use OctaVideo\Tests\Support\ClientTestCase;
use OctaVideo\Tests\Support\FakeTransport;
use OctaVideo\Tests\Support\Fixtures;
use OctaVideo\Tests\Support\SeenRequest;
use OctaVideo\Upload;
use OctaVideo\Video;
use OctaVideo\VideoDetails;
use OctaVideo\VideoStatus;

/**
 * The customer API's video and upload routes, replayed from fixtures/videos: the real API's answers, recorded on a
 * local stack by scripts/capture-video-fixtures.py. Each test checks the request the SDK sends against the recorded
 * one, then what it makes of the answer.
 */
final class VideosTest extends ClientTestCase
{
    private const MIB16 = 16 * 1024 * 1024;

    /** Checks that the SDK sent the request the fixture recorded. @param array<string, mixed> $f */
    private static function assertSent(SeenRequest $seen, array $f, ?string $videoId = null): void
    {
        $request = Fixtures::request($f);
        $path = str_replace('{library_id}', Fixtures::LIBRARY_ID, (string) $request['path']);
        if ($videoId !== null) {
            $path = str_replace('{video_id}', $videoId, $path);
        }
        self::assertSame($request['method'], $seen->method);
        self::assertStringStartsWith('https://api.octavideo.tech/', $seen->url);
        self::assertSame($path, $seen->path());
        $pairs = [];
        foreach (is_array($request['query']) ? $request['query'] : [] as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                $pairs[] = [(string) $name, is_scalar($one) ? (string) $one : ''];
            }
        }
        sort($pairs);
        self::assertSame($pairs, $seen->queryPairs());
        self::assertSame('Bearer ' . Fixtures::API_KEY, $seen->header('authorization'));
        self::assertSame($request['body'], $seen->json());
        self::assertSame($request['body'] === null ? null : 'application/json', $seen->header('content-type'));
    }

    /** The video ID a fixture was recorded with (its answer's, or the progress's). @param array<string, mixed> $f */
    private static function idOf(array $f): string
    {
        $data = Fixtures::data($f);
        return (string) ($data['id'] ?? $data['video_id']);
    }

    /** Checks a Video against the recorded answer's fields. @param array<string, mixed> $data */
    private static function assertVideo(array $data, Video $v): void
    {
        self::assertSame($data['id'], $v->id);
        self::assertSame($data['library_id'], $v->libraryId);
        self::assertSame($data['collection_id'], $v->collectionId);
        self::assertSame($data['title'], $v->title);
        self::assertSame($data['description'], $v->description);
        self::assertSame($data['status'], $v->status);
        self::assertSame($data['declared_size_bytes'], $v->declaredSizeBytes);
        self::assertSame($data['source_size_bytes'], $v->sourceSizeBytes);
        self::assertEquals(new \DateTimeImmutable((string) $data['created_at']), $v->createdAt);
    }

    // ---- createUpload ----------------------------------------------------------------------------------------------

    public function testCreateUploadSendsTheRequestTheApiDocumentsAndReadsTheUpload(): void
    {
        $f = Fixtures::video('create-upload');
        $transport = new FakeTransport(Fixtures::answer($f));
        $upload = $this->client($transport)->createUpload('SDK fixture', 64, description: 'A 64-byte test file.');

        self::assertSent($transport->last(), $f);
        self::assertInstanceOf(Upload::class, $upload);
        self::assertVideo(Fixtures::data($f), $upload);
        self::assertSame(16_777_216, $upload->partSizeBytes);
        self::assertSame(1, $upload->partCount);
    }

    public function testCreateUploadRefusesASizeOver5GbNamingTheField(): void
    {
        $f = Fixtures::video('create-upload-too-large');
        $transport = new FakeTransport(Fixtures::answer($f));
        $e = self::thrown(BadRequestException::class, fn () => $this->client($transport)->createUpload('Too large', 5_000_000_001));
        self::assertSent($transport->last(), $f);
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('validation_failed', $e->errorCode);
        self::assertSame(['size_bytes'], array_map(static fn ($x) => $x->field, $e->fields));
    }

    public function testCreateUploadRefusesAnEmptyTitleAndASizeOf0(): void
    {
        $f = Fixtures::video('create-upload-invalid');
        $transport = new FakeTransport(Fixtures::answer($f));
        $e = self::thrown(BadRequestException::class, fn () => $this->client($transport)->createUpload('', 0));
        self::assertSent($transport->last(), $f);
        self::assertInstanceOf(ApiException::class, $e);
        $fields = array_map(static fn ($x) => $x->field, $e->fields);
        sort($fields);
        self::assertSame(['size_bytes', 'title'], $fields);
    }

    public function testCreateUploadIsntRetriedAfterALostConnectionTheVideoMayExistAlready(): void
    {
        $transport = new FakeTransport(new TransportFailure(false, 'cURL error 56: Recv failure'));
        self::thrown(\OctaVideo\Exception\ConnectionException::class, fn () => $this->client($transport)->createUpload('x', 1));
        self::assertCount(1, $transport->seen);
    }

    public function testCreateUploadIsntRetriedAfterA502Either(): void
    {
        $transport = new FakeTransport(Fixtures::json(502, ['error' => ['code' => 'bad_gateway', 'message' => 'Bad gateway.']]));
        self::thrown(\OctaVideo\Exception\InternalServerException::class, fn () => $this->client($transport)->createUpload('x', 1));
        self::assertCount(1, $transport->seen);
    }

    public function testCreateUploadIsRetriedAfterA429TheApiRefusedItBeforeDoingAnything(): void
    {
        $limited = Fixtures::json(429, ['error' => ['code' => 'rate_limited', 'message' => 'Slow down.']], ['retry-after' => '1']);
        $transport = new FakeTransport($limited, Fixtures::answer(Fixtures::video('create-upload')));
        $upload = $this->client($transport)->createUpload('SDK fixture', 64, description: 'A 64-byte test file.');
        self::assertCount(2, $transport->seen);
        self::assertSame([1.0], $this->clock->sleeps);
        self::assertSame(self::idOf(Fixtures::video('create-upload')), $upload->id);
    }

    public function testCreateUploadSendsTheCollectionAndRefusesTextThatIsntUtf8(): void
    {
        $transport = new FakeTransport(Fixtures::answer(Fixtures::video('create-upload')));
        $this->client($transport)->createUpload('Lesson', 10, collectionId: 'c1');
        self::assertSame(['title' => 'Lesson', 'size_bytes' => 10, 'collection_id' => 'c1'], $transport->last()->json());

        $none = new FakeTransport();
        $e = self::thrown(InvalidArgumentException::class, fn () => $this->client($none)->createUpload("caf\xe9", 10));
        self::assertStringContainsString('UTF-8', $e->getMessage());
        self::assertCount(0, $none->seen);
    }

    // ---- getVideo --------------------------------------------------------------------------------------------------

    public function testGetVideoReadsAVideoWhileItUploadsWithHowItsUploadIsSplit(): void
    {
        $f = Fixtures::video('video-uploading');
        $id = self::idOf($f);
        $transport = new FakeTransport(Fixtures::answer($f));
        $v = $this->client($transport)->getVideo($id);

        self::assertSent($transport->last(), $f, $id);
        self::assertVideo(Fixtures::data($f), $v);
        self::assertNull($v->error);
        self::assertNull($v->durationSeconds);
        self::assertNull($v->posterUrl);
        self::assertSame('NONE', $v->transcriptStatus);
        self::assertSame([], $v->chapters);
        self::assertSame([], $v->renditions);
        self::assertSame(16_777_216, $v->partSizeBytes);
        self::assertSame(1, $v->partCount);
    }

    public function testGetVideoReadsAReadyVideoWithoutTheUploadFields(): void
    {
        $f = Fixtures::video('video-ready');
        $id = self::idOf($f);
        $transport = new FakeTransport(Fixtures::answer($f));
        $v = $this->client($transport)->getVideo($id);

        self::assertSent($transport->last(), $f, $id);
        self::assertSame(VideoStatus::READY, $v->status);
        self::assertNull($v->partSizeBytes);
        self::assertNull($v->partCount);
        $json = json_decode((string) json_encode($v), true);
        self::assertIsArray($json);
        self::assertArrayNotHasKey('partSizeBytes', $json);
        self::assertArrayNotHasKey('partCount', $json);
    }

    public function testGetVideoReadsAVideosCover(): void
    {
        $f = Fixtures::video('video-cover');
        $id = self::idOf($f);
        $transport = new FakeTransport(Fixtures::answer($f));
        $v = $this->client($transport)->getVideo($id);

        self::assertSent($transport->last(), $f, $id);
        self::assertMatchesRegularExpression('~^https://cdn\.octavideo\.tech/p/l/.+/poster/1\.jpg$~', (string) $v->posterUrl);
        self::assertSame(Fixtures::data($f)['poster_url'], $v->posterUrl);
        self::assertSame(1480, $v->durationSeconds);
        self::assertNull($v->partCount);
        $json = json_decode((string) json_encode($v), true);
        self::assertIsArray($json);
        self::assertSame($v->posterUrl, $json['posterUrl']);
    }

    public function testACoverThatIsNullOrMissingReadsAsNullAndOneThatIsNoStringIsRefused(): void
    {
        $data = Fixtures::data(Fixtures::video('video-cover'));
        $without = $data;
        unset($without['poster_url']);
        foreach ([['poster_url' => null] + $data, $without] as $answer) {
            $v = $this->client(new FakeTransport(Fixtures::json(200, ['data' => $answer])))->getVideo('x');
            self::assertNull($v->posterUrl);
        }
        $transport = new FakeTransport(Fixtures::json(200, ['data' => ['poster_url' => 1] + $data]));
        $e = self::thrown(ApiException::class, fn () => $this->client($transport)->getVideo('x'));
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('unexpected_response', $e->errorCode);
        self::assertStringContainsString('poster_url', $e->getMessage());
    }

    public function testAVideoSerializedBeforeCoversReadsWithNone(): void
    {
        $f = Fixtures::video('video-cover');
        $list = Fixtures::video('list-cover');
        $details = $this->client(new FakeTransport(Fixtures::answer($f)))->getVideo('x');
        $item = $this->client(new FakeTransport(Fixtures::answer($list)))->listVideos()->videos[0];
        foreach ([$details, $item] as $video) {
            // What 0.1.0 wrote: the same object, with one property fewer.
            $cover = 's:9:"posterUrl";' . serialize($video->posterUrl);
            $old = str_replace($cover, '', serialize($video), $removed);
            self::assertSame(1, $removed);
            $count = count(get_object_vars($video));
            $old = preg_replace('/^(O:\d+:"[^"]+":)' . $count . ':/', '${1}' . ($count - 1) . ':', $old, 1, $counted);
            self::assertSame(1, $counted);

            $read = unserialize((string) $old);
            self::assertInstanceOf($video::class, $read);
            self::assertNull($read->posterUrl);
            self::assertSame($video->id, $read->id);
            self::assertStringContainsString('"posterUrl":null', (string) json_encode($read));
            self::assertEquals($video, unserialize(serialize($video)));
        }
    }

    public function testGetVideoReadsACancelledUploadFailedCancelled(): void
    {
        $f = Fixtures::video('video-cancelled');
        $v = $this->client(new FakeTransport(Fixtures::answer($f)))->getVideo(self::idOf($f));
        self::assertSame(VideoStatus::FAILED, $v->status);
        self::assertSame('CANCELLED', $v->error);
    }

    public function testGetVideoReadsRenditionsAndChaptersAndDropsAMalformedChapter(): void
    {
        // Made from the recorded READY video: the local stack has no worker, so no recorded video has renditions.
        $data = [
            ...Fixtures::data(Fixtures::video('video-ready')),
            'duration_s' => 61.5,
            'chapters' => [['start_seconds' => 0, 'title' => 'Intro'], ['start_seconds' => 'late'], ['start_seconds' => 30, 'title' => 'Main']],
            'renditions' => [
                ['resolution' => '720p', 'codec' => 'h264', 'bitrate_kbps' => 2500, 'size_bytes' => 1_000_000],
                ['resolution' => '360p', 'codec' => 'h264', 'bitrate_kbps' => 800, 'size_bytes' => null],
            ],
        ];
        $v = $this->client(new FakeTransport(Fixtures::json(200, ['data' => $data])))->getVideo('x');
        self::assertSame(61.5, $v->durationSeconds);
        self::assertSame('[{"startSeconds":0,"title":"Intro"},{"startSeconds":30,"title":"Main"}]', json_encode($v->chapters));
        self::assertSame(
            '[{"resolution":"720p","codec":"h264","bitrateKbps":2500,"sizeBytes":1000000},'
                . '{"resolution":"360p","codec":"h264","bitrateKbps":800,"sizeBytes":null}]',
            json_encode($v->renditions),
        );
    }

    public function testGetVideoAnswersAVideoThatIsntInTheLibraryWithANotFoundException(): void
    {
        $f = Fixtures::video('video-not-found');
        $path = (string) Fixtures::request($f)['path'];
        $id = substr($path, (int) strrpos($path, '/') + 1);
        $transport = new FakeTransport(Fixtures::answer($f));
        $e = self::thrown(NotFoundException::class, fn () => $this->client($transport)->getVideo($id));
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('video_not_found', $e->errorCode);
        self::assertSent($transport->last(), $f);
    }

    public function testGetVideoRefusesAnEmptyIdDotOrDotDotWithoutARequestTheyWouldChangeTheAddress(): void
    {
        $transport = new FakeTransport();
        foreach (['', '  ', '.', '..', ' .. '] as $id) {
            self::thrown(InvalidArgumentException::class, fn () => $this->client($transport)->getVideo($id));
        }
        self::assertCount(0, $transport->seen);
    }

    public function testGetVideoEncodesTheId(): void
    {
        $transport = new FakeTransport(Fixtures::answer(Fixtures::video('video-ready')));
        $this->client($transport)->getVideo('a/b?c');
        self::assertSame('/v1/' . Fixtures::LIBRARY_ID . '/videos/a%2Fb%3Fc', $transport->last()->path());
    }

    public function testGetVideoCallsAnAnswerWithoutTheFieldsAnUnexpectedResponse(): void
    {
        foreach ([['id' => 'x'], [...Fixtures::data(Fixtures::video('video-ready')), 'created_at' => 'tomorrow'], [...Fixtures::data(Fixtures::video('video-ready')), 'declared_size_bytes' => '64']] as $data) {
            $e = self::thrown(ApiException::class, fn () => $this->client(new FakeTransport(Fixtures::json(200, ['data' => $data])))->getVideo('x'));
            self::assertInstanceOf(ApiException::class, $e);
            self::assertSame(200, $e->status);
            self::assertSame('unexpected_response', $e->errorCode);
        }
    }

    // ---- listVideos ------------------------------------------------------------------------------------------------

    public function testListVideosReadsAPageWithTheCursorToTheNextOneAndTheCounts(): void
    {
        $f = Fixtures::video('list');
        $transport = new FakeTransport(Fixtures::answer($f));
        $list = $this->client($transport)->listVideos(perPage: 2);

        self::assertSent($transport->last(), $f);
        $body = Fixtures::record(Fixtures::record($f['response'])['body']);
        $meta = Fixtures::record($body['meta']);
        $data = $body['data'];
        self::assertIsArray($data);
        self::assertCount(count($data), $list->videos);
        foreach ($data as $i => $video) {
            self::assertVideo(Fixtures::record($video), $list->videos[$i]);
        }
        self::assertSame($meta['page'], $list->page);
        self::assertSame($meta['per_page'], $list->perPage);
        self::assertSame($meta['total'], $list->total);
        self::assertSame($meta['next_cursor'], $list->nextCursor);
        self::assertNotNull($list->nextCursor);
        self::assertSame($meta['counts'], $list->counts);
    }

    public function testListVideosReadsEachVideosCoverNullForOneThatHasNone(): void
    {
        $f = Fixtures::video('list-cover');
        $ids = Fixtures::record(Fixtures::request($f)['query'])['ids'];
        self::assertIsArray($ids);
        $transport = new FakeTransport(Fixtures::answer($f));
        $list = $this->client($transport)->listVideos(ids: array_values(array_map('strval', $ids)));

        self::assertSent($transport->last(), $f);
        $data = Fixtures::record(Fixtures::record($f['response'])['body'])['data'];
        self::assertIsArray($data);
        self::assertSame(array_column($data, 'poster_url'), array_map(static fn ($v) => $v->posterUrl, $list->videos));
        self::assertIsString($list->videos[0]->posterUrl);
        self::assertNull($list->videos[1]->posterUrl);
    }

    public function testListVideosSendsIdsAsOneParameterPerId(): void
    {
        $f = Fixtures::video('list-ids');
        $ids = Fixtures::record(Fixtures::request($f)['query'])['ids'];
        self::assertIsArray($ids);
        $transport = new FakeTransport(Fixtures::answer($f));
        $list = $this->client($transport)->listVideos(ids: array_values(array_map('strval', $ids)));
        self::assertSent($transport->last(), $f);
        self::assertCount(2, $list->videos);
        self::assertStringContainsString('ids=' . $ids[0] . '&ids=' . $ids[1], $transport->last()->url);
    }

    public function testListVideosFiltersByStatus(): void
    {
        $f = Fixtures::video('list-status');
        $transport = new FakeTransport(Fixtures::answer($f));
        $list = $this->client($transport)->listVideos(status: VideoStatus::QUEUED);
        self::assertSent($transport->last(), $f);
        foreach ($list->videos as $video) {
            self::assertSame(VideoStatus::QUEUED, $video->status);
        }
    }

    public function testListVideosSendsEveryFilter(): void
    {
        $transport = new FakeTransport(Fixtures::answer(Fixtures::video('list')));
        $this->client($transport)->listVideos(page: 2, perPage: 10, status: 'READY', q: 'lesson 1 & 2', ids: ['a', 'b'], cursor: 'c+/=', collectionId: 'none');
        self::assertSame(
            [['collection_id', 'none'], ['cursor', 'c+/='], ['ids', 'a'], ['ids', 'b'], ['page', '2'], ['per_page', '10'], ['q', 'lesson 1 & 2'], ['status', 'READY']],
            $transport->last()->queryPairs(),
        );
        self::thrown(InvalidArgumentException::class, fn () => $this->client($transport)->listVideos(ids: [1]));
    }

    public function testListVideosTakesTheLastPagesNextCursorAsItIsNullIncluded(): void
    {
        $transport = new FakeTransport(Fixtures::answer(Fixtures::video('list')));
        $this->client($transport)->listVideos(cursor: null);
        self::assertSame([], $transport->last()->queryPairs());
        self::assertSame('https://api.octavideo.tech/v1/' . Fixtures::LIBRARY_ID . '/videos', $transport->last()->url);
    }

    public function testListVideosRefusesAPageSizeOver100(): void
    {
        $f = Fixtures::video('list-invalid');
        $transport = new FakeTransport(Fixtures::answer($f));
        $e = self::thrown(BadRequestException::class, fn () => $this->client($transport)->listVideos(perPage: 101));
        self::assertSent($transport->last(), $f);
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('validation_failed', $e->errorCode);
    }

    public function testListVideosAnswersAWrongKeyWithAnAuthenticationException(): void
    {
        $f = Fixtures::video('invalid-api-key');
        $e = self::thrown(AuthenticationException::class, fn () => $this->client(new FakeTransport(Fixtures::answer($f)))->listVideos());
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('invalid_api_key', $e->errorCode);
    }

    public function testAnEmptyCountsIsAJsonObject(): void
    {
        $data = Fixtures::data(Fixtures::video('video-ready'));
        $answer = Fixtures::json(200, ['data' => [$data], 'meta' => ['page' => 1, 'per_page' => 20, 'total' => 1, 'next_cursor' => null, 'counts' => new \stdClass()]]);
        $list = $this->client(new FakeTransport($answer))->listVideos();
        self::assertSame([], $list->counts);
        self::assertStringContainsString('"counts":{}', (string) json_encode($list));
    }

    // ---- the upload routes -----------------------------------------------------------------------------------------

    public function testGetPartUrlsAsksForARangeAndReadsTheAddresses(): void
    {
        $f = Fixtures::video('part-urls');
        $id = self::idOf(Fixtures::video('create-upload'));
        $transport = new FakeTransport(Fixtures::answer($f));
        $urls = $this->client($transport)->getPartUrls($id, 1, 1);
        self::assertSent($transport->last(), $f, $id);
        self::assertCount(1, $urls);
        self::assertSame(1, $urls[0]->partNumber);
        $recorded = Fixtures::record(Fixtures::record($f['response'])['body'])['data'];
        self::assertIsArray($recorded);
        self::assertSame(Fixtures::record($recorded[0])['url'], $urls[0]->url);
    }

    public function testGetPartUrlsRefusesPartsTheUploadDoesntHave(): void
    {
        $f = Fixtures::video('part-urls-out-of-range');
        $id = self::idOf(Fixtures::video('create-upload'));
        $transport = new FakeTransport(Fixtures::answer($f));
        $e = self::thrown(BadRequestException::class, fn () => $this->client($transport)->getPartUrls($id, 1, 2));
        self::assertSent($transport->last(), $f, $id);
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('invalid_parts', $e->errorCode);
    }

    public function testAMalformedAnswerForPartAddressesNeverShowsThemNotEvenInATracesArguments(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $this->addToAssertionCount(1);
        try {
            $this->malformedPartUrls();
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);
        }
    }

    private function malformedPartUrls(): void
    {
        $secret = 'https://storage.test/source?X-Amz-Signature=SECRET';
        foreach ([
            Fixtures::json(200, ['data' => [['part_number' => '1', 'url' => $secret]]]),
            new Answer(200, 'OK', [], "{\"data\": [{\"url\": \"{$secret}\"}"),
        ] as $answer) {
            $octa = $this->client(new FakeTransport($answer));
            unset($answer); // only the client holds the answer: the test's own frames show nothing
            $e = self::thrown(ApiException::class, fn () => $octa->getPartUrls('v', 1, 1));
            self::assertInstanceOf(ApiException::class, $e);
            self::assertSame('unexpected_response', $e->errorCode);
            self::assertNull($e->body);
            self::assertStringNotContainsString('SECRET', $e->getMessage());
            self::assertStringNotContainsString('SECRET', print_r($e, true));
            self::assertStringNotContainsString('SECRET', print_r($e->getTrace(), true));
        }
    }

    public function testGetUploadProgressBeforeDuringAndAfter(): void
    {
        $id = self::idOf(Fixtures::video('create-upload'));
        foreach (['upload-progress-empty' => [0, [1]], 'upload-progress-one-part' => [1, []], 'upload-progress-complete' => [0, []]] as $name => [$stored, $missing]) {
            $f = Fixtures::video($name);
            $transport = new FakeTransport(Fixtures::answer($f));
            $p = $this->client($transport)->getUploadProgress($id);
            self::assertSent($transport->last(), $f, $id);
            $data = Fixtures::data($f);
            self::assertSame($data['video_id'], $p->videoId);
            self::assertSame($data['status'], $p->status);
            self::assertSame($data['declared_size_bytes'], $p->declaredSizeBytes);
            self::assertSame($data['part_size_bytes'], $p->partSizeBytes);
            self::assertSame($data['part_count'], $p->partCount);
            self::assertSame($data['uploaded_bytes'], $p->uploadedBytes);
            self::assertSame($data['uploaded_part_count'], $p->uploadedPartCount);
            self::assertSame($data['progress_percent'], $p->progressPercent);
            self::assertCount($stored, $p->parts, $name);
            self::assertSame($missing, $p->missingParts, $name);
        }
        $one = $this->client(new FakeTransport(Fixtures::answer(Fixtures::video('upload-progress-one-part'))))->getUploadProgress($id);
        self::assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $one->parts[0]->etag);
        self::assertSame(64, $one->parts[0]->sizeBytes);
    }

    public function testGetUploadProgressACancelledUploadIsAConflictExceptionUploadClosed(): void
    {
        $e = self::thrown(ConflictException::class, fn () => $this->client(new FakeTransport(Fixtures::answer(Fixtures::video('upload-progress-cancelled'))))->getUploadProgress('x'));
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('upload_closed', $e->errorCode);
    }

    public function testCompleteUploadSendsEachPartWithItsEtagAndTheVideoIsQueued(): void
    {
        $f = Fixtures::video('complete');
        $id = self::idOf(Fixtures::video('create-upload'));
        $recorded = Fixtures::record(Fixtures::record(Fixtures::request($f)['body'])['parts'][0] ?? null);
        $etag = (string) $recorded['etag'];

        // As CompletedPart objects, and as the arrays a page posts: the same request.
        foreach ([[new CompletedPart(1, $etag)], [['partNumber' => 1, 'etag' => $etag]], [['part_number' => 1, 'etag' => $etag]]] as $parts) {
            $transport = new FakeTransport(Fixtures::answer($f));
            $video = $this->client($transport)->completeUpload($id, $parts);
            self::assertSent($transport->last(), $f, $id);
            self::assertSame(VideoStatus::QUEUED, $video->status);
            self::assertVideo(Fixtures::data($f), $video);
            self::assertSame(60.0, $transport->last()->timeout, 'complete gets at least 60 s');
        }
        $again = Fixtures::video('complete-again');
        $video = $this->client(new FakeTransport(Fixtures::answer($again)))->completeUpload($id, [new CompletedPart(1, $etag)]);
        self::assertSame(VideoStatus::QUEUED, $video->status);
    }

    public function testCompleteUploadRefusesAPartTheUploadDoesntHave(): void
    {
        $f = Fixtures::video('complete-invalid-parts');
        $id = self::idOf(Fixtures::video('create-upload'));
        $recorded = Fixtures::record(Fixtures::record(Fixtures::request($f)['body'])['parts'][0] ?? null);
        $transport = new FakeTransport(Fixtures::answer($f));
        $e = self::thrown(BadRequestException::class, fn () => $this->client($transport)->completeUpload($id, [new CompletedPart(2, (string) $recorded['etag'])]));
        self::assertSent($transport->last(), $f, $id);
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('invalid_parts', $e->errorCode);
    }

    public function testCompleteUploadRefusesPartsThatAreNotPartsWithoutARequest(): void
    {
        $transport = new FakeTransport();
        foreach ([['1'], [1], [null]] as $parts) {
            self::thrown(InvalidArgumentException::class, fn () => $this->client($transport)->completeUpload('v', $parts));
        }
        self::assertCount(0, $transport->seen);
    }

    public function testCompleteUploadPassesWhatAPagePostedToTheApiToJudge(): void
    {
        $transport = new FakeTransport(Fixtures::json(400, ['error' => ['code' => 'validation_failed', 'message' => 'Bad parts.']]));
        self::thrown(BadRequestException::class, fn () => $this->client($transport)->completeUpload('v', [['partNumber' => '1'], []]));
        self::assertSame(['parts' => [['part_number' => '1'], []]], $transport->last()->json());
    }

    public function testAbortUploadA204Twice(): void
    {
        $id = self::idOf(Fixtures::video('create-upload'));
        foreach (['abort', 'abort-again'] as $name) {
            $f = Fixtures::video($name);
            $transport = new FakeTransport(Fixtures::answer($f));
            $this->client($transport)->abortUpload($id);
            self::assertSent($transport->last(), $f, $id);
        }
    }

    public function testAbortUploadACompleteUploadCantBeCancelled(): void
    {
        $e = self::thrown(ConflictException::class, fn () => $this->client(new FakeTransport(Fixtures::answer(Fixtures::video('abort-complete'))))->abortUpload('x'));
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('upload_closed', $e->errorCode);
    }

    // ---- startUpload and continueUpload: what a page needs ---------------------------------------------------------

    /** The API's answer to a create of `$partCount` parts. */
    private static function created(int $partCount): Answer
    {
        return Fixtures::json(201, ['data' => [
            ...Fixtures::data(Fixtures::video('create-upload')),
            'declared_size_bytes' => $partCount * self::MIB16,
            'part_size_bytes' => self::MIB16,
            'part_count' => $partCount,
        ]]);
    }

    /** The API's answer to a getPartUrls, read from the request's own query. */
    private static function urlsFor(SeenRequest $request): Answer
    {
        $list = [];
        for ($n = (int) $request->query('from'); $n <= (int) $request->query('to'); $n++) {
            $list[] = ['part_number' => $n, 'url' => "https://storage.test/source?partNumber={$n}&X-Amz-Signature=s{$n}"];
        }
        return Fixtures::json(200, ['data' => $list]);
    }

    /** @return list<string> The part ranges asked for, as "from-to". */
    private static function ranges(FakeTransport $transport): array
    {
        $ranges = [];
        foreach ($transport->seen as $request) {
            if (str_ends_with($request->path(), '/upload/parts')) {
                $ranges[] = $request->query('from') . '-' . $request->query('to');
            }
        }
        return $ranges;
    }

    public function testStartUploadCreatesTheUploadThenGetsEveryAddressAsRecorded(): void
    {
        $create = Fixtures::video('create-upload');
        $parts = Fixtures::video('part-urls');
        $id = self::idOf($create);
        $transport = new FakeTransport(Fixtures::answer($create), Fixtures::answer($parts));
        $start = $this->client($transport)->startUpload('SDK fixture', 64, description: 'A 64-byte test file.');

        self::assertSent($transport->seen[0], $create);
        self::assertSent($transport->seen[1], $parts, $id);
        $url = Fixtures::record(Fixtures::record(Fixtures::record($parts['response'])['body'])['data'][0] ?? null)['url'];
        // What the page gets: the JSON @octavideo/node's startUpload answers, key for key.
        self::assertSame(
            json_encode([
                'videoId' => $id,
                'status' => 'UPLOADING',
                'declaredSizeBytes' => 64,
                'partSizeBytes' => 16_777_216,
                'partCount' => 1,
                'partUrls' => [['partNumber' => 1, 'url' => $url]],
                'uploadedParts' => [],
            ]),
            json_encode($start),
        );
    }

    public function testVarDumpAndPrintROfTheAddressesHideTheirSignatureTheUrlAndJsonKeepIt(): void
    {
        $transport = new FakeTransport(self::created(2), self::urlsFor(...));
        $start = $this->client($transport)->startUpload('x', 2 * self::MIB16);

        ob_start();
        var_dump($start);
        $dumped = (string) ob_get_clean() . print_r($start, true) . print_r($start->partUrls[1], true);
        self::assertStringNotContainsString('X-Amz-Signature', $dumped);
        self::assertStringContainsString('https://storage.test/source?<signature hidden>', $dumped);
        self::assertSame('https://storage.test/source?partNumber=2&X-Amz-Signature=s2', $start->partUrls[1]->url);
        self::assertStringContainsString('X-Amz-Signature=s2', (string) json_encode($start));
    }

    public function testStartUpload250PartsTakeThreeCallsOfAtMost100(): void
    {
        $urls = static fn (SeenRequest $r): Answer => self::urlsFor($r);
        $transport = new FakeTransport(self::created(250), $urls, $urls, $urls);
        $start = $this->client($transport)->startUpload('Big', 250 * self::MIB16);

        self::assertSame(['1-100', '101-200', '201-250'], self::ranges($transport));
        self::assertSame(range(1, 250), array_map(static fn ($p) => $p->partNumber, $start->partUrls));
    }

    public function testStartUploadOnceTheVideoExistsAddressesThatCantBeFetchedAreLeftOutAndTheVideoStillComesBack(): void
    {
        // The page must learn the video's ID: the uploader then asks for the missing addresses (continueUpload).
        $boom = Fixtures::json(500, ['error' => ['code' => 'internal_error', 'message' => 'Boom.']]);
        $start = $this->client(new FakeTransport(self::created(2), $boom))->startUpload('x', 2 * self::MIB16);
        self::assertSame(self::idOf(Fixtures::video('create-upload')), $start->videoId);
        self::assertSame(VideoStatus::UPLOADING, $start->status);
        self::assertSame(2, $start->partCount);
        self::assertSame([], $start->partUrls);

        // 250 parts: the first 100 addresses came, the next call failed, and no third is made.
        $transport = new FakeTransport(self::created(250), static fn (SeenRequest $r): Answer => self::urlsFor($r), $boom);
        $start = $this->client($transport)->startUpload('Big', 250 * self::MIB16);
        self::assertSame(['1-100', '101-200'], self::ranges($transport));
        self::assertSame(range(1, 100), array_map(static fn ($p) => $p->partNumber, $start->partUrls));
    }

    public function testStartUploadARefusedCreateIsTheApisErrorAndNothingElseIsAsked(): void
    {
        $transport = new FakeTransport(Fixtures::answer(Fixtures::video('create-upload-too-large')));
        self::thrown(BadRequestException::class, fn () => $this->client($transport)->startUpload('Too large', 5_000_000_001));
        self::assertCount(1, $transport->seen);
    }

    public function testContinueUploadFreshAddressesForTheMissingPartsAndThePartsStorageHas(): void
    {
        // Nothing stored yet: part 1's address.
        $empty = Fixtures::video('upload-progress-empty');
        $parts = Fixtures::video('part-urls');
        $id = self::idOf($empty);
        $transport = new FakeTransport(Fixtures::answer($empty), Fixtures::answer($parts));
        $start = $this->client($transport)->continueUpload($id);
        self::assertSent($transport->seen[0], $empty, $id);
        self::assertSent($transport->seen[1], $parts, $id);
        self::assertSame([1], array_map(static fn ($p) => $p->partNumber, $start->partUrls));
        self::assertSame([], $start->uploadedParts);

        // Part 1 stored: no address to fetch, and part 1 with its ETag, quotes included.
        $transport = new FakeTransport(Fixtures::answer(Fixtures::video('upload-progress-one-part')));
        $start = $this->client($transport)->continueUpload($id);
        self::assertCount(1, $transport->seen);
        self::assertSame([], $start->partUrls);
        self::assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $start->uploadedParts[0]->etag);
        self::assertSame(VideoStatus::UPLOADING, $start->status);
        self::assertStringContainsString('"uploadedParts":[{"partNumber":1,"etag":"\"', (string) json_encode($start));
    }

    public function testContinueUploadACompleteUploadComesBackWithItsStatusAndNoAddresses(): void
    {
        $f = Fixtures::video('upload-progress-complete');
        $transport = new FakeTransport(Fixtures::answer($f));
        $start = $this->client($transport)->continueUpload(self::idOf($f));
        self::assertCount(1, $transport->seen);
        self::assertSame(VideoStatus::QUEUED, $start->status);
        self::assertSame([], $start->partUrls);
    }

    public function testContinueUploadACancelledUploadIsAConflictExceptionUploadClosed(): void
    {
        $e = self::thrown(ConflictException::class, fn () => $this->client(new FakeTransport(Fixtures::answer(Fixtures::video('upload-progress-cancelled'))))->continueUpload('x'));
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('upload_closed', $e->errorCode);
    }

    public function testContinueUploadScatteredMissingPartsInAsFewCallsAsTheLimitAllowsAndOnlyThose(): void
    {
        $missing = [3, 5, 150, 249, 260];
        $stored = array_values(array_diff(range(1, 300), $missing));
        $progress = Fixtures::json(200, ['data' => [
            'video_id' => 'v1',
            'status' => 'UPLOADING',
            'declared_size_bytes' => 300 * self::MIB16,
            'part_size_bytes' => self::MIB16,
            'part_count' => 300,
            'uploaded_bytes' => count($stored) * self::MIB16,
            'uploaded_part_count' => count($stored),
            'progress_percent' => 98.33,
            'parts' => array_map(static fn (int $n) => ['part_number' => $n, 'etag' => "\"e{$n}\"", 'size_bytes' => self::MIB16], $stored),
            'missing_parts' => $missing,
        ]]);
        $urls = static fn (SeenRequest $r): Answer => self::urlsFor($r);
        $transport = new FakeTransport($progress, $urls, $urls, $urls);
        $start = $this->client($transport)->continueUpload('v1');

        self::assertSame(['3-102', '150-249', '260-260'], self::ranges($transport));
        self::assertSame($missing, array_map(static fn ($p) => $p->partNumber, $start->partUrls));
        self::assertCount(295, $start->uploadedParts);
    }

    public function testEveryValueSerializesAsTheNodeSdksDoesDatesIncluded(): void
    {
        $v = $this->client(new FakeTransport(Fixtures::answer(Fixtures::video('video-uploading'))))->getVideo('x');
        self::assertInstanceOf(VideoDetails::class, $v);
        $json = json_decode((string) json_encode($v), true);
        self::assertIsArray($json);
        self::assertSame('2026-12-04T16:06:35.225Z', $json['createdAt']);
        self::assertSame(
            ['id', 'libraryId', 'collectionId', 'title', 'description', 'status', 'declaredSizeBytes', 'sourceSizeBytes', 'createdAt',
                'error', 'durationSeconds', 'posterUrl', 'transcriptStatus', 'chapters', 'renditions', 'partSizeBytes', 'partCount'],
            array_keys($json),
        );
        $otp = $this->client(new FakeTransport(Fixtures::answer(Fixtures::otp('created'))))->createOtp('v');
        self::assertSame('{"otp":"' . $otp->otp . '","videoId":"' . $otp->videoId . '","expiresAt":"2026-12-04T14:36:08.567Z"}', json_encode($otp));
    }
}
