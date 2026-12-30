<?php

declare(strict_types=1);

namespace OctaVideo\Tests;

use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\AuthenticationException;
use OctaVideo\Exception\BadRequestException;
use OctaVideo\Exception\ConflictException;
use OctaVideo\Exception\ConnectionException;
use OctaVideo\Exception\InternalServerException;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Exception\NotFoundException;
use OctaVideo\Exception\OctaVideoException;
use OctaVideo\Exception\RateLimitException;
use OctaVideo\Exception\TimeoutException;
use OctaVideo\Internal\Answer;
use OctaVideo\Internal\TransportFailure;
use OctaVideo\OctaVideo;
use OctaVideo\PlaybackOtp;
use OctaVideo\Tests\Support\ClientTestCase;
use OctaVideo\Tests\Support\FakeTransport;
use OctaVideo\Tests\Support\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;

final class OtpTest extends ClientTestCase
{
    private const VIDEO_ID = '539f0de9-3bb6-402b-8dc3-a0c6ce208744';

    public function testSendsTheRequestTheApiDocumentsAndReadsItsAnswer(): void
    {
        $f = Fixtures::otp('created');
        $transport = new FakeTransport(Fixtures::answer($f));
        $otp = $this->client($transport)->createOtp(self::VIDEO_ID, ttl: 600, watermark: 'student@example.com');

        $data = Fixtures::data($f);
        self::assertSame($data['otp'], $otp->otp);
        self::assertSame($data['video_id'], $otp->videoId);
        self::assertEquals(new \DateTimeImmutable((string) $data['expires_at']), $otp->expiresAt);
        self::assertCount(1, $transport->seen);
        $request = $transport->last();
        self::assertSame('POST', $request->method);
        self::assertSame('https://api.octavideo.tech/v1/' . Fixtures::LIBRARY_ID . '/otp', $request->url);
        self::assertSame('Bearer ' . Fixtures::API_KEY, $request->header('authorization'));
        self::assertSame('application/json', $request->header('content-type'));
        self::assertSame('application/json', $request->header('accept'));
        self::assertMatchesRegularExpression('~^octavideo-php/\d+\.\d+\.\d+$~', (string) $request->header('user-agent'));
        self::assertSame(Fixtures::request($f)['body'], $request->json());
    }

    public function testSendsOnlyVideoIdWhenNothingElseIsGiven(): void
    {
        $f = Fixtures::otp('created-defaults');
        $transport = new FakeTransport(Fixtures::answer($f));
        $this->client($transport)->createOtp(self::VIDEO_ID);
        self::assertSame(Fixtures::request($f)['body'], $transport->last()->json());
    }

    public function testPassesIpThroughAndLetsTheApiRefuseIt(): void
    {
        $f = Fixtures::otp('ip-binding-unavailable');
        $transport = new FakeTransport(Fixtures::answer($f));
        $e = self::thrown(BadRequestException::class, fn () => $this->client($transport)->createOtp(self::VIDEO_ID, ip: '203.0.113.7'));
        self::assertSame(Fixtures::request($f)['body'], $transport->last()->json());
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('ip_binding_unavailable', $e->errorCode);
    }

    public function testSendsTheViewersIdAndTheirScreenLimit(): void
    {
        $f = Fixtures::otp('created-screen-limit');
        $transport = new FakeTransport(Fixtures::answer($f));
        $this->client($transport)->createOtp(self::VIDEO_ID, userId: 'student-42', maxScreens: 2);
        self::assertSame(Fixtures::request($f)['body'], $transport->last()->json());
    }

    public function testSendsANumericUserIdAsText(): void
    {
        $transport = new FakeTransport(Fixtures::answer(Fixtures::otp('created-screen-limit')));
        $this->client($transport)->createOtp(self::VIDEO_ID, userId: 42, maxScreens: 1);
        self::assertSame(['video_id' => self::VIDEO_ID, 'user_id' => '42', 'max_screens' => 1], $transport->last()->json());
    }

    public function testRefusesTheIdOfASignedOutVisitor(): void
    {
        $transport = new FakeTransport();
        foreach ([0, '0'] as $userId) {
            $e = self::thrown(InvalidArgumentException::class, fn () => $this->client($transport)->createOtp(self::VIDEO_ID, userId: $userId));
            self::assertStringContainsString('userId must be your own ID', $e->getMessage());
        }
        self::assertCount(0, $transport->seen);
    }

