<?php

declare(strict_types=1);

namespace OctaVideo\Tests\Support;

use OctaVideo\Internal\Answer;
use OctaVideo\Internal\Transport;
use OctaVideo\Internal\TransportFailure;

/**
 * The customer API's upload routes for one video, answering by method and path, as the recorded answers do. Part
 * addresses point at `$storageUrl`, each with a signature that must never show up anywhere.
 */
final class FakeApi implements Transport
{
    public const VIDEO_ID = '8219d108-7c67-4f41-be4d-ace5e6b50cca';
    public const SIGNATURE = 'sig-must-not-leak';

    /** @var list<SeenRequest> */
    public array $seen = [];

    /**
     * @param (\Closure(): Answer)|null           $progress The answer to GET …/upload.
     * @param (\Closure(int, int): Answer)|null   $parts    The answer to GET …/upload/parts, given from and to.
     * @param list<array<string, mixed>>          $list     The library's unfinished uploads: rows made with row().
     */
    public function __construct(
        private readonly int $size,
        private readonly int $partSize,
        public string $storageUrl = 'http://127.0.0.1:9/put/ok',
        private readonly ?\Closure $progress = null,
        private readonly ?\Closure $parts = null,
        public array $list = [],
    ) {
    }

    /** @return array<string, mixed> The video as the API's answers carry it. */
    public function video(string $status): array
    {
        return [
            ...Fixtures::data(Fixtures::video('create-upload')),
            'id' => self::VIDEO_ID,
            'title' => 'Lesson 1',
            'status' => $status,
            'declared_size_bytes' => $this->size,
            'part_size_bytes' => $this->partSize,
            'part_count' => (int) ceil($this->size / $this->partSize),
        ];
    }

    /**
     * A row of the list, as an upload that stopped leaves it.
     *
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    public function row(array $over = []): array
    {
        $row = [...$this->video('UPLOADING'), 'description' => null, 'collection_id' => null, 'error' => null, 'duration_s' => null, ...$over];
        unset($row['part_size_bytes'], $row['part_count']); // the list doesn't say
        return $row;
    }

    public function partUrl(int $n): string
    {
        return "{$this->storageUrl}/bucket/key?partNumber={$n}&X-Amz-Signature=" . self::SIGNATURE;
    }

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeout): Answer|TransportFailure
    {
        $named = [];
        foreach ($headers as $line) {
            [$name, $value] = explode(':', $line, 2);
            $named[strtolower(trim($name))] = trim($value);
        }
        $request = new SeenRequest($method, $url, $named, $body, $timeout);
        $this->seen[] = $request;

        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $base = '/v1/' . Fixtures::LIBRARY_ID . '/videos';
        $video = $base . '/' . self::VIDEO_ID;
        return match ("{$method} {$path}") {
            "GET {$base}" => Fixtures::json(200, [
                'data' => $this->list,
                'meta' => ['page' => 1, 'per_page' => 100, 'total' => count($this->list), 'next_cursor' => null, 'counts' => (object) []],
            ]),
            "POST {$base}" => Fixtures::json(201, ['data' => $this->video('UPLOADING')]),
            "GET {$video}/upload/parts" => $this->parts !== null
                ? ($this->parts)((int) $query['from'], (int) $query['to'])
                : Fixtures::json(200, ['data' => array_map(
                    fn (int $n): array => ['part_number' => $n, 'url' => $this->partUrl($n)],
                    range((int) $query['from'], (int) $query['to']),
                )]),
            "POST {$video}/upload/complete" => Fixtures::json(202, ['data' => ['source_size_bytes' => $this->size] + $this->video('QUEUED')]),
            "GET {$video}/upload" => $this->progress !== null
                ? ($this->progress)()
                : Fixtures::json(404, ['error' => ['code' => 'not_found', 'message' => 'No progress route.']]),
            "GET {$video}" => Fixtures::json(200, ['data' => [
                ...$this->video('QUEUED'),
                'error' => null,
                'duration_s' => null,
                'transcript_status' => 'NONE',
                'chapters' => [],
                'renditions' => [],
            ]]),
            default => Fixtures::json(404, ['error' => ['code' => 'not_found', 'message' => "No route {$method} {$path}"]]),
        };
    }

    /** How many uploads were started. */
    public function creates(): int
    {
        return count(array_filter($this->calls('/videos'), static fn (SeenRequest $r): bool => $r->method === 'POST'));
    }

    /** @return list<SeenRequest> */
    public function calls(string $pathEnd): array
    {
        return array_values(array_filter(
            $this->seen,
            static fn (SeenRequest $r): bool => str_ends_with((string) parse_url($r->url, PHP_URL_PATH), $pathEnd),
        ));
    }
}
