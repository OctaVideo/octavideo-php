<?php

declare(strict_types=1);

namespace OctaVideo;

/**
 * A page of the library's videos. Cancelled uploads aren't listed; `getVideo()` still finds them (FAILED, CANCELLED).
 */
final class VideoList implements \JsonSerializable
{
    /**
     * @param list<VideoListItem>  $videos
     * @param array<string, int>   $counts How many videos each status would show for the same `q` and `collectionId`
     *                                     (not `ids` or `status`), e.g. `['READY' => 12, 'FAILED' => 1]`.
     */
    public function __construct(
        public readonly array $videos,
        public readonly int $page,
        public readonly int $perPage,
        /** How many videos match, on every page. */
        public readonly int $total,
        /** Pass it as `cursor` for the next page; null on the last one. */
        public readonly ?string $nextCursor,
        public readonly array $counts,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'videos' => $this->videos,
            'page' => $this->page,
            'perPage' => $this->perPage,
            'total' => $this->total,
            'nextCursor' => $this->nextCursor,
            // An object even when empty: json_encode([]) would give a list.
            'counts' => $this->counts === [] ? new \stdClass() : $this->counts,
        ];
    }
}
