<?php

declare(strict_types=1);

namespace OctaVideo\Tests\Support;

/** Runs server.php in its own process, on a free port of 127.0.0.1. */
final class TestServer
{
    /** @var resource */
    private $process;
    private string $dir;
    public readonly int $port;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/octa-php-server-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/server.php', "{$this->dir}/port", "{$this->dir}/log"],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$this->dir}/stderr", 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('The test server did not start.');
        }
        $this->process = $process;
        for ($i = 0; $i < 500 && !is_file("{$this->dir}/port"); $i++) {
            usleep(10_000);
        }
        $port = @file_get_contents("{$this->dir}/port");
        if ($port === false) {
            $this->stop();
            throw new \RuntimeException('The test server did not start: ' . @file_get_contents("{$this->dir}/stderr"));
        }
        $this->port = (int) $port;
    }

    public function url(string $path): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    /** @return list<array{method: string, target: string, headers: list<string>, length: int, md5: string}> */
    public function requests(): array
    {
        $text = @file_get_contents("{$this->dir}/log");
        $requests = [];
        foreach ($text === false ? [] : explode("\n", trim($text)) as $line) {
            if ($line !== '') {
                /** @var array{method: string, target: string, headers: list<string>, length: int, md5: string} $request */
                $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $requests[] = $request;
            }
        }
        return $requests;
    }

    /**
     * A request's headers by lower-case name.
     *
     * @param array{headers: list<string>} $request
     * @return array<string, string>
     */
    public static function headers(array $request): array
    {
        $headers = [];
        foreach ($request['headers'] as $line) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
        return $headers;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        foreach (['port', 'log', 'stderr'] as $file) {
            @unlink("{$this->dir}/{$file}");
        }
        @rmdir($this->dir);
    }

    /** A port nothing listens on: one this OS just gave out and freed. */
    public static function closedPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new \RuntimeException('No free port.');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
