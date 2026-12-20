<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

use OctaVideo\Exception\ApiException;
use OctaVideo\PartUrl;

/**
 * Part addresses, asked for a window at a time just before they're needed, and again once they're old.
 *
 * @internal
 */
final class PartUrlCache
{
    /** @var array<int, array{url: string, at: float}> */
    private array $cache = [];

    /** @param \Closure(int, int): list<PartUrl> $fetch Gets the addresses of parts `from` to `to`. */
    public function __construct(
        private readonly \Closure $fetch,
        private readonly int $partCount,
        private readonly int $window,
        private readonly float $maxAge,
        private readonly Clock $clock,
    ) {
    }

    public function get(int $part): string
    {
        $url = $this->fresh($part);
        if ($url !== null) {
            return $url;
        }
        // The time before asking: an address is never older than it looks.
        $at = $this->clock->now();
        $url = null;
        foreach (($this->fetch)($part, min($part + $this->window - 1, $this->partCount)) as $partUrl) {
            $this->cache[$partUrl->partNumber] = ['url' => $partUrl->url, 'at' => $at];
            if ($partUrl->partNumber === $part) {
                $url = $partUrl->url;
            }
        }
        // This part's address was made by the attempt that answered, just now: it's used even if the retries before
        // took longer than the age allowed. The others wait for their turn, and are asked for again if too old.
        return $url ?? throw new ApiException(200, 'unexpected_response', "The part URLs had no part {$part}.", [], null);
    }

    public function forget(int $part): void
    {
        unset($this->cache[$part]);
    }

    private function fresh(int $part): ?string
    {
        $entry = $this->cache[$part] ?? null;
        return $entry !== null && $this->clock->now() - $entry['at'] < $this->maxAge ? $entry['url'] : null;
    }
}
