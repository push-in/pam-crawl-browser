<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Engine;

use Pam\Browser\Transport\WebSocketTransport;
use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\Cdp\Client;
use Pam\Crawl\Browser\Cdp\UnixStreamConnector;
use Pam\Crawl\Browser\Engine;
use Pam\Crawl\Browser\Exception\EngineUnavailable;
use Pam\Crawl\Browser\Tab;

/**
 * Lightpanda (https://lightpanda.io), a fast headless browser without a renderer.
 * We only launch the external `lightpanda serve` binary (AGPL-3.0, never bundled)
 * and speak CDP to it: one websocket per tab, since each Lightpanda CDP
 * connection holds one browser context and one page.
 *
 * Lightpanda's CDP has no authentication, so it never listens on a TCP port: it serves
 * on a Unix-domain socket (`serve --unix-socket`, Lightpanda 1.0.2+) inside a directory
 * created 0700 for this engine alone. No other local account can connect to the socket
 * or put one of its own in its place.
 */
final class LightpandaEngine extends Engine
{
    /** @var resource|null */
    private $process = null;
    private int $pid = 0;
    private string $socketDir = '';
    private string $socketPath = '';
    /** @var array<int, Client> by spl id */
    private array $clients = [];

    /** Lightpanda implements a subset of CDP: Network.enable keeps no parameters there. */
    public static function networkParams(): array
    {
        return [];
    }

