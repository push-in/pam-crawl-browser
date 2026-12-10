<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Manage;

use Pam\Crawl\Browser\Cdp\Client;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Browser\Engine\RemoteEngine;
use Pam\Crawl\Browser\Exception\EngineUnavailable;
use Pam\Crawl\Browser\Support\ChromeDiagnostics;

/**
 * A Chrome process with a fixed profile directory and remote-debugging port,
 * launched for the CLI (`crawl browser start`, `crawl cdp`, `crawl profiles create`).
 * Only ever signals the exact PID it launched, after checking that PID still runs
 * Chrome on the same profile directory (no PID-reuse accidents).
 */
final class ChromeProcess
{
    /** @var resource|null proc_open handle while this PHP process owns the child */
    private $handle;

    /** @param resource|null $handle */
    private function __construct(
        public readonly int $pid,
        public readonly int $port,
        public readonly string $wsUrl,
        public readonly string $userDataDir,
        public readonly bool $headless,
        public readonly string $executable,
        $handle = null,
    ) {
        $this->handle = $handle;
    }

    /**
     * Launches Chrome. Detached (new session, survives this process) for the builtin browser.
     *
     * @param list<string> $extraArgs
     */
    public static function launch(string $userDataDir, int $port, bool $headless, bool $detached = false, ?string $chromePath = null, array $extraArgs = [], ?string $url = null, float $timeout = 20.0): self
    {
        $executable = ChromeEngine::locate($chromePath) ?? throw new EngineUnavailable('Chrome/Chromium was not found: install Google Chrome or set PAM_CRAWL_CHROME.');
        if ($port < 0 || $port > 65535) {
            throw new \InvalidArgumentException('--port must be 0..65535');
        }
        if ($port > 0 && self::portInUse($port)) {
            throw new \RuntimeException("Port {$port} is already in use (another browser? try --port).");
        }
        if (!is_dir($userDataDir) && !@mkdir($userDataDir, 0700, true) && !is_dir($userDataDir)) {
            throw new \RuntimeException("Cannot create {$userDataDir}");
        }
        $userDataDir = (string) (realpath($userDataDir) ?: $userDataDir);
        @unlink($userDataDir.'/DevToolsActivePort');
        $command = [$executable, ...self::arguments($userDataDir, $port, $headless, $extraArgs), $url ?? 'about:blank'];
        if ($detached && is_executable('/usr/bin/setsid')) {
            // a new session: Ctrl-C in the terminal that started it does not reach the browser
            array_unshift($command, '/usr/bin/setsid');
        }
        $pipes = [];
        // stdio and the low descriptors a PHP process may have inherited or dup()ed (pipes of a
        // caller like `crawl ... | cat`) point at /dev/null, so the browser never holds them open
        $descriptors = [0 => ['file', '/dev/null', 'r']];
        for ($fd = 1; $fd <= 15; ++$fd) {
            $descriptors[$fd] = ['file', '/dev/null', 'a'];
        }
        // stderr goes to a private file without a name (it is unlinked once open), read back only
        // when the launch fails, to say why; never a pipe, which nobody would read afterwards
        [$stderr, $reader] = self::stderrFile();
        $descriptors[2] = $stderr;
        try {
            $handle = proc_open($command, $descriptors, $pipes);
            if (!is_resource($handle)) {
                throw new EngineUnavailable('Unable to launch Chrome.');
            }
            $pid = proc_get_status($handle)['pid'];
            try {
                [$actualPort, $ws] = self::awaitEndpoint($handle, $userDataDir, $port, $timeout, $reader);
            } catch (\Throwable $e) {
                proc_terminate($handle);
                proc_close($handle);
                throw $e;
            }
        } finally {
            // a running Chrome keeps its own descriptor of the file
            fclose($stderr);
            fclose($reader);
        }
        return new self($pid, $actualPort, $ws, $userDataDir, $headless, $executable, $detached ? null : $handle);
    }

