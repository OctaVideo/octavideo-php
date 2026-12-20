<?php

declare(strict_types=1);

namespace OctaVideo\Tests\Support;

use OctaVideo\Internal\Answer;

/**
 * The real API's answers, recorded on a local stack (the repo's fixtures/, which the Node and .NET suites replay
 * too, so the SDKs can't drift from the API or from each other).
 */
final class Fixtures
{
    public const LIBRARY_ID = '7a6dcab9-b996-4051-a729-00094e0d3f8b';
    public const API_KEY = 'ovk_test-key-that-must-never-leak';

    public static function dir(): string
    {
        return dirname(__DIR__, 3) . '/fixtures';
    }

    /** @return array<string, mixed> */
    public static function load(string $path): array
    {
        $text = file_get_contents(self::dir() . "/{$path}.json");
        if ($text === false) {
            throw new \RuntimeException("No fixture {$path}.");
        }
        $fixture = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($fixture)) {
            throw new \RuntimeException("Fixture {$path} isn't an object.");
        }
        /** @var array<string, mixed> $fixture */
        return $fixture;
    }

    /** @return array<string, mixed> */
    public static function otp(string $name): array
    {
        return self::load("otp/{$name}");
    }

    /** @return array<string, mixed> */
    public static function video(string $name): array
    {
        return self::load("videos/{$name}");
    }

    /** The fixture's recorded answer. A 204 has no body. @param array<string, mixed> $fixture */
    public static function answer(array $fixture): Answer
    {
        $response = self::record($fixture['response'] ?? null);
        $body = $response['body'] ?? null;
        $headers = [];
        foreach (self::record($response['headers'] ?? []) as $name => $value) {
            $headers[strtolower((string) $name)] = is_string($value) ? $value : '';
        }
        $status = $response['status'] ?? 0;
        return new Answer(
            is_int($status) ? $status : 0,
            '',
            $headers,
            $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /** The recorded answer's `data`. @param array<string, mixed> $fixture @return array<string, mixed> */
    public static function data(array $fixture): array
    {
        $body = self::record(self::record($fixture['response'] ?? null)['body'] ?? null);
        return self::record($body['data'] ?? null);
    }

    /** @param array<string, mixed> $fixture @return array<string, mixed> */
    public static function request(array $fixture): array
    {
        return self::record($fixture['request'] ?? null);
    }

    /** @return array<string, mixed> */
    public static function record(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \RuntimeException('Not an object.');
        }
        /** @var array<string, mixed> $value */
        return $value;
    }

    /** A JSON answer made in the test. */
    public static function json(int $status, mixed $body, array $headers = []): Answer
    {
        /** @var array<string, string> $headers */
        return new Answer(
            $status,
            '',
            ['content-type' => 'application/json'] + $headers,
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }
}
