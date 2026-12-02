<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Browser\Protocol\Event;
use Pam\Crawl\Browser\PageState;
use PHPUnit\Framework\TestCase;

final class PageStateTest extends TestCase
{
    /** @param array<string, mixed> $p */
    private static function e(string $method, array $p): Event
    {
        return new Event($method, $p, 'S');
    }

    public function testMainDocumentRedirectsStatusAndLifecycle(): void
    {
        $s = new PageState('F', captureNetwork: true, captureConsole: true);
        $s->handle(self::e('Network.requestWillBeSent', ['requestId' => 'L1', 'loaderId' => 'L1', 'frameId' => 'F', 'type' => 'Document', 'timestamp' => 1.0, 'request' => ['url' => 'http://a.test/old', 'method' => 'GET']]));
        $s->handle(self::e('Network.requestWillBeSent', ['requestId' => 'L1', 'loaderId' => 'L1', 'frameId' => 'F', 'type' => 'Document', 'timestamp' => 1.1, 'request' => ['url' => 'http://a.test/new', 'method' => 'GET'],
            'redirectResponse' => ['url' => 'http://a.test/old', 'status' => 301]]));
        $s->handle(self::e('Network.responseReceived', ['requestId' => 'L1', 'type' => 'Document', 'response' => ['url' => 'http://a.test/new', 'status' => 200, 'headers' => ['Content-Type' => 'text/html', 'Set-Cookie' => "a=1\nb=2"], 'protocol' => 'h2']]));
        $s->handle(self::e('Network.requestWillBeSent', ['requestId' => 'R2', 'frameId' => 'F', 'type' => 'Image', 'timestamp' => 1.2, 'request' => ['url' => 'http://a.test/x.png', 'method' => 'GET']]));
        $s->handle(self::e('Network.loadingFailed', ['requestId' => 'R2', 'timestamp' => 1.3, 'errorText' => 'net::ERR_BLOCKED_BY_CLIENT', 'blockedReason' => 'inspector']));
        $s->loaderId = 'L1';
        self::assertFalse($s->reached('domcontentloaded'));
        $s->handle(self::e('Page.lifecycleEvent', ['frameId' => 'F', 'loaderId' => 'L1', 'name' => 'DOMContentLoaded']));
        self::assertTrue($s->reached('domcontentloaded'));
        self::assertFalse($s->reached('load'));
        $s->handle(self::e('Page.lifecycleEvent', ['frameId' => 'OTHER', 'loaderId' => 'L1', 'name' => 'load']));
        self::assertFalse($s->reached('load'), 'sub-frame lifecycle is ignored');
        $s->handle(self::e('Page.lifecycleEvent', ['frameId' => 'F', 'loaderId' => 'L1', 'name' => 'load']));
        self::assertTrue($s->reached('load'));
        self::assertFalse($s->reached('networkidle', 0.0), 'the document is still in flight');
        $s->handle(self::e('Network.loadingFinished', ['requestId' => 'L1', 'timestamp' => 1.5, 'encodedDataLength' => 10]));
        self::assertTrue($s->reached('networkidle', 0.0), 'load + nothing in flight');

        self::assertSame(200, $s->status());
        self::assertSame(['text/html'], $s->headers()['content-type']);
        self::assertSame(['a=1', 'b=2'], $s->headers()['set-cookie']);
        self::assertSame([['url' => 'http://a.test/old', 'status' => 301]], $s->redirects);
        $types = array_column($s->network, 'event_type');
        self::assertSame(['request', 'request', 'response', 'request', 'request_failed', 'request_finished'], $types);
        self::assertSame('net::ERR_BLOCKED_BY_CLIENT', $s->network[4]['failure_text']);
        self::assertEqualsWithDelta(100.0, $s->network[4]['duration_ms'], 0.001);
    }

    public function testConsoleAndErrors(): void
    {
        $s = new PageState('F', captureConsole: true);
        $s->handle(self::e('Runtime.consoleAPICalled', ['type' => 'warning', 'args' => [['type' => 'string', 'value' => 'hi'], ['type' => 'number', 'value' => 2], ['type' => 'object', 'description' => 'Object']]]));
        $s->handle(self::e('Runtime.exceptionThrown', ['exceptionDetails' => ['text' => 'Uncaught', 'exception' => ['description' => 'Error: boom'], 'url' => 'http://a.test/', 'lineNumber' => 3]]));
        self::assertSame('warning', $s->console[0]['type']);
        self::assertSame('hi 2 Object', $s->console[0]['text']);
        self::assertSame('pageerror', $s->console[1]['type']);
        self::assertSame('Error: boom', $s->console[1]['text']);
        self::assertSame(3, $s->console[1]['line']);

        $quiet = new PageState('F');
        $quiet->handle(self::e('Runtime.consoleAPICalled', ['type' => 'log', 'args' => []]));
        self::assertSame([], $quiet->console, 'nothing captured unless asked');
    }

    public function testDownloadsAndBounds(): void
    {
        $s = new PageState('F', captureNetwork: true, maxEntries: 2);
        $s->handle(self::e('Browser.downloadWillBegin', ['guid' => 'g', 'url' => 'http://a.test/f.zip', 'suggestedFilename' => 'f.zip', 'frameId' => 'F']));
        self::assertTrue($s->downloading());
        $s->handle(self::e('Browser.downloadProgress', ['guid' => 'g', 'state' => 'completed', 'filePath' => '/tmp/f.zip']));
        self::assertFalse($s->downloading());
        self::assertSame('/tmp/f.zip', $s->downloads['g']['path']);
        for ($i = 0; $i < 5; $i++) {
            $s->handle(self::e('Network.requestWillBeSent', ['requestId' => 'r'.$i, 'type' => 'Script', 'request' => ['url' => 'http://a.test/'.$i]]));
        }
        self::assertCount(2, $s->network);
    }
}
