<?php

declare(strict_types=1);

namespace OctaVideo;

final class Chapter implements \JsonSerializable
{
    public function __construct(
        public readonly int|float $startSeconds,
        public readonly string $title,
    ) {
    }

    /** @return array{startSeconds: int|float, title: string} */
    public function jsonSerialize(): array
    {
        return ['startSeconds' => $this->startSeconds, 'title' => $this->title];
    }
}
