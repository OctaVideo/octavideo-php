<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * Where to PUT one part. The address works for one hour, and anyone who has it can write that part: don't log it.
 * var_dump and print_r show it without its query (the signature); `url` and json_encode give it whole, for the
 * browser that sends the part. var_export shows it whole too.
 */
final class PartUrl implements \JsonSerializable
{
    public function __construct(
        public readonly int $partNumber,
        public readonly string $url,
    ) {
    }

    /** @return array{partNumber: int, url: string} What var_dump and print_r show: the address without its signature. */
    public function __debugInfo(): array
    {
        $at = strpos($this->url, '?');
        return [
            'partNumber' => $this->partNumber,
            'url' => $at === false ? $this->url : substr($this->url, 0, $at) . '?<signature hidden>',
        ];
    }

    /** @return array{partNumber: int, url: string} */
    public function jsonSerialize(): array
    {
        return ['partNumber' => $this->partNumber, 'url' => $this->url];
    }
}
