<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * Sends parts to storage, several at once.
 *
 * @internal
 */
interface PartPutter
{
    /** Starts one part's PUT: `$length` bytes of `$source` from `$offset`, to the signed address. */
    public function start(int $partNumber, #[\SensitiveParameter] string $url, Source $source, int $offset, int $length, float $timeout): void;

    /**
     * Lets the running PUTs go on until at least one has ended, or `$maxWait` seconds have passed.
     *
     * @return list<PutResult> The PUTs that ended.
     */
    public function wait(float $maxWait): array;

    /** Stops every PUT still running. */
    public function stopAll(): void;
}
