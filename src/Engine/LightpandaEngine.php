<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Engine;

use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\Cdp\Client;
use Pam\Crawl\Browser\Engine;
use Pam\Crawl\Browser\Exception\EngineUnavailable;
use Pam\Crawl\Browser\Tab;

/**
 * Lightpanda (https://lightpanda.io), a fast headless browser without a renderer.
 * We only launch the external `lightpanda serve` binary (AGPL-3.0, never bundled)
 * and speak CDP to it: one websocket per tab, since each Lightpanda CDP
 * connection holds one browser context and one page.
 */
final class LightpandaEngine extends Engine
{
    /** @var resource|null */
    private $process = null;
    private int $pid = 0;
    private string $webSocketUrl = '';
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
        $port = self::freePort();
        $command = self::arguments($binary, $port, $config);
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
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
                throw new EngineUnavailable(sprintf('Lightpanda exited during start-up (exit code %d).', $status['exitcode']));
            }
            $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 0.2);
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
        $this->webSocketUrl = RemoteEngine::discover('http://127.0.0.1:'.$port, 5.0) ?? 'ws://127.0.0.1:'.$port.'/';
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
        $client = Client::connect($this->webSocketUrl, 10.0, $this->config->maxPayloadBytes);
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
    public static function arguments(string $binary, int $port, BrowserConfig $config): array
    {
        $args = [$binary, 'serve', '--host', '127.0.0.1', '--port', (string) $port,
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
    }

    /**
     * @param resource $process
     * @phpstan-impure
     */
    private static function running($process): bool
    {
        return proc_get_status($process)['running'];
    }

    private static function freePort(): int
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if (!is_resource($server)) {
            throw new EngineUnavailable('No free local port for Lightpanda: '.$error);
        }
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
