<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * The client's I/O: how it sends requests and parts, and how it tells time. The SDK's own tests replace it.
 *
 * @internal
 */
final class Runtime
{
    /** @var \Closure(): PartPutter */
    private readonly \Closure $putters;

    /** @param (\Closure(): PartPutter)|null $putters Makes a PartPutter for each upload. */
    public function __construct(
        public readonly Transport $transport = new CurlTransport(),
        public readonly Clock $clock = new SystemClock(),
        ?\Closure $putters = null,
    ) {
        $clock = $this->clock;
        $this->putters = $putters ?? static fn (): PartPutter => new CurlPartPutter($clock);
    }

    public function putter(): PartPutter
    {
        return ($this->putters)();
    }
}
