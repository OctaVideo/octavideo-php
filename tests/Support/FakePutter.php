<?php

declare(strict_types=1);

namespace OctaVideo\Tests\Support;

use OctaVideo\Internal\PartPutter;
use OctaVideo\Internal\PutResult;
use OctaVideo\Internal\Source;

/**
 * Part PUTs that end as a function says, reading the bytes each would send. Each `wait()` ends the PUTs started
 * longest ago, `$perWait` at a time.
 */
final class FakePutter implements PartPutter
{
    /** @var list<array{part: int, url: string, bytes: string, attempt: int}> Every PUT started, in order. */
    public array $started = [];
    public int $maxInFlight = 0;
    public int $stops = 0;
    /** @var list<array{int, string, string}> Running: part, url, bytes. */
    private array $running = [];
    /** @var array<int, int> */
    private array $attempts = [];

    /**
     * @param \Closure(int, int, string, string): PutResult|null $answer Given the part, its attempt (from 0), its
     *                                                                   address and its bytes. Default: a 200 with an
     *                                                                   ETag made from the bytes.
     */
    public function __construct(private readonly ?\Closure $answer = null, private readonly int $perWait = 1)
    {
    }

    public function start(int $partNumber, string $url, Source $source, int $offset, int $length, float $timeout): void
    {
        $bytes = $source->read($offset, $length);
        $attempt = $this->attempts[$partNumber] ?? 0;
        $this->attempts[$partNumber] = $attempt + 1;
        $this->started[] = ['part' => $partNumber, 'url' => $url, 'bytes' => $bytes, 'attempt' => $attempt];
        $this->running[] = [$partNumber, $url, $bytes];
        $this->maxInFlight = max($this->maxInFlight, count($this->running));
    }

    public function wait(float $maxWait): array
    {
        $ended = [];
        for ($i = 0; $i < $this->perWait && $this->running !== []; $i++) {
            [$n, $url, $bytes] = array_shift($this->running);
            $attempt = $this->attempts[$n] - 1;
            $ended[] = $this->answer !== null
                ? ($this->answer)($n, $attempt, $url, $bytes)
                : self::ok($n, $bytes);
        }
        return $ended;
    }

    public function stopAll(): void
    {
        $this->stops++;
        $this->running = [];
    }

    public static function ok(int $part, string $bytes): PutResult
    {
        return new PutResult($part, 200, '"' . md5($bytes) . '"');
    }

    /** @return list<int> The parts started, in order. */
    public function parts(): array
    {
        return array_map(static fn (array $s): int => $s['part'], $this->started);
    }
}
