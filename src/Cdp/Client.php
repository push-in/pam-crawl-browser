<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Cdp;

use Pam\Browser\Connection;
use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Exception\ProtocolException;
use Pam\Browser\Protocol\Event;
use Pam\Browser\Transport\Transport;
use Pam\Browser\Transport\WebSocketTransport;

/**
 * One CDP connection (a WebSocket, or the pipe of a browser we launched):
 * pam-browser's Connection for events, plus a Channel for non-blocking commands.
 */
final class Client
{
    private bool $closed = false;

    private function __construct(
        public readonly Connection $connection,
        private readonly Channel $channel,
        public readonly string $url,
    ) {
    }

    /** @param string|null $caFile extra CA bundle to trust for wss:// endpoints */
    public static function connect(string $webSocketUrl, float $timeout = 10.0, int $maxPayloadBytes = 64 * 1024 * 1024, ?string $caFile = null): self
    {
        [$url, $connector] = self::route($webSocketUrl, $caFile);

        return self::over(WebSocketTransport::connect($url, $connector, $timeout, $maxPayloadBytes), $webSocketUrl);
    }

    /**
     * A client on a transport that is already open, such as the CDP pipe of a browser
     * launched by pam-browser's BrowserProcess.
     *
     * @param string $url what the transport reaches, for messages ("pipe" for the CDP pipe)
     */
    public static function over(Transport $transport, string $url): self
    {
        $channel = new Channel($transport);

        // only listeners read events here: keep none queued for waitForEvent()
        return new self(new Connection($channel, maxQueuedEventBytes: 0), $channel, $url);
    }

    /**
     * The ws:// URL handed to pam-browser's WebSocket client and the connector that opens
     * its socket. wss:// becomes ws://host:port (443 by default) over a verifying TLS
     * connector, so the handshake and frames travel inside TLS (pure; unit-tested).
     *
     * @return array{string, NativeStreamConnector}
     */
    public static function route(string $webSocketUrl, ?string $caFile = null): array
    {
        $p = parse_url($webSocketUrl);
        if (!is_array($p) || strtolower($p['scheme'] ?? '') !== 'wss') {
            return [$webSocketUrl, new NativeStreamConnector()];
        }
        $host = $p['host'] ?? '';
        if ($host === '') {
            throw new ProtocolException('WebSocket URL must contain a host.');
        }
        $url = 'ws://'.$host.':'.($p['port'] ?? 443).($p['path'] ?? '/').(isset($p['query']) ? '?'.$p['query'] : '');

        return [$url, NativeStreamConnector::tls($host, $caFile)];
    }

    /** @param array<string, mixed> $params */
    public function send(string $method, array $params = [], ?string $sessionId = null, bool $wantResult = true): int
    {
        return $this->channel->sendAsync($method, $params, $sessionId, $wantResult);
    }

    /** @return array<string, mixed>|null */
    public function result(int $id): ?array
    {
        return $this->channel->result($id);
    }

    public function forget(int $id): void
    {
        $this->channel->forget($id);
    }

    /**
     * Blocking command (setup, teardown). Events keep being dispatched meanwhile.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = [], ?string $sessionId = null, float $timeout = 30.0): array
    {
        $id = $this->send($method, $params, $sessionId);
        $deadline = microtime(true) + $timeout;
        while (($result = $this->channel->result($id)) === null) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $this->channel->forget($id);
                throw new ProtocolException(sprintf('Timed out waiting for CDP command %s.', $method));
            }
            $this->connection->pump(min($remaining, 0.05));
        }

        return $result;
    }

    /** @param callable(Event): void $listener */
    public function on(string $method, callable $listener): void
    {
        $this->connection->on($method, $listener);
    }

    /** @param \Closure(MessageTooLarge): void $listener events dropped for exceeding the message limit */
    public function onDroppedEvent(\Closure $listener): void
    {
        $this->channel->onDroppedEvent($listener);
    }

    /** Read and dispatch pending messages, waiting at most $timeout for the first one. */
    public function pump(float $timeout): void
    {
        if ($this->closed) {
            return;
        }
        $this->connection->pump(max(0.0005, $timeout));
        for ($i = 0; $i < 256 && $this->connection->pump(0.0005); $i++) {
            // drain what is already buffered
        }
    }

    public function closed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            $this->connection->close();
        } catch (\Throwable) {
            // the peer may already be gone
        }
    }
}