    /**
     * Chrome switches for a user-facing / long-lived browser (pure; unit-tested).
     *
     * @param list<string> $extraArgs
     * @return list<string>
     */
    public static function arguments(string $userDataDir, int $port, bool $headless, array $extraArgs = []): array
    {
        $args = [
            '--remote-debugging-address=127.0.0.1',
            '--remote-debugging-port='.$port,
            '--user-data-dir='.$userDataDir,
            '--no-first-run',
            '--no-default-browser-check',
            '--disable-background-networking',
            '--disable-component-update',
            '--disable-sync',
            '--password-store=basic',
            '--use-mock-keychain',
            '--disable-blink-features=AutomationControlled',
        ];
        if ($headless) {
            $args[] = '--headless=new';
            $args[] = '--window-size=1280,800';
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $args[] = '--no-sandbox';
        }
        if (ChromeDiagnostics::wantsDefaultLogLevel($extraArgs)) {
            $args[] = '--log-level=3';
        }
        foreach ($extraArgs as $arg) {
            if ($arg !== '' && !in_array($arg, $args, true)) {
                $args[] = $arg;
            }
        }
        return $args;
    }

    /** A process we do not own (from a state file): identity is checked before any signal. */
    public static function attach(int $pid, int $port, string $wsUrl, string $userDataDir, bool $headless, string $executable = ''): self
    {
        return new self($pid, $port, $wsUrl, $userDataDir, $headless, $executable);
    }

    public function httpUrl(): string
    {
        return 'http://127.0.0.1:'.$this->port;
    }

    /** @phpstan-impure the process may exit at any time */
    public function running(): bool
    {
        if ($this->handle !== null) {
            return proc_get_status($this->handle)['running'];
        }
        return self::alive($this->pid) && $this->isOurs();
    }

    /** Whether $pid is still Chrome on our profile directory (Linux /proc; elsewhere: alive). */
    public function isOurs(): bool
    {
        $cmdline = @file_get_contents('/proc/'.$this->pid.'/cmdline');
        if ($cmdline === false) {
            return is_dir('/proc/self') ? false : self::alive($this->pid);
        }
        // Chrome rewrites its process title: arguments may be NUL- or space-separated
        return str_contains(str_replace("\0", ' ', $cmdline).' ', '--user-data-dir='.$this->userDataDir.' ');
    }

