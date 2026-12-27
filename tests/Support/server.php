<?php

declare(strict_types=1);

// A small HTTP/1.1 server for the tests that need real cURL: it stands in for storage (part PUTs) and for the API.
// One connection at a time, each closed after its answer. Every request is logged as a JSON line: its request line,
// its raw header lines, and its body's length and md5.
//
//   php server.php <port file> <log file>
//
// Routes, by path prefix:
//   /put/ok             reads the body, answers 200 with ETag "<md5 of the body>"
//   /put/no-etag        reads the body, answers 200 without an ETag
//   /put/refuse-early   answers 403 AccessDenied as soon as the headers are in, then closes without reading the body
//   /put/cut/<status>   reads the body, answers that status and part of an answer, then closes
//   /put/hang           reads the body, never answers (until the client gives up)
//   /api/otp            reads the body, answers 201 with an OTP
//   /api/stall          answers 201 and the start of a body, then nothing more
//   /api/cut            answers 201 with a Content-Length of 100 and 10 bytes, then closes
//   /api/status/<code>  answers that status with an API error

[, $portFile, $logFile] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "server: {$error}\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
file_put_contents($portFile . '.tmp', substr($name, (int) strrpos($name, ':') + 1));
rename($portFile . '.tmp', $portFile);

while (true) {
    $client = @stream_socket_accept($server, -1);
    if ($client === false) {
        continue;
    }
    handle($client, $logFile);
    if (is_resource($client)) {
        fclose($client);
    }
}

/** @param resource $client */
function handle($client, string $logFile): void
{
    stream_set_timeout($client, 30);
    $head = '';
    while (!str_contains($head, "\r\n\r\n")) {
        $chunk = fread($client, 1);
        if ($chunk === false || $chunk === '') {
            return;
        }
        $head .= $chunk;
    }
    $lines = explode("\r\n", rtrim($head, "\r\n"));
    $requestLine = array_shift($lines);
    [$method, $target] = explode(' ', $requestLine, 3);
    $path = (string) parse_url($target, PHP_URL_PATH);
    $length = 0;
    foreach ($lines as $line) {
        if (stripos($line, 'content-length:') === 0) {
            $length = (int) trim(substr($line, 15));
        }
    }
    $log = static function (string $body) use ($logFile, $method, $target, $lines): void {
        file_put_contents($logFile, json_encode([
            'method' => $method,
            'target' => $target,
            'headers' => $lines,
            'length' => strlen($body),
            'md5' => md5($body),
        ], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    };
    $readBody = static function () use ($client, $length): string {
        $body = '';
        while (strlen($body) < $length) {
            $chunk = fread($client, min(65536, $length - strlen($body)));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        return $body;
    };
    $answer = static function (int $status, array $headers = [], string $body = '') use ($client): void {
        $reason = [200 => 'OK', 201 => 'Created', 403 => 'Forbidden'][$status] ?? 'Status';
        $text = "HTTP/1.1 {$status} {$reason}\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n";
        foreach ($headers as $header) {
            $text .= "{$header}\r\n";
        }
        fwrite($client, $text . "\r\n" . $body);
    };
    // Until the client hangs up, or 10 s pass.
    $waitForClose = static function () use ($client): void {
        $until = microtime(true) + 10;
        while (microtime(true) < $until) {
            $read = [$client];
            $none = null;
            if (stream_select($read, $none, $none, 0, 100_000) === 0) {
                continue; // nothing yet
            }
            $chunk = fread($client, 65536);
            if ($chunk === false || $chunk === '') {
                return; // readable with nothing to read: the client hung up
            }
        }
    };

    if (str_starts_with($path, '/put/ok')) {
        $body = $readBody();
        $log($body);
        $answer(200, ['ETag: "' . md5($body) . '"']);
    } elseif (str_starts_with($path, '/put/no-etag')) {
        $log($readBody());
        $answer(200);
    } elseif (str_starts_with($path, '/put/refuse-early')) {
        $log('');
        $answer(403, ['Content-Type: application/xml'], '<?xml version="1.0" encoding="UTF-8"?><Error><Code>AccessDenied</Code><Message>Request has expired</Message></Error>');
        stream_socket_shutdown($client, STREAM_SHUT_RDWR);
    } elseif (preg_match('~^/put/cut/(\d{3})~', $path, $m) === 1) {
        $log($readBody());
        fwrite($client, "HTTP/1.1 {$m[1]} Status\r\nETag: \"cut\"\r\nContent-Length: 1000\r\n\r\n<Error><Code>AccessDenied</Code>");
    } elseif (str_starts_with($path, '/put/hang')) {
        $log($readBody());
        $waitForClose();
    } elseif (str_starts_with($path, '/api/otp')) {
        $log($readBody());
        $answer(201, ['Content-Type: application/json'], json_encode(['data' => [
            'otp' => 'OTP' . bin2hex(random_bytes(4)),
            'video_id' => '539f0de9-3bb6-402b-8dc3-a0c6ce208744',
            'expires_at' => '2026-12-04T14:36:08.56767Z',
        ]]) ?: '');
    } elseif (str_starts_with($path, '/api/stall')) {
        $log($readBody());
        fwrite($client, "HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nContent-Length: 200\r\n\r\n{\"data\":{\"otp\":");
        $waitForClose();
    } elseif (str_starts_with($path, '/api/cut')) {
        $log($readBody());
        fwrite($client, "HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nContent-Length: 100\r\n\r\n{\"data\":{");
    } elseif (preg_match('~^/api/status/(\d{3})~', $path, $m) === 1) {
        $log($readBody());
        $answer((int) $m[1], ['Content-Type: application/json', 'Retry-After: 0'], json_encode(['error' => ['code' => "status_{$m[1]}", 'message' => 'As asked.']]) ?: '');
    } else {
        $log($readBody());
        $answer(404);
    }
}
