<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

use OctaVideo\Chapter;
use OctaVideo\Exception\ApiException;
use OctaVideo\PartUrl;
use OctaVideo\PlaybackOtp;
use OctaVideo\Rendition;
use OctaVideo\Upload;
use OctaVideo\UploadedPart;
use OctaVideo\UploadProgress;
use OctaVideo\Video;
use OctaVideo\VideoDetails;
use OctaVideo\VideoList;
use OctaVideo\VideoListItem;

/**
 * Reads one answer's fields. Any field missing or of the wrong type makes the answer an `unexpected_response`.
 *
 * @internal
 */
final class Reader
{
    /** @param mixed $body What the exception carries as its body: the answer's data, or null to carry nothing. */
    public function __construct(private readonly int $status, private readonly mixed $body)
    {
    }

    public function fail(string $what): never
    {
        throw new ApiException($this->status, 'unexpected_response', "The answer had no {$what}.", [], $this->body);
    }

    /** @return array<string, mixed> */
    public function record(mixed $value, string $what): array
    {
        if (!Errors::isRecord($value)) {
            $this->fail($what);
        }
        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return list<mixed> */
    public function list(mixed $value, string $what): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->fail($what);
        }
        return $value;
    }

    /** @param array<string, mixed> $o */
    public function string(array $o, string $key): string
    {
        $value = $o[$key] ?? null;
        if (!is_string($value)) {
            $this->fail($key);
        }
        return $value;
    }

    /** @param array<string, mixed> $o */
    public function nullableString(array $o, string $key): ?string
    {
        $value = $o[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            $this->fail($key);
        }
        return $value;
    }

    /** @param array<string, mixed> $o */
    public function int(array $o, string $key): int
    {
        $value = $o[$key] ?? null;
        if (!is_int($value)) {
            $this->fail($key);
        }
        return $value;
    }

    /** @param array<string, mixed> $o */
    public function nullableInt(array $o, string $key): ?int
    {
        $value = $o[$key] ?? null;
        if ($value !== null && !is_int($value)) {
            $this->fail($key);
        }
        return $value;
    }

    /** @param array<string, mixed> $o */
    public function number(array $o, string $key): int|float
    {
        $value = $o[$key] ?? null;
        if (!is_int($value) && !(is_float($value) && is_finite($value))) {
            $this->fail($key);
        }
        return $value;
    }

    /** @param array<string, mixed> $o */
    public function nullableNumber(array $o, string $key): int|float|null
    {
        $value = $o[$key] ?? null;
        return $value === null ? null : $this->number($o, $key);
    }

    /** @param array<string, mixed> $o */
    public function date(array $o, string $key): \DateTimeImmutable
    {
        $text = $this->string($o, $key);
        // An ISO 8601 date and time, as the API writes it; not PHP's relative words ("now", "tomorrow").
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/D', $text) !== 1) {
            $this->fail($key);
        }
        try {
            return new \DateTimeImmutable($text);
        } catch (\Exception) {
            $this->fail($key);
        }
    }

    /** @return array{string, string, ?string, string, ?string, string, ?int, ?int, \DateTimeImmutable} */
    private function videoFields(mixed $value): array
    {
        $o = $this->record($value, 'video');
        return [
            $this->string($o, 'id'),
            $this->string($o, 'library_id'),
            $this->nullableString($o, 'collection_id'),
            $this->string($o, 'title'),
            $this->nullableString($o, 'description'),
            $this->string($o, 'status'),
            $this->nullableInt($o, 'declared_size_bytes'),
            $this->nullableInt($o, 'source_size_bytes'),
            $this->date($o, 'created_at'),
        ];
    }

    public function video(mixed $value): Video
    {
        return new Video(...$this->videoFields($value));
    }

    public function listItem(mixed $value): VideoListItem
    {
        $o = $this->record($value, 'video');
        return new VideoListItem(
            ...$this->videoFields($o),
            ...[
                $this->nullableString($o, 'error'),
                $this->nullableNumber($o, 'duration_s'),
                $this->nullableString($o, 'poster_url'),
            ],
        );
    }

    public static function otp(int $status, mixed $data): PlaybackOtp
    {
        $r = new self($status, $data);
        $o = Errors::isRecord($data) ? $data : [];
        /** @var array<string, mixed> $o */
        if (!is_string($o['otp'] ?? null) || !is_string($o['video_id'] ?? null) || !is_string($o['expires_at'] ?? null)) {
            throw new ApiException($status, 'unexpected_response', 'The answer had no otp, video_id or expires_at.', [], $data);
        }
        return new PlaybackOtp($o['otp'], $o['video_id'], $r->date($o, 'expires_at'));
    }

    public static function videoOf(int $status, mixed $data): Video
    {
        return (new self($status, $data))->video($data);
    }

    public static function videoList(int $status, mixed $data, mixed $meta): VideoList
    {
        $r = new self($status, ['data' => $data, 'meta' => $meta]);
        $m = $r->record($meta, 'meta');
        $counts = [];
        foreach ($r->record($m['counts'] ?? [], 'counts') as $name => $count) {
            if (is_int($count)) {
                $counts[(string) $name] = $count;
            }
        }
        $videos = [];
        foreach ($r->list($data, 'list of videos') as $video) {
            $videos[] = $r->listItem($video);
        }
        return new VideoList(
            $videos,
            $r->int($m, 'page'),
            $r->int($m, 'per_page'),
            $r->int($m, 'total'),
            $r->nullableString($m, 'next_cursor'),
            $counts,
        );
    }

    public static function videoDetails(int $status, mixed $data): VideoDetails
    {
        $r = new self($status, $data);
        $o = $r->record($data, 'video');
        // Chapters are stored as the console sent them: keep only the well-formed ones.
        $chapters = [];
        foreach (is_array($o['chapters'] ?? null) ? $o['chapters'] : [] as $chapter) {
            $start = is_array($chapter) ? ($chapter['start_seconds'] ?? null) : null;
            $title = is_array($chapter) ? ($chapter['title'] ?? null) : null;
            if ((is_int($start) || (is_float($start) && is_finite($start))) && is_string($title)) {
                $chapters[] = new Chapter($start, $title);
            }
        }
        $renditions = [];
        foreach (($o['renditions'] ?? null) === null ? [] : $r->list($o['renditions'], 'renditions') as $value) {
            $x = $r->record($value, 'rendition');
            $renditions[] = new Rendition(
                $r->string($x, 'resolution'),
                $r->string($x, 'codec'),
                $r->int($x, 'bitrate_kbps'),
                $r->nullableInt($x, 'size_bytes'),
            );
        }
        return new VideoDetails(
            ...$r->videoFields($o),
            ...[
                $r->nullableString($o, 'error'),
                $r->nullableNumber($o, 'duration_s'),
                $r->nullableString($o, 'transcript_status') ?? '',
                $chapters,
                $renditions,
                $r->nullableInt($o, 'part_size_bytes'),
                $r->nullableInt($o, 'part_count'),
                $r->nullableString($o, 'poster_url'),
            ],
        );
    }

    public static function upload(int $status, mixed $data): Upload
    {
        $r = new self($status, $data);
        $o = $r->record($data, 'upload');
        return new Upload(...$r->videoFields($o), ...[$r->int($o, 'part_size_bytes'), $r->int($o, 'part_count')]);
    }

    /** @return list<PartUrl> */
    public static function partUrls(int $status, mixed $data): array
    {
        // No body in its exceptions: the answer holds signed addresses, which give write access to the parts.
        $r = new self($status, null);
        $urls = [];
        foreach ($r->list($data, 'part URLs') as $value) {
            $o = $r->record($value, 'part URL');
            $urls[] = new PartUrl($r->int($o, 'part_number'), $r->string($o, 'url'));
        }
        return $urls;
    }

    public static function uploadProgress(int $status, mixed $data): UploadProgress
    {
        $r = new self($status, $data);
        $o = $r->record($data, 'upload progress');
        $parts = [];
        foreach ($r->list($o['parts'] ?? null, 'parts') as $value) {
            $p = $r->record($value, 'part');
            $parts[] = new UploadedPart($r->int($p, 'part_number'), $r->string($p, 'etag'), $r->int($p, 'size_bytes'));
        }
        $missing = [];
        foreach ($r->list($o['missing_parts'] ?? null, 'missing parts') as $n) {
            if (!is_int($n)) {
                $r->fail('missing parts');
            }
            $missing[] = $n;
        }
        return new UploadProgress(
            $r->string($o, 'video_id'),
            $r->string($o, 'status'),
            $r->int($o, 'declared_size_bytes'),
            $r->int($o, 'part_size_bytes'),
            $r->int($o, 'part_count'),
            $r->int($o, 'uploaded_bytes'),
            $r->int($o, 'uploaded_part_count'),
            $r->number($o, 'progress_percent'),
            $parts,
            $missing,
        );
    }
}
