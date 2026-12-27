<?php

declare(strict_types=1);

namespace OctaVideo\Tests;

use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\ConnectionException;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Exception\NotFoundException;
use OctaVideo\Internal\Answer;
use OctaVideo\Internal\Secret;
use OctaVideo\Internal\TransportFailure;
use OctaVideo\Internal\UploadToken;
use OctaVideo\OctaVideo;
use OctaVideo\Tests\Support\ClientTestCase;
use OctaVideo\Tests\Support\FakeTransport;
use OctaVideo\Tests\Support\Fixtures;
use OctaVideo\Tests\Support\SeenRequest;
use OctaVideo\Video;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * handleUpload: the cases every server SDK runs (fixtures/handle-upload.json, fixtures/upload-token.json), and PHP's
 * own.
 */
final class HandleUploadTest extends ClientTestCase
{
    /** @return array<string, mixed> The fixture's case with this description. */
    private static function caseNamed(string $about): array
    {
        foreach (self::sharedCases() as $name => [$case]) {
            if ($name === $about) {
                return $case;
            }
        }
        self::fail("No case '{$about}'.");
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function sharedCases(): iterable
    {
        foreach (Fixtures::record(Fixtures::load('handle-upload')['cases']) as $case) {
            $case = Fixtures::record($case);
            yield $case['about'] => [$case];
        }
    }

    /** A client whose API answers a case's calls, in order, and nothing else. @param array<string, mixed> $case */
    private function clientFor(array $case, ?FakeTransport &$transport = null): OctaVideo
    {
        $shared = Fixtures::load('handle-upload');
        $transport = new FakeTransport(...array_map(
            static fn (array $call): \Closure => static function (SeenRequest $request) use ($call): Answer {
                $query = (string) parse_url($request->url, PHP_URL_QUERY);
                self::assertSame(
                    "{$call['method']} {$call['path']}",
                    "{$request->method} {$request->path()}" . ($query === '' ? '' : "?{$query}"),
                );
                self::assertSame($call['body'], $request->json());
                return $call['answer'] === null
                    ? new Answer($call['status'], '', [], '')
                    : Fixtures::json($call['status'], $call['answer']);
            },
            array_values(Fixtures::record($case['api'])),
        ));
        return $this->client($transport, ['libraryId' => $shared['library_id'], 'apiKey' => $shared['api_key'], 'maxRetries' => 0]);
    }

    /**
     * A case's params as handleUpload's named arguments.
     *
     * @param array<string, mixed> $case
     * @return array<string, mixed>
     */
    private static function paramsOf(array $case): array
    {
        $names = ['title' => 'title', 'description' => 'description', 'collection_id' => 'collectionId', 'max_size_bytes' => 'maxSizeBytes'];
        $params = ['userId' => Fixtures::load('handle-upload')['user_id']];
        foreach (Fixtures::record($case['params']) as $name => $value) {
            $params[$names[$name]] = $value;
        }
        return $params;
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('sharedCases')]
    public function testAnswersAsEveryServerSdkDoes(array $case): void
    {
        $text = json_encode($case['request'] === [] ? new \stdClass() : $case['request'], JSON_THROW_ON_ERROR);
        foreach (['its text' => $text, 'an array' => $case['request'], 'a stdClass' => json_decode($text)] as $form => $request) {
            $uploaded = [];
            $octa = $this->clientFor($case, $transport);
            $call = static function () use ($octa, $request, $case, &$uploaded): array {
                /** @phpstan-ignore argument.type (named arguments from the fixture) */
                return $octa->handleUpload(...['request' => $request, ...self::paramsOf($case), 'onUploaded' => static function (Video $video) use (&$uploaded): void {
                    $uploaded[] = $video->id;
                }]);
            };
            if ($case['throws'] !== null) {
                $e = self::thrown(ApiException::class, $call);
                self::assertInstanceOf(ApiException::class, $e);
                self::assertSame($case['throws'], $e->errorCode, $form);
            } else {
                $answer = $call();
                self::assertPlain($answer);
                self::assertSame($case['answer'], $answer, $form);
                // To the byte: a list is a list, a whole number has no ".0", and the keys are in the same order.
                self::assertSame(json_encode($case['answer']), json_encode($answer), $form);
            }
            self::assertCount(count(Fixtures::record($case['api'])), $transport->seen ?? [], "every call was made: {$form}");
            self::assertSame($case['uploaded'] ? [Fixtures::load('handle-upload')['video_id']] : [], $uploaded, $form);
        }
    }

    /** Arrays, text, whole numbers and true: nothing whose JSON depends on the encoder. */
    private static function assertPlain(mixed $value): void
    {
        if (is_array($value)) {
            array_map(self::assertPlain(...), $value);
        } else {
            self::assertTrue(is_string($value) || is_int($value) || $value === true, get_debug_type($value));
        }
    }

    public function testTheSharedCasesAreAllThere(): void
    {
        self::assertGreaterThanOrEqual(26, count(iterator_to_array(self::sharedCases())));
    }

    public function testARequestWithoutAJsonBodyIsRefusedWithAHint(): void
    {
        foreach ([null, '', 'not json', 42, '42', 'null', '"start"', true, new \ArrayObject(['action' => 'ping'])] as $request) {
            $answer = $this->client(new FakeTransport())->handleUpload($request, userId: 1);
            self::assertSame('invalid_request', $answer['error']['code'] ?? null);
            self::assertStringContainsString("file_get_contents('php://input')", $answer['error']['message']);
        }
    }

    public function testNoUserIsAnExceptionWhateverTheRequestEveryVisitorWouldShareTheirUploads(): void
    {
        $octa = $this->client(new FakeTransport());
        // false and null: a session with nobody signed in. PHP itself would make a false the user "0".
        foreach (['', '  ', "\n\t", "\u{a0}", "\u{feff}", null, false, true, 1.5, NAN, [], new \stdClass(), 0, '0'] as $userId) {
            foreach ([['action' => 'ping'], 'not json'] as $request) {
                /** @phpstan-ignore argument.type (on purpose) */
                $e = self::thrown(InvalidArgumentException::class, static fn () => $octa->handleUpload($request, userId: $userId));
                self::assertStringContainsString('userId', $e->getMessage());
            }
        }
        foreach ([7, ' spaced ', "\xff\x00\x10"] as $userId) {
            self::assertSame(['ok' => true], $octa->handleUpload(['action' => 'ping'], userId: $userId));
        }
    }

    public function testAnActionIsComparedAsTextNothingElseIsOne(): void
    {
        $upload = Fixtures::record(self::caseNamed('cancel')['request'])['upload'];
        $octa = $this->client(new FakeTransport());
        foreach ([true, 0, 1, null, ['cancel'], 'Cancel', 'cancel '] as $action) {
            $answer = $octa->handleUpload(['action' => $action, 'upload' => $upload], userId: 'teacher-1');
            self::assertSame(['error' => ['code' => 'invalid_request', 'message' => 'Unknown action.']], $answer);
        }
        self::assertSame('Unknown action.', $octa->handleUpload(['upload' => $upload], userId: 'teacher-1')['error']['message'] ?? null);
    }

    public function testAWholeNumberIsOneHoweverItsWrittenInJsonAndNothingElseIs(): void
    {
        $case = self::caseNamed('a new upload, titled by the page');
        foreach (['33554437.0', '3.3554437e7'] as $size) {
            $text = str_replace('33554437', $size, json_encode($case['request'], JSON_THROW_ON_ERROR));
            $answer = $this->clientFor($case)->handleUpload($text, userId: 'teacher-1');
            self::assertSame($case['answer'], $answer);
        }
        foreach ([true, '1', [1], NAN, INF, 9_007_199_254_740_992, 1e300] as $size) {
            $answer = $this->client(new FakeTransport())->handleUpload(['action' => 'start', 'sizeBytes' => $size], userId: 1);
            self::assertSame('invalid_request', $answer['error']['code'] ?? null);
        }
    }

    public function testATitleOf0IsATitle(): void
    {
        $body = null;
        $transport = new FakeTransport(static function (SeenRequest $request) use (&$body): Answer {
            $body = $request->json();
            return Fixtures::json(400, ['error' => ['code' => 'validation_failed', 'message' => 'x']]);
        });
        $this->client($transport)->handleUpload(['action' => 'start', 'sizeBytes' => 1, 'title' => '0', 'description' => '0'], userId: 1);
        self::assertSame(['title' => '0', 'size_bytes' => 1, 'description' => '0'], $body);
    }

    public function testOnUploadedsExceptionIsThrownThePageAsksAgain(): void
    {
        $case = self::caseNamed("complete, with storage's own list of parts");
        $call = fn (\Throwable $e) => $this->clientFor($case)->handleUpload($case['request'], userId: 'teacher-1', onUploaded: static fn () => throw $e);
        $down = new \RuntimeException('database down');
        self::assertSame($down, self::thrown(\RuntimeException::class, static fn () => $call($down)));
        // An answer of the API to a call of its own isn't the page's business either.
        $mine = new NotFoundException(404, 'video_not_found', 'No such video.');
        self::assertSame($mine, self::thrown(NotFoundException::class, static fn () => $call($mine)));
    }

    public function testTheApiNotAnsweringIsThrownNotToldToThePageAsTheUploadsEnd(): void
    {
        $octa = $this->client(new FakeTransport(new TransportFailure(false, 'cURL error 7: Failed to connect')), ['maxRetries' => 0]);
        $request = self::caseNamed('cancel')['request'];
        self::thrown(ConnectionException::class, static fn () => $octa->handleUpload($request, userId: 'teacher-1'));
    }

    // ---- An upload's signed name -----------------------------------------------------------------------------------

    /** @return iterable<string, array{string, string}> */
    public static function goodNames(): iterable
    {
        foreach (Fixtures::record(Fixtures::load('upload-token')['good']) as $good) {
            yield json_encode($good['user_id'], JSON_THROW_ON_ERROR) => [(string) $good['user_id'], $good['upload']];
        }
    }

    #[DataProvider('goodNames')]
    public function testSignsAnUploadForAUserAsEverySdkDoes(string $user, string $upload): void
    {
        $f = Fixtures::load('upload-token');
        $key = new Secret($f['api_key']);
        self::assertSame($upload, UploadToken::sign($key, $f['library_id'], $f['video_id'], $user));
        self::assertSame($f['video_id'], UploadToken::videoId($key, $f['library_id'], $upload, $user));
    }

    /** @return iterable<string, array{mixed}> */
    public static function badNames(): iterable
    {
        foreach (Fixtures::record(Fixtures::load('upload-token')['bad']) as $bad) {
            yield $bad['about'] => [$bad['upload']];
        }
    }

    #[DataProvider('badNames')]
    public function testRefusesANameItDidntSign(mixed $upload): void
    {
        $f = Fixtures::load('upload-token');
        self::assertNull(UploadToken::videoId(new Secret($f['api_key']), $f['library_id'], $upload, $f['bad_for']));
        // Through the route: refused before any call to the API.
        foreach (['continue', 'complete', 'cancel'] as $action) {
            $answer = $this->client(new FakeTransport())->handleUpload(['action' => $action, 'upload' => $upload], userId: $f['bad_for']);
            self::assertSame('invalid_upload', $answer['error']['code'] ?? null);
        }
    }
}
