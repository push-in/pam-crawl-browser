<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Integration;

/** `php -S` serving tests/fixtures on a free port; stopped by its exact process handle. */
final class FixtureServer
{
    /** @var resource|null */
    private $process;
    public readonly string $base;

    private function __construct(string $php, int $port)
    {
        $this->base = 'http://127.0.0.1:'.$port;
        $pipes = [];
        // a stock php, not the PAM runtime's ini/extensions; single process (no forked workers to orphan)
        $env = array_filter(getenv(), static fn (string $k): bool => !in_array($k, ['PHPRC', 'PHP_INI_SCAN_DIR', 'PHP_CLI_SERVER_WORKERS'], true) && !str_starts_with($k, 'PAM_'), ARRAY_FILTER_USE_KEY);
        $process = proc_open([$php, '-S', '127.0.0.1:'.$port, '-t', dirname(__DIR__).'/fixtures'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, null, $env, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to start the fixture server.');
        }
        $this->process = $process;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            usleep(20_000);
        }
        $this->stop();
        throw new \RuntimeException('The fixture server did not start.');
    }

    public static function start(): ?self
    {
        $php = self::php();
        return $php !== null ? new self($php, self::freePort()) : null;
    }

    public function url(string $path): string
    {
        return $this->base.'/'.ltrim($path, '/');
    }

    public function stop(): void
    {
        $process = $this->process;
        $this->process = null;
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }

    public static function php(): ?string
    {
        $env = getenv('PAM_CRAWL_TEST_PHP');
        if (is_string($env) && is_executable($env)) {
            return $env;
        }
        if (str_starts_with(basename(PHP_BINARY), 'php')) {
            return PHP_BINARY;
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && !str_contains($dir, '/pam/') && is_file($dir.'/php') && is_executable($dir.'/php')) {
                return $dir.'/php';
            }
        }
        return null;
    }

    private static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        if ($server === false) {
            throw new \RuntimeException('No free port.');
        }
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
