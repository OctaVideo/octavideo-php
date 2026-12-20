<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * The API's requests, over cURL. One handle for the client's life, so its connection is reused.
 *
 * @internal
 */
final class CurlTransport implements Transport
{
    private ?\CurlHandle $handle = null;

    /**
     * @param 'GET'|'POST'|'DELETE' $method
     * @param list<string>          $headers
     */
    public function send(
        string $method,
        string $url,
        #[\SensitiveParameter] array $headers,
        ?string $body,
        float $timeout,
    ): Answer|TransportFailure {
        if ($url === '') {
            return new TransportFailure(false, 'No address to send to.');
        }
        // Nothing in here throws: the headers, which carry the key, are one of this frame's arguments.
        $handle = $this->handle ?? curl_init();
        if ($handle === false) {
            return new TransportFailure(false, "cURL couldn't start.");
        }
        $this->handle = $handle;
        curl_reset($handle); // keeps the open connection

        $reason = '';
        $received = [];
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            // The whole attempt, answer included: a body that stalls fails it like a lost connection.
            CURLOPT_TIMEOUT_MS => Duration::milliseconds($timeout),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$reason, &$received): int {
                if (preg_match('~^HTTP/\S+\s+\d{3}(?:\s+(.*))?$~D', rtrim($line, "\r\n"), $status) === 1) {
                    // A new answer (after a 100 Continue, or through a proxy): only the last one counts.
                    $reason = trim($status[1] ?? '');
                    $received = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    $value = trim($value);
                    $received[$name] = isset($received[$name]) ? "{$received[$name]}, {$value}" : $value;
                }
                return strlen($line);
            },
        ];
        if ($method === 'GET') {
            $options[CURLOPT_HTTPGET] = true;
        } else {
            $options[CURLOPT_CUSTOMREQUEST] = $method;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);

        $text = curl_exec($handle);
        $errno = curl_errno($handle);
        if ($errno !== 0 || !is_string($text)) {
            $message = curl_error($handle);
            return new TransportFailure(
                $errno === CURLE_OPERATION_TIMEDOUT,
                sprintf('cURL error %d: %s', $errno, $message !== '' ? $message : curl_strerror($errno)),
            );
        }
        /** @var array<string, string> $received */
        return new Answer((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $reason, $received, $text);
    }
}
