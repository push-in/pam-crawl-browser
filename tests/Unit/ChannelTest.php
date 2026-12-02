<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Browser\Connection;
use Pam\Browser\Exception\CommandFailed;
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

    public function testResponseId(): void
    {
        self::assertSame(7, Channel::responseId('{"id":7,"result":{}}'));
        self::assertNull(Channel::responseId('{"method":"X","params":{"id":3}}'));
        self::assertSame(9, Channel::responseId('{"result":{},"id":9}'));
    }
}