    public function testLeavesMaxScreensWithoutAUserIdToTheApiWhichRefusesIt(): void
    {
        $f = Fixtures::otp('max-screens-without-user-id');
        $transport = new FakeTransport(Fixtures::answer($f));
        $e = self::thrown(BadRequestException::class, fn () => $this->client($transport)->createOtp(self::VIDEO_ID, maxScreens: 2));
        self::assertSame(Fixtures::request($f)['body'], $transport->last()->json());
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame(['user_id required_with'], array_map(static fn ($field) => "{$field->field} {$field->code}", $e->fields));
    }

    public function testEncodesTheLibraryIdAndUsesApiUrlWithoutATrailingSlash(): void
    {
        $transport = new FakeTransport(Fixtures::answer(Fixtures::otp('created')));
        $this->client($transport, ['libraryId' => 'lib/1 2', 'apiUrl' => 'https://api.example.test/'])->createOtp(self::VIDEO_ID);
        self::assertSame('https://api.example.test/v1/lib%2F1%202/otp', $transport->last()->url);
    }

    /** @return iterable<string, array{string, class-string<ApiException>, int, string}> */
    public static function errors(): iterable
    {
        yield 'invalid-api-key' => ['invalid-api-key', AuthenticationException::class, 401, 'invalid_api_key'];
        yield 'unknown-library' => ['unknown-library', AuthenticationException::class, 401, 'invalid_api_key'];
        yield 'missing-token' => ['missing-token', AuthenticationException::class, 401, 'missing_token'];
        yield 'video-not-found' => ['video-not-found', NotFoundException::class, 404, 'video_not_found'];
        yield 'video-not-ready' => ['video-not-ready', ConflictException::class, 409, 'video_not_ready'];
        yield 'validation-failed' => ['validation-failed', BadRequestException::class, 400, 'validation_failed'];
        yield 'malformed-json' => ['malformed-json', BadRequestException::class, 400, 'bad_body'];
        yield 'ip-binding-unavailable' => ['ip-binding-unavailable', BadRequestException::class, 400, 'ip_binding_unavailable'];
        yield 'max-screens-without-user-id' => ['max-screens-without-user-id', BadRequestException::class, 400, 'validation_failed'];
    }

    /** @param class-string<ApiException> $class */
    #[DataProvider('errors')]
    public function testErrorsFromTheRealAnswers(string $name, string $class, int $status, string $code): void
    {
        $f = Fixtures::otp($name);
        $response = Fixtures::record($f['response']);
        self::assertSame($status, $response['status'], 'the fixture changed');
        $error = Fixtures::record(Fixtures::record($response['body'])['error']);
        self::assertSame($code, $error['code'], 'the fixture changed');

        $e = self::thrown($class, fn () => $this->client(new FakeTransport(Fixtures::answer($f)))->createOtp(self::VIDEO_ID));
        self::assertInstanceOf(ApiException::class, $e);
        self::assertInstanceOf(OctaVideoException::class, $e);
        self::assertSame($status, $e->status);
        self::assertSame($status, $e->getCode());
        self::assertSame($code, $e->errorCode);
        self::assertSame("{$status} {$code}: {$error['message']}", $e->getMessage());
        self::assertSame($response['body'], $e->body);
    }

    public function testValidationFailedListsTheFields(): void
    {
        $f = Fixtures::otp('validation-failed');
        $e = self::thrown(BadRequestException::class, fn () => $this->client(new FakeTransport(Fixtures::answer($f)))->createOtp('not-a-uuid'));
        self::assertInstanceOf(ApiException::class, $e);
        $fields = Fixtures::record(Fixtures::record(Fixtures::record(Fixtures::record($f['response'])['body'])['error']))['field'];
        self::assertIsArray($fields);
        self::assertNotEmpty($e->fields);
        self::assertSame(json_encode($fields), json_encode($e->fields));
    }

    public function testAnAnswerThatIsNotTheApisJsonIsAnApiExceptionNotACrash(): void
    {
        $html = new Answer(502, 'Bad Gateway', ['content-type' => 'text/html'], '<html><body>Bad gateway</body></html>');
        $e = self::thrown(
            InternalServerException::class,
            fn () => $this->client(new FakeTransport($html, $html, $html))->createOtp(self::VIDEO_ID),
        );
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('unexpected_response', $e->errorCode);
        self::assertSame('502 unexpected_response: HTTP 502 Bad Gateway', $e->getMessage());
        self::assertSame('<html><body>Bad gateway</body></html>', $e->body);
    }