    /**
     * Graceful shutdown (CDP Browser.close flushes cookies), then SIGTERM and SIGKILL
     * to this exact PID only if it is still our Chrome.
     */
    public function stop(float $timeout = 8.0): bool
    {
        if (!$this->running()) {
            $this->reap();
            return true;
        }
        try {
            $client = Client::connect($this->wsUrl, 3.0);
            $client->send('Browser.close', [], null, false);
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline && !$client->closed()) {
                $client->pump(0.05);
            }
            $client->close();
        } catch (\Throwable) {
            // the socket closes as Chrome exits, or CDP is not reachable: fall through to signals
        }
        if ($this->waitExit($timeout / 2)) {
            return true;
        }
        foreach ([15, 9] as $signal) { // SIGTERM, then SIGKILL
            if (!$this->running()) {
                break;
            }
            if ($this->handle !== null) {
                proc_terminate($this->handle, $signal);
            } elseif ($this->isOurs() && function_exists('posix_kill')) {
                posix_kill($this->pid, $signal);
            }
            if ($this->waitExit($timeout / 4)) {
                return true;
            }
        }
        return !$this->running();
    }

    /** Waits for Chrome to exit (it closes when its last window does). */
    public function waitExit(float $timeout): bool
    {
        $deadline = microtime(true) + $timeout;
        do {
            if (!$this->running()) {
                $this->reap();
                return true;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        return false;
    }

    /** Alive and not a zombie. */
    public static function alive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (function_exists('pcntl_waitpid')) {
            @pcntl_waitpid($pid, $status, WNOHANG); // reap our own exited child, if it is one
        }
        $stat = @file_get_contents('/proc/'.$pid.'/stat');
        if ($stat !== false) {
            $state = substr($stat, (int) strrpos($stat, ')') + 2, 1);
            return $state !== 'Z' && $state !== 'X';
        }
        return function_exists('posix_kill') ? @posix_kill($pid, 0) : false;
    }

    public static function portInUse(int $port): bool
    {
        $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 0.3);
        if (is_resource($socket)) {
            fclose($socket);
            return true;
        }
        return false;
    }

    private function reap(): void
    {
        if ($this->handle !== null) {
            proc_close($this->handle);
            $this->handle = null;
        }
    }

    /**
     * @param resource $handle
     * @param resource $stderr
     * @return array{int, string} port and browser websocket URL
     */
    private static function awaitEndpoint($handle, string $userDataDir, int $port, float $timeout, $stderr): array
    {
        $deadline = microtime(true) + max(1.0, $timeout);
        while (microtime(true) < $deadline) {
            $status = proc_get_status($handle);
            if (!$status['running']) {
                throw new EngineUnavailable(self::startupFailure(
                    'Chrome exited during startup: '.ChromeDiagnostics::describeExit($status).'.',
                    $stderr,
                    ' Is the profile already open in another Chrome?',
                ));
            }
            // Chrome writes DevToolsActivePort only for --remote-debugging-port=0; a fixed port is polled
            if ($port > 0) {
                $ws = RemoteEngine::discover('http://127.0.0.1:'.$port, 0.5);
                if ($ws !== null) {
                    return [$port, $ws];
                }
                usleep(100_000);
                continue;
            }
            $active = @file_get_contents($userDataDir.'/DevToolsActivePort');
            if ($active !== false) {
                $lines = explode("\n", trim($active));
                $port = (int) $lines[0];
                if ($port > 0 && isset($lines[1]) && str_starts_with($lines[1], '/devtools/browser/')) {
                    return [$port, 'ws://127.0.0.1:'.$port.$lines[1]];
                }
                if ($port > 0 && ($ws = RemoteEngine::discover('http://127.0.0.1:'.$port, 1.0)) !== null) {
                    return [$port, $ws];
                }
            }
            usleep(50_000);
        }
        throw new EngineUnavailable(self::startupFailure('Chrome did not open its DevTools endpoint in time.', $stderr));
    }

    /**
     * $message, the end of Chrome's stderr, and the sandbox hint when that is the cause
     * ($otherwise without stderr to explain it).
     *
     * @param resource $stderr
     */
    private static function startupFailure(string $message, $stderr, string $otherwise = ''): string
    {
        clearstatcache();
        $stat = fstat($stderr);
        $size = is_array($stat) ? $stat['size'] : 0;
        $offset = max(0, $size - 65_536);
        $output = $size > 0 && fseek($stderr, $offset) === 0 ? (string) stream_get_contents($stderr, 65_536) : '';
        if ($offset > 0) {
            $newline = strpos($output, "\n");
            $output = $newline === false ? '' : substr($output, $newline + 1);
        }
        $tail = ChromeDiagnostics::tail($output);
        if ($tail !== '') {
            $message .= " Its stderr ended with:\n".$tail;
        }
        if (ChromeDiagnostics::isSandboxFailure($output)) {
            return $message."\n".ChromeDiagnostics::SANDBOX_HINT;
        }

        return $tail === '' ? $message.$otherwise : $message;
    }

    /**
     * A private temporary file (0600) for Chrome's stderr and a second handle to read it, so
     * reading never moves Chrome's write offset; unlinked on POSIX once both are open.
     *
     * @return array{resource, resource}
     */
    private static function stderrFile(): array
    {
        $writer = tmpfile();
        $path = $writer === false ? null : (stream_get_meta_data($writer)['uri'] ?? null);
        $reader = is_string($path) ? @fopen($path, 'rb') : false;
        if ($writer === false || $reader === false) {
            if ($writer !== false) {
                fclose($writer);
            }
            throw new EngineUnavailable('Unable to create a temporary file for Chrome\'s error output.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            @unlink((string) $path);
        }

        return [$writer, $reader];
    }
}
