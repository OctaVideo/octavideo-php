<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

use OctaVideo\Exception\ApiException;
use OctaVideo\Exception\ConnectionException;
use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Exception\TimeoutException;

/**
 * Parts' PUTs to storage, several at once over one cURL multi handle. Each sends the part's bytes and their length,
 * and nothing else: no key, no content type, no `Expect`. Over HTTP/1.1, one connection a part, as the other SDKs
 * send them. No message ever holds a part's address: it holds a signature.
 *
 * @internal
 */
final class CurlPartPutter implements PartPutter
{
    /** How much of a part's answer is kept: storage's error is a short XML document. */
    private const MAX_ANSWER_BYTES = 64 * 1024;

    private ?\CurlMultiHandle $multi = null;
    /** @var array<int, PutState> By the cURL handle's object ID. */
    private array $running = [];
    /**
     * @var list<array{int, string}> Ended before they started: the part, and why ('scheme' for an address that isn't
     *                               http(s), 'curl' when cURL couldn't start). Their exceptions are made in wait(),
     *                               never in start(), whose trace would show the address among its arguments.
     */
    private array $ended = [];

    public function __construct(private readonly Clock $clock = new SystemClock())
    {
    }

    public function start(int $partNumber, #[\SensitiveParameter] string $url, Source $source, int $offset, int $length, float $timeout): void
    {
        // Nothing in here throws: the address is one of this frame's arguments.
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($url === '' || ($scheme !== 'https' && $scheme !== 'http')) {
            $this->ended[] = [$partNumber, 'scheme'];
            return;
        }

        $state = new PutState($partNumber, $url, $timeout);
        $handle = curl_init();
        if ($handle === false) {
            $this->ended[] = [$partNumber, 'curl'];
            return;
        }
        $sent = 0;
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_UPLOAD => true, // PUT
            CURLOPT_INFILESIZE => $length, // a Content-Length, not chunked
            CURLOPT_READFUNCTION => static function (\CurlHandle $handle, mixed $unused, int $max) use ($source, $offset, $length, &$sent, $state): string {
                $want = min($max, $length - $sent);
                if ($want <= 0) {
                    return '';
                }
                $bytes = $source->read($offset + $sent, $want);
                if (strlen($bytes) < $want) {
                    $state->shrunk = true; // the file got shorter: this PUT can't be right
                    return '';
                }
                $sent += strlen($bytes);
                return $bytes;
            },
            // Each empty header removes one cURL would add.
            CURLOPT_HTTPHEADER => ['Expect:', 'Accept:', 'Content-Type:'],
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => Duration::milliseconds($timeout),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use ($state): int {
                $text = rtrim($line, "\r\n");
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $text, $status) === 1) {
                    $state->etag = null; // a new answer: only the last one counts
                    $state->answered = false;
                    $state->final = (int) $status[1] >= 200;
                } elseif ($text === '') {
                    $state->answered = $state->final;
                } elseif (stripos($text, 'etag:') === 0) {
                    $value = trim(substr($text, 5));
                    $state->etag = $value !== '' ? $value : null;
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $data) use ($state): int {
                $room = self::MAX_ANSWER_BYTES - strlen($state->answer);
                if ($room > 0) {
                    $state->answer .= substr($data, 0, $room);
                }
                return strlen($data); // read on to the end, keeping only the start
            },
        ]);
        $multi = $this->multi ??= curl_multi_init();
        if (curl_multi_add_handle($multi, $handle) !== CURLM_OK) {
            curl_reset($handle);
            $this->ended[] = [$partNumber, 'curl'];
            return;
        }
        $this->running[spl_object_id($handle)] = $state;
        $state->handle = $handle;
    }

    public function wait(float $maxWait): array
    {
        if ($this->ended !== []) {
            $ended = [];
            foreach ($this->ended as [$n, $why]) {
                $ended[] = new PutResult($n, failure: $why === 'scheme'
                    ? new ApiException(200, 'unexpected_response', "The address for part {$n} isn't an http(s) URL.")
                    : new ConnectionException("Part {$n}: cURL couldn't start."));
            }
            $this->ended = [];
            return $ended;
        }
        if ($this->multi === null || $this->running === []) {
            $this->clock->sleep($maxWait);
            return [];
        }
        $deadline = $this->clock->now() + $maxWait;
        while (true) {
            do {
                $status = curl_multi_exec($this->multi, $active);
            } while ($status === CURLM_CALL_MULTI_PERFORM);

            $ended = [];
            while (($info = curl_multi_info_read($this->multi)) !== false) {
                if ($info['msg'] === CURLMSG_DONE && $info['handle'] instanceof \CurlHandle && is_int($info['result'])) {
                    $ended[] = $this->finish($info['handle'], $info['result']);
                }
            }
            if ($ended !== []) {
                return $ended;
            }
            $left = $deadline - $this->clock->now();
            if ($left <= 0) {
                return [];
            }
            if (curl_multi_select($this->multi, min($left, 1.0)) === -1) {
                $this->clock->sleep(min($left, 0.01)); // nothing to wait on yet
            }
        }
    }

    public function stopAll(): void
    {
        foreach ($this->running as $state) {
            if ($state->handle !== null) {
                $this->release($state);
            }
        }
        $this->running = [];
        $this->ended = [];
    }

    /**
     * Takes the handle off the multi handle and drops its callbacks, which hold the state that holds the handle: the
     * handle and its connection are freed now, not at the next garbage collection.
     */
    private function release(PutState $state): void
    {
        $handle = $state->handle;
        if ($handle === null) {
            return;
        }
        if ($this->multi !== null) {
            curl_multi_remove_handle($this->multi, $handle);
        }
        curl_reset($handle);
        $state->handle = null;
    }

    /** Its exceptions are made here: this frame's arguments are the handle and cURL's code, never the address. */
    private function finish(\CurlHandle $handle, int $result): PutResult
    {
        $state = $this->running[spl_object_id($handle)];
        unset($this->running[spl_object_id($handle)]);
        try {
            $n = $state->partNumber;
            if ($state->shrunk) {
                return new PutResult($n, failure: new InvalidArgumentException('The file got shorter while it was uploading.'));
            }
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            // Storage may refuse a part before reading it all, then close: the write fails, but its answer came, and
            // decides. A failure with no whole answer (or a 2xx that didn't end cleanly) is a lost connection.
            $answered = $state->answered && $status >= 300;
            if ($result !== CURLE_OK && !$answered) {
                $detail = $this->detail($handle, $result, $state->url);
                return new PutResult($n, failure: $result === CURLE_OPERATION_TIMEDOUT
                    ? new TimeoutException("Part {$n}: no answer from storage within " . Duration::text($state->timeout) . " s ({$detail}).")
                    : new ConnectionException("Part {$n}: couldn't reach storage ({$detail})."));
            }
            $code = preg_match('~<Code>([^<]{1,100})</Code>~', $state->answer, $match) === 1 ? $match[1] : '';
            return new PutResult($n, $status, $state->etag, $code);
        } finally {
            $this->release($state);
        }
    }

    /** cURL's reason, without the address in case it ever names it: it holds a signature. */
    private function detail(\CurlHandle $handle, int $result, string $url): string
    {
        $message = curl_error($handle);
        $text = sprintf('cURL error %d: %s', $result, $message !== '' ? $message : curl_strerror($result));
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $text = str_replace($url, '<part address>', $text);
        return $query !== '' ? str_replace($query, '<signature>', $text) : $text;
    }
}
