<?php

declare(strict_types=1);

namespace OctaVideo\Tests\Support;

final class SeenRequest
{
    /** @param array<string, string> $headers Names in lower case. */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly ?string $body,
        public readonly float $timeout,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** The body, decoded. */
    public function json(): mixed
    {
        return $this->body === null ? null : json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function path(): string
    {
        return (string) parse_url($this->url, PHP_URL_PATH);
    }

    /** The query as sorted [name, value] pairs, a repeated name once per value. @return list<array{string, string}> */
    public function queryPairs(): array
    {
        $pairs = [];
        $query = (string) parse_url($this->url, PHP_URL_QUERY);
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $pairs[] = [rawurldecode($name), rawurldecode($value)];
        }
        sort($pairs);
        return $pairs;
    }

    public function query(string $name): ?string
    {
        foreach ($this->queryPairs() as [$key, $value]) {
            if ($key === $name) {
                return $value;
            }
        }
        return null;
    }
}