    public function testA2xxWithoutDataIsAnApiException(): void
    {
        $e = self::thrown(ApiException::class, fn () => $this->client(new FakeTransport(new Answer(200, 'OK', [], 'not json')))->createOtp(self::VIDEO_ID));
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('unexpected_response', $e->errorCode);
        self::assertSame(200, $e->status);
    }

    public function testA2xxWithDataButNoOtpIsAnApiExceptionCarryingTheRealStatus(): void
    {
        $e = self::thrown(ApiException::class, fn () => $this->client(new FakeTransport(Fixtures::json(201, ['data' => ['otp' => 'x']])))->createOtp(self::VIDEO_ID));
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame(201, $e->status);
        self::assertSame('unexpected_response', $e->errorCode);
        self::assertSame(['otp' => 'x'], $e->body);
    }

    public function testRetriesA503AndThenSucceeds(): void
    {
        $busy = Fixtures::json(503, ['error' => ['code' => 'unavailable', 'message' => 'Busy.']]);
        $transport = new FakeTransport($busy, Fixtures::answer(Fixtures::otp('created')));
        $otp = $this->client($transport)->createOtp(self::VIDEO_ID);
        self::assertCount(2, $transport->seen);
        self::assertNotSame('', $otp->otp);
        self::assertCount(1, $this->clock->sleeps);
        self::assertEqualsWithDelta(0.5, $this->clock->sleeps[0], 0.125 + 1e-9);
    }

    public function testWaitsRetryAfterOnA429AndGivesUpAfterMaxRetriesWithARateLimitException(): void
    {
        $limited = Fixtures::json(429, ['error' => ['code' => 'rate_limited', 'message' => 'Slow down.']], ['retry-after' => '2']);
        $transport = new FakeTransport($limited, $limited, $limited);
        $e = self::thrown(RateLimitException::class, fn () => $this->client($transport)->createOtp(self::VIDEO_ID));
        self::assertInstanceOf(ApiException::class, $e);
        self::assertSame('rate_limited', $e->errorCode);
        self::assertCount(3, $transport->seen);
        self::assertSame([2.0, 2.0], $this->clock->sleeps);
    }

    public function testNeverRetriesA500(): void
    {
        $transport = new FakeTransport(Fixtures::json(500, ['error' => ['code' => 'internal_error', 'message' => 'Boom.']]));
        self::thrown(InternalServerException::class, fn () => $this->client($transport)->createOtp(self::VIDEO_ID));
        self::assertCount(1, $transport->seen);
    }

    public function testRetriesANetworkFailureThenThrowsAConnectionExceptionWithTheReason(): void
    {
        $down = new TransportFailure(false, 'cURL error 7: Failed to connect to api.octavideo.tech port 443');
        $transport = new FakeTransport($down, $down, $down);
        $e = self::thrown(ConnectionException::class, fn () => $this->client($transport)->createOtp(self::VIDEO_ID));
        self::assertNotInstanceOf(TimeoutException::class, $e);
        self::assertCount(3, $transport->seen);
        self::assertStringContainsString("Couldn't reach https://api.octavideo.tech", $e->getMessage());
        self::assertStringContainsString('cURL error 7', $e->getMessage());
        self::assertCount(2, $this->clock->sleeps);
    }

    public function testTimesOutEachAttemptAndThrowsATimeoutException(): void
    {
        $slow = new TransportFailure(true, 'cURL error 28: Operation timed out after 250 milliseconds');
        $transport = new FakeTransport($slow, $slow);
        $e = self::thrown(TimeoutException::class, fn () => $this->client($transport, ['timeout' => 0.25, 'maxRetries' => 1])->createOtp(self::VIDEO_ID));
        self::assertStringContainsString('No answer from https://api.octavideo.tech within 0.25 s', $e->getMessage());
        self::assertSame([0.25, 0.25], array_map(static fn ($r) => $r->timeout, $transport->seen));
    }

    /** @return iterable<int, array{string, float|null}> */
    public static function retryAfterCases(): iterable
    {
        $table = Fixtures::load('retry-after');
        foreach (Fixtures::record($table)['cases'] ?? [] as $case) {
            $case = Fixtures::record($case);
            $wait = $case['wait_ms'];
            yield [(string) $case['header'], $wait === null ? null : ((int) $wait) / 1000];
        }
    }

