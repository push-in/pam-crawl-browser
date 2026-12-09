<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Engine;

use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\Cdp\Client;
use Pam\Crawl\Browser\Cdp\NativeStreamConnector;
use Pam\Crawl\Browser\Engine;
use Pam\Crawl\Browser\Exception\EngineUnavailable;
use Pam\Crawl\Browser\Tab;

/**
 * An already running browser reachable at a CDP websocket (ws:// or wss://host:port/devtools/browser/...)
 * or an HTTP(S) debugging endpoint (http://host:9222, https://cdp.example.com). TLS endpoints are
 * always verified (system CAs plus BrowserConfig::$cdpCaFile). Never launched or killed by us:
 * close() only closes the tabs we opened and the socket.
 */
final class RemoteEngine extends Engine
{
    private ?Client $client = null;
    private ?string $context = null;

    public function __construct(BrowserConfig $config, string $endpoint)
    {
        parent::__construct($config);
        if ($config->guarded()) {
            // its command line is not ours: names would still resolve and WebSockets connect
            throw new EngineUnavailable('A remote browser cannot enforce the URL guard; use the local Chrome engine.');
        }
        $url = str_starts_with($endpoint, 'http') ? self::discover($endpoint, 5.0, $config->cdpCaFile) : $endpoint;
        if ($url === null) {
            throw new EngineUnavailable('No CDP websocket found at '.$endpoint);
        }
        try {
            $this->client = Client::connect($url, $config->launchTimeout, $config->maxPayloadBytes, $config->cdpCaFile);
        } catch (\Throwable $e) {
            throw new EngineUnavailable('Unable to connect to '.$url.': '.$e->getMessage(), 0, $e);
        }
        if ($config->downloadsPath !== null) {
            try {
                $this->client->call('Browser.setDownloadBehavior', ['behavior' => 'allow', 'downloadPath' => $config->downloadsPath, 'eventsEnabled' => true], null, 5.0);
            } catch (\Throwable) {
                // not supported by every CDP server
            }
        }
    }

    public function name(): string
    {
        return 'remote';
    }

    public function openTab(): Tab
    {
        if ($this->client === null || $this->closed) {
            throw new EngineUnavailable('The remote browser connection is closed.');
        }
        try {
            return $this->attach($this->client, $this->context);
        } catch (\Pam\Browser\Exception\CommandFailed $e) {
            if ($this->context !== null) {
                throw $e;
            }
            // CDP servers such as Lightpanda need an explicit browser context
            $context = $this->client->call('Target.createBrowserContext', [], null, 10.0)['browserContextId'] ?? null;
            $this->context = is_string($context) ? $context : throw $e;
            return $this->attach($this->client, $this->context);
        }
    }

    public function clients(): array
    {
        return $this->client !== null && !$this->client->closed() ? [$this->client] : [];
    }

    /** webSocketDebuggerUrl from http(s)://host:port/json/version (wss:// when discovered over https) */
    public static function discover(string $httpEndpoint, float $timeout, ?string $caFile = null): ?string
    {
        $p = parse_url($httpEndpoint);
        if (!is_array($p) || !isset($p['host'])) {
            return null;
        }
        $tls = strtolower($p['scheme'] ?? 'http') === 'https';
        $port = $p['port'] ?? ($tls ? 443 : 80);
        $context = stream_context_create($tls ? ['ssl' => NativeStreamConnector::tlsOptions($p['host'], $caFile)] : []);
        $socket = @stream_socket_client(($tls ? 'tls://' : 'tcp://').$p['host'].':'.$port, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            return null;
        }
        // raw HTTP/1.1 with Content-Length: some CDP servers keep the connection open
        stream_set_timeout($socket, (int) ceil($timeout));
        fwrite($socket, "GET /json/version HTTP/1.1\r\nHost: ".$p['host'].':'.$port."\r\nConnection: close\r\n\r\n");
        $raw = '';
        $deadline = microtime(true) + $timeout;
        while (!feof($socket) && microtime(true) < $deadline && strlen($raw) < 65_536) {
            $chunk = fread($socket, 8192);
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($socket)['timed_out'])) {
                break;
            }
            $raw .= $chunk;
            $head = strpos($raw, "\r\n\r\n");
            if ($head !== false && preg_match('/^content-length:\s*(\d+)/mi', substr($raw, 0, $head), $m) === 1 && strlen($raw) - $head - 4 >= (int) $m[1]) {
                break;
            }
        }
        fclose($socket);
        $head = strpos($raw, "\r\n\r\n");
        if ($head === false) {
            return null;
        }
        $json = json_decode(substr($raw, $head + 4), true);
        $url = is_array($json) ? ($json['webSocketDebuggerUrl'] ?? null) : null;

        if (!is_string($url) || !str_starts_with($url, 'ws')) {
            return null;
        }

        return $tls ? self::secure($url, $p['host'], $port) : $url;
    }

    /**
     * A browser behind a TLS proxy reports ws://<the Host we sent>/devtools/...: speak
     * wss:// to the endpoint we reached instead (pure; unit-tested).
     */
    public static function secure(string $webSocketUrl, string $host, int $port): string
    {
        if (!str_starts_with($webSocketUrl, 'ws://')) {
            return $webSocketUrl;
        }
        $p = parse_url($webSocketUrl);
        $path = is_array($p) ? ($p['path'] ?? '/').(isset($p['query']) ? '?'.$p['query'] : '') : '/';

        return 'wss://'.$host.($port === 443 ? '' : ':'.$port).$path;
    }

    protected function shutdown(): void
    {
        if ($this->client === null) {
            return;
        }
        foreach ($this->tabs as $tab) {
            $this->client->send('Target.closeTarget', ['targetId' => $tab->targetId], null, false);
        }
        try {
            $this->client->pump(0.05);
        } catch (\Throwable) {
            // ignore
        }
        $this->client->close();
        $this->client = null;
    }
}
