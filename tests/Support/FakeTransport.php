<?php

declare(strict_types=1);

namespace OctaVideo\Tests\Support;

use OctaVideo\Internal\Answer;
use OctaVideo\Internal\Transport;
use OctaVideo\Internal\TransportFailure;

/**
 * Answers from a list, one a call, and records what it was asked. An answer can be an Answer, a TransportFailure,
 * or a function given the request.
 */
final class FakeTransport implements Transport
{
    /** @var list<SeenRequest> */
    public array $seen = [];
    /** @var list<Answer|TransportFailure|\Closure(SeenRequest): (Answer|TransportFailure)> */
    private array $answers;

    /** @param Answer|TransportFailure|\Closure(SeenRequest): (Answer|TransportFailure) ...$answers */
    public function __construct(Answer|TransportFailure|\Closure ...$answers)
    {
        $this->answers = array_values($answers);
    }

    /** @param Answer|TransportFailure|\Closure(SeenRequest): (Answer|TransportFailure) ...$answers */
    public function add(Answer|TransportFailure|\Closure ...$answers): void
    {
        array_push($this->answers, ...$answers);
    }

    public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeout): Answer|TransportFailure
    {
        $named = [];
        foreach ($headers as $line) {
            [$name, $value] = explode(':', $line, 2);
            $named[strtolower(trim($name))] = trim($value);
        }
        $request = new SeenRequest($method, $url, $named, $body, $timeout);
        $this->seen[] = $request;
        $next = array_shift($this->answers);
        if ($next === null) {
            throw new \LogicException("FakeTransport: no answer left for {$method} {$url}");
        }
        return $next instanceof \Closure ? $next($request) : $next;
    }

    public function last(): SeenRequest
    {
        return $this->seen[count($this->seen) - 1] ?? throw new \LogicException('No request yet.');
    }
}
