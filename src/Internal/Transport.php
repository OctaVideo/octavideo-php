<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * Sends one API request, without retries. A request that gets no answer comes back as a TransportFailure rather than
 * an exception, so no stack trace ever holds the headers (they carry the key).
 *
 * @internal
 */
interface Transport
{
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
    ): Answer|TransportFailure;
}