    /** The table both other SDKs replay: whole seconds, capped at 30; anything else falls back to the backoff. */
    #[DataProvider('retryAfterCases')]
    public function testReadsRetryAfterAsTheSharedTableSays(string $header, ?float $seconds): void
    {
        $limited = Fixtures::json(429, ['error' => ['code' => 'rate_limited', 'message' => 'Slow down.']], ['retry-after' => $header]);
        $transport = new FakeTransport($limited, Fixtures::answer(Fixtures::otp('created')));
        $this->client($transport)->createOtp(self::VIDEO_ID);
        self::assertCount(1, $this->clock->sleeps);
        if ($seconds === null) {
            self::assertEqualsWithDelta(0.5, $this->clock->sleeps[0], 0.125 + 1e-9, 'the backoff');
        } else {
            self::assertSame($seconds, $this->clock->sleeps[0]);
        }
    }

    public function testEmbedUrlBuildsThePlayerAddressTheDocsUse(): void
    {
        $octa = $this->client(new FakeTransport());
        self::assertSame('https://player.octavideo.tech/embed/v%2F1?otp=a%2Bb', $octa->embedUrl('v/1', 'a+b'));
        $otp = new PlaybackOtp('OTP123', self::VIDEO_ID, new \DateTimeImmutable());
        self::assertSame('https://player.octavideo.tech/embed/' . self::VIDEO_ID . '?otp=OTP123', $octa->embedUrl($otp));
        $mine = $this->client(new FakeTransport(), ['playerUrl' => 'http://localhost:8081/']);
        self::assertSame('http://localhost:8081/embed/v?otp=o', $mine->embedUrl('v', 'o'));
        foreach ([['', 'o'], ['v', ''], ['v', null]] as [$video, $code]) {
            self::thrown(InvalidArgumentException::class, fn () => $octa->embedUrl($video, $code));
        }
    }

    public function testNeedsALibraryIdAndAKey(): void
    {
        foreach ([['', 'k'], ['  ', 'k'], ['.', 'k'], ['..', 'k'], ['lib', ''], ['lib', '   ']] as [$lib, $key]) {
            self::thrown(InvalidArgumentException::class, fn () => new OctaVideo($lib, $key));
        }
    }

    public function testRefusesATimeoutAndMaxRetriesThatMakeNoSense(): void
    {
        foreach ([0.0, -1.0, INF, NAN, 2_147_484.0] as $timeout) {
            self::thrown(InvalidArgumentException::class, fn () => new OctaVideo('lib', 'k', timeout: $timeout));
        }
        self::thrown(InvalidArgumentException::class, fn () => new OctaVideo('lib', 'k', maxRetries: -1));
        $octa = new OctaVideo('lib', 'k', timeout: 2.5, maxRetries: 0);
        self::assertSame(2.5, $octa->timeout);
        self::assertSame(0, $octa->maxRetries);
    }

    public function testRefusesAnApiUrlThatIsntAnHttpsAddressPlainHttpOnlyForLocalhost(): void
    {
        foreach (['http://api.octavideo.tech', 'ftp://api.octavideo.tech', 'api.octavideo.tech', '', 'https://', 'https://api.octavideo.tech/?x=1',
            'https://api.octavideo.tech/#x', 'https://api.octavideo.tech?', 'https://user:pass@api.octavideo.tech', 'https://user@api.octavideo.tech',
            "https://api.octavideo.tech\n", 'https://api octavideo.tech'] as $url) {
            self::thrown(InvalidArgumentException::class, fn () => new OctaVideo('lib', 'k', apiUrl: $url));
        }
        foreach (['http://localhost:8080' => 'http://localhost:8080', 'http://127.0.0.1:8080/' => 'http://127.0.0.1:8080',
            'http://[::1]:8080' => 'http://[::1]:8080', 'https://api.example.test/base//' => 'https://api.example.test/base'] as $url => $kept) {
            self::assertSame($kept, (new OctaVideo('lib', 'k', apiUrl: $url))->apiUrl);
        }
    }

    public function testAllowsAPlainHttpPlayerUrlItCarriesNoKeyButNotOtherSchemes(): void
    {
        self::assertSame('http://player.example.test', (new OctaVideo('lib', 'k', playerUrl: 'http://player.example.test'))->playerUrl);
        self::thrown(InvalidArgumentException::class, fn () => new OctaVideo('lib', 'k', playerUrl: 'javascript:alert(1)'));
    }
}
