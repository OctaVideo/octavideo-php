<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

use OctaVideo\Exception\InvalidArgumentException;

/**
 * The file being uploaded: a path on disk, or a readable, seekable stream. Parts are read from it at their offsets,
 * a little at a time, so an upload never holds a whole part in memory.
 *
 * @internal
 */
final class Source
{
    private const HASH_CHUNK = 256 * 1024;

    /** @param resource $handle */
    private function __construct(
        private $handle,
        public readonly int $size,
        private readonly bool $owned,
        public readonly string $name,
    ) {
    }

    /** @param mixed $file A path, or a stream resource (fopen's). */
    public static function open(mixed $file): self
    {
        if (is_resource($file) && get_resource_type($file) === 'stream') {
            $meta = stream_get_meta_data($file);
            if (!$meta['seekable'] || !str_contains($meta['mode'], 'r') && !str_contains($meta['mode'], '+')) {
                throw new InvalidArgumentException('The stream must be readable and seekable, like fopen($path, \'rb\').');
            }
            return new self($file, self::sizeOf($file, 'The stream'), false, 'The stream');
        }
        if (!is_string($file) || $file === '') {
            throw new InvalidArgumentException('The file must be a path or a stream (fopen($path, \'rb\')).');
        }
        error_clear_last();
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            $why = error_get_last()['message'] ?? 'it could not be opened';
            throw new InvalidArgumentException("Can't open {$file}: {$why}");
        }
        try {
            return new self($handle, self::sizeOf($handle, $file), true, $file);
        } catch (\Throwable $e) {
            fclose($handle);
            throw $e;
        }
    }

    /** @param resource $handle */
    private static function sizeOf($handle, string $name): int
    {
        $stat = fstat($handle);
        if ($stat === false) {
            throw new InvalidArgumentException("Can't read {$name}'s size.");
        }
        // A regular file (S_IFREG). php://temp and php://memory streams have no mode: their size is still right.
        $mode = $stat['mode'];
        if ($mode !== 0 && ($mode & 0170000) !== 0100000) {
            throw new InvalidArgumentException("{$name} isn't a file.");
        }
        return $stat['size'];
    }

    /**
     * Up to `$length` bytes from `$offset`: fewer only at the end of the file.
     */
    public function read(int $offset, int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        if (fseek($this->handle, $offset) !== 0) {
            throw new InvalidArgumentException("Can't read {$this->name} at byte {$offset}.");
        }
        $bytes = '';
        while (($left = $length - strlen($bytes)) > 0) {
            $chunk = fread($this->handle, max(1, $left));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $bytes .= $chunk;
        }
        return $bytes;
    }

    /** The MD5 of `$length` bytes from `$offset`, in hex, read a little at a time. */
    public function md5(int $offset, int $length): string
    {
        $hash = hash_init('md5');
        while ($length > 0) {
            $bytes = $this->read($offset, min($length, self::HASH_CHUNK));
            if ($bytes === '') {
                break; // the file got shorter
            }
            hash_update($hash, $bytes);
            $offset += strlen($bytes);
            $length -= strlen($bytes);
        }
        return hash_final($hash);
    }

    /** Closes the file if the SDK opened it; a stream the caller gave stays open. */
    public function close(): void
    {
        if ($this->owned && is_resource($this->handle)) {
            fclose($this->handle);
        }
    }
}
