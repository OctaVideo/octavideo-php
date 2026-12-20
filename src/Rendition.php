<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * One version of the video the encoder made. A video has none until it's READY.
 */
final class Rendition implements \JsonSerializable
{
    public function __construct(
        /** `1080p`, `720p`, `480p` or `360p`, or the source's own height when it's shorter. */
        public readonly string $resolution,
        public readonly string $codec,
        public readonly int $bitrateKbps,
        public readonly ?int $sizeBytes,
    ) {
    }

    /** @return array{resolution: string, codec: string, bitrateKbps: int, sizeBytes: int|null} */
    public function jsonSerialize(): array
    {
        return [
            'resolution' => $this->resolution,
            'codec' => $this->codec,
            'bitrateKbps' => $this->bitrateKbps,
            'sizeBytes' => $this->sizeBytes,
        ];
    }
}
