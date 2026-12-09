<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Cdp;

use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Protocol\Command;
use Pam\Browser\Protocol\Response;
use Pam\Browser\Transport\Transport;

/**
 * Transport decorator that adds non-blocking commands on top of pam-browser's
 * Connection: commands sent here use their own id range and their responses
 * are claimed before the Connection sees them, so many tabs can have commands
 * in flight on one socket while Connection keeps dispatching events.
 */
final class Channel implements Transport
{
    private const int FIRST_ID = 1_000_000_000;

    private int $nextId = self::FIRST_ID;
    /** @var array<int, true> ids whose result is wanted */
    private array $pending = [];
    /** @var array<int, string> raw responses not yet collected */
    private array $results = [];
    /** @var array<int, MessageTooLarge> async commands whose response was over the message limit */
    private array $failures = [];
    /** @var (\Closure(MessageTooLarge): void)|null */
    private ?\Closure $onDroppedEvent = null;

    public function __construct(private readonly Transport $inner)
    {
    }

    /**
     * Called with every event the transport dropped for exceeding the message limit (its
     * first bytes say which), before Connection skips it.
     *
     * @param \Closure(MessageTooLarge): void $listener
     */
    public function onDroppedEvent(\Closure $listener): void
    {
        $this->onDroppedEvent = $listener;
    }

    /** @param array<string, mixed> $params */
    public function sendAsync(string $method, array $params = [], ?string $sessionId = null, bool $wantResult = true): int
    {
        $id = $this->nextId++;
        if ($this->nextId >= PHP_INT_MAX - 1) {
            $this->nextId = self::FIRST_ID;
        }
        if ($wantResult) {
            $this->pending[$id] = true;
        }
        $this->inner->send((new Command($id, $method, $params, $sessionId))->toJson());

        return $id;
    }

    /**
     * The result of an async command, or null while it is still in flight.
     *
     * @return array<string, mixed>|null
     * @throws \Pam\Browser\Exception\CommandFailed when the browser answered with an error
     * @throws MessageTooLarge when the response was over the message limit (a huge screenshot or PDF)
     */
    public function result(int $id): ?array
    {
        if (isset($this->failures[$id])) {
            $failure = $this->failures[$id];
            unset($this->failures[$id], $this->pending[$id]);

            throw $failure;
        }
        if (!isset($this->results[$id])) {
            return null;
        }
        $payload = $this->results[$id];
        unset($this->results[$id], $this->pending[$id]);

        return Response::fromPayload($payload)->result;
    }

    public function isPending(int $id): bool
    {
        return isset($this->pending[$id]) && !isset($this->results[$id]) && !isset($this->failures[$id]);
    }

    public function forget(int $id): void
    {
        unset($this->pending[$id], $this->results[$id], $this->failures[$id]);
    }

    public function send(string $payload): void
    {
        $this->inner->send($payload);
    }

    /**
     * Returns the next message for Connection (events, its own responses), or
     * null on timeout. A claimed async response also returns null so that a
     * pump() wakes the scheduler as soon as any result arrives.
     */
    public function receive(float $timeoutSeconds): ?string
    {
        try {
            $payload = $this->inner->receive($timeoutSeconds);
        } catch (MessageTooLarge $dropped) {
            $id = $dropped->commandId();
            if ($id !== null && $id >= self::FIRST_ID) {
                if (isset($this->pending[$id])) {
                    $this->failures[$id] = $dropped;
                }
                return null; // wakes the scheduler like any claimed response
            }
            if ($id === null && $this->onDroppedEvent !== null) {
                ($this->onDroppedEvent)($dropped);
            }
            throw $dropped; // Connection skips events and fails its own command
        }
        if ($payload === null) {
            return null;
        }
        $id = self::responseId($payload);
        if ($id !== null && $id >= self::FIRST_ID) {
            if (isset($this->pending[$id])) {
                $this->results[$id] = $payload;
            }
            return null;
        }

        return $payload;
    }

    public function close(): void
    {
        $this->pending = $this->results = $this->failures = [];
        $this->inner->close();
    }

    /** Command id of a response payload, null for events. Avoids decoding large payloads twice. */
    public static function responseId(string $payload): ?int
    {
        if (preg_match('/^\{\s*"id"\s*:\s*(\d+)/', $payload, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('/^\{\s*"method"\s*:/', $payload) === 1) {
            return null;
        }
        $decoded = json_decode($payload, true);

        return is_array($decoded) && is_int($decoded['id'] ?? null) ? $decoded['id'] : null;
    }
}
