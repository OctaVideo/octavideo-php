<?php

declare(strict_types=1);

namespace OctaVideo\Tests;

use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\ConnectionException;
use OctaVideo\Exception\NotFoundException;
use OctaVideo\Exception\TimeoutException;
use OctaVideo\OctaVideo;
use OctaVideo\Tests\Support\Fixtures;
use OctaVideo\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

/** The client's API requests over real cURL, to a real HTTP server. */
final class CurlTransportTest extends TestCase
{
    private TestServer $server;

    protected function setUp(): void
    {
        $this->server = new TestServer();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    private function client(string $route, float $timeout = 10.0, int $maxRetries = 2, ?string $apiUrl = null): OctaVideo
    {
        return new OctaVideo(Fixtures::LIBRARY_ID, Fixtures::API_KEY, apiUrl: $apiUrl ?? $this->server->url($route), timeout: $timeout, maxRetries: $maxRetries);
    }

    private static function assertNoKey(\Throwable $e): void
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            self::assertStringNotContainsString(Fixtures::API_KEY, $x->getMessage());
            self::assertStringNotContainsString(Fixtures::API_KEY, $x->getTraceAsString());
        }
    }

    public function testSendsTheRequestAsTheApiExpectsIt(): void
    {
        $octa = $this->client('/api/otp');
        $otp = $octa->createOtp('539f0de9-3bb6-402b-8dc3-a0c6ce208744', ttl: 300);
        self::assertStringStartsWith('OTP', $otp->otp);

        [$request] = $this->server->requests();
        self::assertSame(['POST', '/api/otp/v1/' . Fixtures::LIBRARY_ID . '/otp'], [$request['method'], $request['target']]);
        $headers = TestServer::headers($request);
        ksort($headers);
        self::assertSame(['accept', 'authorization', 'content-length', 'content-type', 'host', 'user-agent'], array_keys($headers));
        self::assertSame('application/json', $headers['accept']);
        self::assertSame('Bearer ' . Fixtures::API_KEY, $headers['authorization']);
        self::assertSame('application/json', $headers['content-type']);
        self::assertSame('octavideo-php/' . OctaVideo::VERSION, $headers['user-agent']);
        $body = '{"video_id":"539f0de9-3bb6-402b-8dc3-a0c6ce208744","ttl":300}';
        self::assertSame([strlen($body), md5($body)], [$request['length'], $request['md5']]);
    }

    public function testAGetAfterAPostOnTheSameHandleHasNoBodyAndADeleteIsADelete(): void
    {
        $octa = $this->client('/api/status/404');
        foreach ([
            static fn () => $octa->createOtp('v'),
            static fn () => $octa->getVideo('v'),
            static fn () => $octa->abortUpload('v'),
        ] as $call) {
            try {
                $call();
                self::fail('No exception.');
            } catch (NotFoundException $e) {
                self::assertSame('status_404', $e->errorCode);
            }
        }
        $requests = $this->server->requests();
        self::assertSame(['POST', 'GET', 'DELETE'], array_column($requests, 'method'));
        self::assertSame([0, 0], [$requests[1]['length'], $requests[2]['length']]);
        self::assertArrayNotHasKey('content-type', TestServer::headers($requests[1]));
        self::assertArrayNotHasKey('content-length', TestServer::headers($requests[1]));
    }

    public function testAnAnswerThatStallsIsATimeoutRetriedLikeALostConnection(): void
    {
        $started = microtime(true);
        try {
            $this->client('/api/stall', timeout: 0.4, maxRetries: 1)->createOtp('v');
            self::fail('No exception.');
        } catch (TimeoutException $e) {
            self::assertStringContainsString('within 0.4 s (cURL error 28', $e->getMessage());
            self::assertNoKey($e);
        }
        self::assertCount(2, $this->server->requests());
        self::assertLessThan(5.0, microtime(true) - $started);
    }

    public function testAnAnswerCutOffIsAConnectionExceptionAfterTheRetries(): void
    {
        try {
            $this->client('/api/cut', maxRetries: 1)->createOtp('v');
            self::fail('No exception.');
        } catch (ConnectionException $e) {
            self::assertNotInstanceOf(TimeoutException::class, $e);
            self::assertStringContainsString("Couldn't reach " . $this->server->url('/api/cut') . ' (cURL error 18', $e->getMessage());
            self::assertNoKey($e);
        }
        self::assertCount(2, $this->server->requests());
    }

    public function testAnApiNobodyListensOnIsAConnectionException(): void
    {
        $url = 'http://127.0.0.1:' . TestServer::closedPort();
        try {
            $this->client('', maxRetries: 0, apiUrl: $url)->createOtp('v');
            self::fail('No exception.');
        } catch (ConnectionException $e) {
            self::assertNotInstanceOf(TimeoutException::class, $e);
            self::assertStringContainsString("Couldn't reach {$url} (cURL error 7", $e->getMessage());
            self::assertNoKey($e);
        }
    }

    public function testA503WithRetryAfterIsRetriedThenItsError(): void
    {
        try {
            $this->client('/api/status/503', maxRetries: 2)->getVideo('v');
            self::fail('No exception.');
        } catch (ApiException $e) {
            self::assertSame([503, 'status_503'], [$e->status, $e->errorCode]);
            self::assertSame(503, $e->getCode());
        }
        self::assertCount(3, $this->server->requests());
    }
}