    public function __construct(BrowserConfig $config)
    {
        parent::__construct($config);
        if ($config->guarded()) {
            // its command line is not ours: names would still resolve and WebSockets connect
            throw new EngineUnavailable('Lightpanda cannot enforce the URL guard; use the local Chrome engine.');
        }
        $binary = self::locate($config->lightpandaPath);
        if ($binary === null) {
            throw new EngineUnavailable('Lightpanda was not found: put the binary at ~/.local/share/pam-crawl/bin/lightpanda or set extra["lightpandaPath"] / PAM_CRAWL_LIGHTPANDA.');
        }
        $this->socketDir = self::privateDirectory();
        $this->socketPath = $this->socketDir.'/cdp.sock';
        $command = self::arguments($binary, $this->socketPath, $config);
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            $this->removeSocketDirectory();
            throw new EngineUnavailable('Unable to start Lightpanda.');
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $this->process = $process;
        $this->pid = proc_get_status($process)['pid'];
        $deadline = microtime(true) + $config->launchTimeout;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $this->terminate();
                throw new EngineUnavailable(sprintf('Lightpanda exited during start-up (exit code %d). This engine needs Lightpanda 1.0.2 or newer (`serve --unix-socket`), and `lightpandaArgs` must not set --host or --port.', $status['exitcode']));
            }
            $socket = @stream_socket_client('unix://'.$this->socketPath, $errno, $error, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                break;
            }
            if (microtime(true) > $deadline) {
                $this->terminate();
                throw new EngineUnavailable('Timed out waiting for Lightpanda to listen.');
            }
            usleep(20_000);
        }
    }

    public function name(): string
    {
        return 'lightpanda';
    }

    public function pid(): int
    {
        return $this->pid;
    }

    public function supports(string $feature): bool
    {
        return match ($feature) {
            'screenshot', 'pdf' => $this->config->lightpandaCapture,
            'mhtml', 'downloads', 'permissions', 'log' => false,
            default => true,
        };
    }

    public function openTab(): Tab
    {
        if ($this->closed) {
            throw new EngineUnavailable('Lightpanda is closed.');
        }
        // the socket picks the server, so the URL only gives the path: Lightpanda serves CDP on /
        $transport = WebSocketTransport::connect('ws://localhost/', new UnixStreamConnector($this->socketPath), 10.0, $this->config->maxPayloadBytes);
        $client = Client::over($transport, 'ws+unix://'.$this->socketPath.':/');
        $this->clients[spl_object_id($client)] = $client;
        try {
            try {
                return $this->attach($client, null, false);
            } catch (\Pam\Browser\Exception\CommandFailed) {
                $context = $client->call('Target.createBrowserContext', [], null, 10.0)['browserContextId'] ?? null;
                return $this->attach($client, is_string($context) ? $context : null, false);
            }
        } catch (\Throwable $e) {
            unset($this->clients[spl_object_id($client)]);
            $client->close();
            throw $e;
        }
    }

    public function closeTab(Tab $tab): void
    {
        parent::closeTab($tab);
        unset($this->clients[spl_object_id($tab->client)]);
        $tab->client->close();
    }

    public function clients(): array
    {
        return array_values(array_filter($this->clients, static fn (Client $c): bool => !$c->closed()));
    }

    /**
     * `lightpanda serve` command line (pure; unit-tested).
     *
     * @return list<string>
     */
    public static function arguments(string $binary, string $socketPath, BrowserConfig $config): array
    {
        $args = [$binary, 'serve', '--unix-socket', $socketPath,
            '--cdp-max-message-size', (string) (16 * 1024 * 1024), '--log-level', 'error'];
        if ($config->proxy !== null) {
            array_push($args, '--http-proxy', $config->proxy);
        }
        if (!$config->verifyTls) {
            $args[] = '--insecure-disable-tls-host-verification';
        }
        // Emulation.setTimezoneOverride is process-wide in Lightpanda: every tab shares the crawl's timezone
        $args[] = '--cdp-allow-timezone-override';
        foreach ($config->lightpandaArgs as $arg) {
            $args[] = $arg;
        }
        return $args;
    }

    public static function locate(?string $path = null): ?string
    {
        $env = getenv('PAM_CRAWL_LIGHTPANDA');
        $home = (string) (getenv('HOME') ?: '');
        foreach ([$path, is_string($env) && $env !== '' ? $env : null, $home.'/.local/share/pam-crawl/bin/lightpanda'] as $candidate) {
            if (is_string($candidate) && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_file($dir.'/lightpanda') && is_executable($dir.'/lightpanda')) {
                return $dir.'/lightpanda';
            }
        }
        return null;
    }

    protected function shutdown(): void
    {
        foreach ($this->clients as $client) {
            $client->close();
        }
        $this->clients = [];
        $this->terminate();
    }

    /** The Unix socket Lightpanda serves CDP on ('' before start-up and after a failed one). */
    public function socketPath(): string
    {
        return $this->socketPath;
    }

    /**
     * A new directory only this user can enter, for the CDP socket. mkdir() creates it
     * with no permission for anyone else from the start, and fails on any name that
     * already exists, a planted symlink included.
     *
     * @param string|null $base parent directory; null = the system temporary directory
     */
    public static function privateDirectory(?string $base = null): string
    {
        $base = rtrim($base ?? sys_get_temp_dir(), '/');
        // the socket path must fit sockaddr_un (104 bytes on macOS) and holds no ':' (Lightpanda)
        if ($base === '' || strlen($base) > 48 || str_contains($base, ':')) {
            $base = '/tmp';
        }
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $dir = $base.'/pam-crawl-lightpanda-'.bin2hex(random_bytes(8));
            if (!@mkdir($dir, 0700)) {
                continue;
            }
            $stat = @lstat($dir);
            if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0040000 || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid())) {
                @rmdir($dir);
                continue;
            }
            if (($stat['mode'] & 0777) !== 0700 && !chmod($dir, 0700)) {
                @rmdir($dir);
                break;
            }
            return $dir;
        }
        throw new EngineUnavailable(sprintf('Unable to create a private directory for the Lightpanda socket in %s.', $base));
    }

    /** Stop exactly the process we started: SIGTERM, then SIGKILL after 2 s. */
    private function terminate(): void
    {
        $process = $this->process;
        $this->process = null;
        if (!is_resource($process)) {
            return;
        }
        if (self::running($process)) {
            proc_terminate($process, 15);
            $deadline = microtime(true) + 2.0;
            while (self::running($process) && microtime(true) < $deadline) {
                usleep(20_000);
            }
            if (self::running($process)) {
                proc_terminate($process, 9);
            }
        }
        proc_close($process);
        $this->removeSocketDirectory();
    }

    /** Lightpanda removes its socket when it exits normally; not after SIGKILL. */
    private function removeSocketDirectory(): void
    {
        if ($this->socketDir === '') {
            return;
        }
        @unlink($this->socketPath);
        @rmdir($this->socketDir);
        $this->socketDir = '';
        $this->socketPath = '';
    }

    /**
     * @param resource $process
     * @phpstan-impure
     */
    private static function running($process): bool
    {
        return proc_get_status($process)['running'];
    }
}
