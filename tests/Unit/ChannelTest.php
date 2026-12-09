<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Browser\Connection;
use Pam\Browser\Exception\CommandFailed;
use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Protocol\Event;
use Pam\Browser\Transport\Transport;
use Pam\Crawl\Browser\Cdp\Channel;
use PHPUnit\Framework\TestCase;

final class ChannelTest extends TestCase
{
    public function testAsyncResultsAreClaimedAndEventsPassThrough(): void
    {
        $fake = new class implements Transport {
            /** @var list<string> */
            public array $sent = [];
            /** @var list<string> */
            public array $inbox = [];

            public function send(string $payload): void
            {
                $this->sent[] = $payload;
            }

            public function receive(float $timeoutSeconds): ?string
            {
                return array_shift($this->inbox);
            }

            public function close(): void
            {
            }
        };
        $channel = new Channel($fake);
        $connection = new Connection($channel);
        $events = [];
        $connection->on('Page.loadEventFired', static function (Event $e) use (&$events): void {
            $events[] = $e->sessionId;
        });

        $a = $channel->sendAsync('Runtime.evaluate', ['expression' => '1'], 'S1');
        $b = $channel->sendAsync('Bad.method');
        $fire = $channel->sendAsync('Fetch.continueRequest', ['requestId' => 'r'], 'S1', false);
        self::assertSame(['id' => $a, 'method' => 'Runtime.evaluate', 'params' => ['expression' => '1'], 'sessionId' => 'S1'], json_decode($fake->sent[0], true));
        self::assertNull($channel->result($a));

        $fake->inbox = [
            '{"method":"Page.loadEventFired","params":{"timestamp":1},"sessionId":"S1"}',
            '{"id":'.$b.',"error":{"code":-32601,"message":"not found"}}',
            '{"id":'.$fire.',"result":{}}',
            '{"result":{"result":{"type":"number","value":1}},"id":'.$a.'}',
        ];
        for ($i = 0; $i < 4; $i++) {
            $connection->pump(0.0);
        }
        self::assertSame(['S1'], $events);
        self::assertSame(['result' => ['type' => 'number', 'value' => 1]], $channel->result($a));
        self::assertNull($channel->result($a), 'results are collected once');
        self::assertNull($channel->result($fire), 'fire-and-forget results are dropped');
        $this->expectException(CommandFailed::class);
        $channel->result($b);
    }

    public function testADroppedAsyncResponseFailsOnlyThatCommand(): void
    {
        $inner = new ScriptedTransport();
        $channel = new Channel($inner);
        $connection = new Connection($channel, maxQueuedEventBytes: 0);
        $shot = $channel->sendAsync('Page.captureScreenshot', [], 'S1');
        $other = $channel->sendAsync('Runtime.evaluate', ['expression' => '1'], 'S1');
        $inner->inbox = [
            new MessageTooLarge(80 << 20, 64 << 20, '{"id":'.$shot.',"result":{"data":"iVBORw0KGgo'),
            '{"id":'.$other.',"result":{"result":{"type":"number","value":1}}}',
        ];
        $connection->pump(0.0);
        $connection->pump(0.0);

        self::assertFalse($channel->isPending($shot));
        self::assertSame(['result' => ['type' => 'number', 'value' => 1]], $channel->result($other));
        try {
            $channel->result($shot);
            self::fail('Expected the dropped response to fail its command.');
        } catch (MessageTooLarge $exception) {
            self::assertSame(80 << 20, $exception->bytes);
        }
        self::assertNull($channel->result($shot), 'the failure is reported once');
    }

    public function testADroppedEventGoesToTheHookAndReachesNoListener(): void
    {
        $inner = new ScriptedTransport();
        $channel = new Channel($inner);
        $connection = new Connection($channel, maxQueuedEventBytes: 0);
        $dropped = [];
        $channel->onDroppedEvent(static function (MessageTooLarge $exception) use (&$dropped): void {
            $dropped[] = $exception->eventMethod();
        });
        $heard = 0;
        $connection->on('Fetch.requestPaused', static function () use (&$heard): void {
            ++$heard;
        });
        $inner->inbox = [new MessageTooLarge(150 << 20, 64 << 20, '{"method":"Fetch.requestPaused","params":{"requestId":"interception-job-7.0","request":{"url":"https://example.com/up"')];

        self::assertTrue($connection->pump(0.0), 'a dropped message counts as read');
        self::assertSame(['Fetch.requestPaused'], $dropped);
        self::assertSame(0, $heard);
    }

    public function testResponseId(): void
    {
        self::assertSame(7, Channel::responseId('{"id":7,"result":{}}'));
        self::assertNull(Channel::responseId('{"method":"X","params":{"id":3}}'));
        self::assertSame(9, Channel::responseId('{"result":{},"id":9}'));
    }
}

/** Hands out scripted messages; an exception in the inbox is thrown, as the WebSocket transport does. */
final class ScriptedTransport implements Transport
{
    /** @var list<string|\Throwable> */
    public array $inbox = [];

    public function send(string $payload): void
    {
    }

    public function receive(float $timeoutSeconds): ?string
    {
        $next = array_shift($this->inbox);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function close(): void
    {
    }
}
