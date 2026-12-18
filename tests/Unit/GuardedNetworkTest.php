<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Browser\Connection;
use Pam\Browser\Transport\Transport;
use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\Cdp\Channel;
use Pam\Crawl\Browser\Cdp\Client;
use Pam\Crawl\Browser\CommandPlan;
use Pam\Crawl\Browser\Engine;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Browser\Engine\LightpandaEngine;
use Pam\Crawl\Browser\GuardedNetwork;
use Pam\Crawl\Browser\PageState;
use Pam\Crawl\Browser\Tab;
use Pam\Crawl\Render\RenderOptions;
use PHPUnit\Framework\TestCase;

final class GuardedNetworkTest extends TestCase
{
    public function testRequestKeepsMethodHeadersAndBody(): void
    {
        $request = GuardedNetwork::request(['requestId' => 'r1', 'request' => [
            'url' => 'https://example.com/form?a=1',
            'method' => 'post',
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Referer' => 'https://example.com/',
                'Host' => 'evil.test',
                'Content-Length' => '99',
                'Accept-Encoding' => 'br',
                'Proxy-Authorization' => 'Basic eA==',
                "X-Bad\r\nInjected" => 'x',
                'X-Split' => "a\r\nInjected: yes",
            ],
            'postDataEntries' => [['bytes' => base64_encode('a=1&')], ['bytes' => base64_encode('b=2')]],
        ]]);

        self::assertNotNull($request);
        self::assertSame('https://example.com/form?a=1', $request['url']);
        self::assertSame('POST', $request['method']);
        self::assertSame(['Content-Type: application/x-www-form-urlencoded', 'Referer: https://example.com/'], $request['headers']);
        self::assertSame('a=1&b=2', $request['body']);
    }

    public function testRequestFallsBackToPostDataAndRefusesBadInput(): void
    {
        self::assertSame('x=1', GuardedNetwork::request(['request' => ['url' => 'http://a.test/', 'method' => 'PUT', 'postData' => 'x=1']])['body'] ?? null);
        self::assertNull(GuardedNetwork::request(['request' => ['url' => 'http://a.test/']])['body'] ?? null);
        self::assertNull(GuardedNetwork::request(['request' => ['method' => 'GET']]));
        self::assertNull(GuardedNetwork::request(['request' => ['url' => 'http://a.test/', 'method' => "GET /x HTTP/1.1\r\n"]]));
    }

    public function testFulfillDropsWhatNoLongerDescribesTheDecodedBody(): void
    {
        $params = GuardedNetwork::fulfillParams('r9', 200, [
            'Content-Type: text/html; charset=utf-8',
            'Content-Encoding: gzip',
            'Content-Length: 12',
            'Transfer-Encoding: chunked',
            'Set-Cookie: a=1; Path=/',
            'Set-Cookie: b=2; Path=/',
            'Location : /next',
            'not a header line',
        ], '<p>hi</p>');

        self::assertSame('r9', $params['requestId']);
        self::assertSame(200, $params['responseCode']);
        self::assertSame([
            ['name' => 'Content-Type', 'value' => 'text/html; charset=utf-8'],
            ['name' => 'Set-Cookie', 'value' => 'a=1; Path=/'],
            ['name' => 'Set-Cookie', 'value' => 'b=2; Path=/'],
            ['name' => 'Location', 'value' => '/next'],
        ], $params['responseHeaders']);
        $body = $params['body'];
        self::assertIsString($body);
        self::assertSame('<p>hi</p>', base64_decode($body, true));
        self::assertSame(502, GuardedNetwork::fulfillParams('r', 0, [], '')['responseCode']);
    }

    public function testGuardedChromeResolvesNothingAndKeepsUserArgumentsFromReopeningIt(): void
    {
        $guard = static fn (string $url): string => $url;
        $args = ChromeEngine::arguments(new BrowserConfig(
            proxy: 'http://u:p@proxy:8080',
            chromeArgs: ['--lang=pt-BR', '--host-resolver-rules=MAP * 127.0.0.1', '--proxy-server=http://x:1', '--force-webrtc-ip-handling-policy=default'],
            urlGuard: $guard,
        ));

        self::assertContains('--host-resolver-rules=MAP * ~NOTFOUND', $args);
        self::assertContains('--force-webrtc-ip-handling-policy=disable_non_proxied_udp', $args);
        self::assertContains('--lang=pt-BR', $args);
        self::assertSame(['--host-resolver-rules=MAP * ~NOTFOUND'], array_values(array_filter($args, static fn (string $a): bool => str_starts_with($a, '--host-resolver-rules'))));
        self::assertSame([], array_values(array_filter($args, static fn (string $a): bool => str_starts_with($a, '--proxy-server'))));
        self::assertSame(['--force-webrtc-ip-handling-policy=disable_non_proxied_udp'], array_values(array_filter($args, static fn (string $a): bool => str_contains($a, 'webrtc'))));

        $open = ChromeEngine::arguments(new BrowserConfig(proxy: 'http://u:p@proxy:8080'));
        self::assertNotContains('--host-resolver-rules=MAP * ~NOTFOUND', $open);
        self::assertContains('--proxy-server=http://proxy:8080', $open);
    }

    public function testGuardedTabsPauseEveryRequest(): void
    {
        $commands = [];
        foreach (CommandPlan::tabCommands(new RenderOptions(), true) as [$method, $params]) {
            $commands[$method] = $params;
        }
        self::assertSame([['urlPattern' => '*', 'requestStage' => 'Request']], $commands['Fetch.enable']['patterns'] ?? null);
        self::assertArrayNotHasKey('Fetch.enable', array_column(CommandPlan::tabCommands(new RenderOptions()), 1, 0));
    }

    public function testConfigTakesTheGuardFromRenderOptions(): void
    {
        $guard = static fn (string $url): string => $url;
        $options = [CURLOPT_PREREQFUNCTION => static fn (): int => 0];
        $config = BrowserConfig::fromOptions(new RenderOptions(extra: ['urlGuard' => $guard, 'guardCurlOptions' => $options, 'timeout' => 12]));

        self::assertTrue($config->guarded());
        self::assertSame($guard, $config->urlGuard);
        self::assertSame($options, $config->guardCurlOptions);
        self::assertSame(12.0, $config->guardTimeout);
        self::assertFalse(BrowserConfig::fromOptions(new RenderOptions(extra: ['urlGuard' => 'not a closure']))->guarded());
        self::assertTrue($config->with(['tabs' => 2])->guarded());
    }

    public function testARequestBodyOverTheLimitFailsBeforeAnyTransfer(): void
    {
        [$tab, $sent] = self::tab();
        $network = new GuardedNetwork(static fn (string $url): string => $url, maxBodyBytes: 1024, maxBufferedBytes: 4096);

        $network->start($tab, self::post('r1', 1025));

        self::assertSame([['Fetch.failRequest', 'r1', 'Aborted']], self::fired($sent));
        self::assertFalse($network->pending());
        $network->close();
    }

    public function testTheGuardsOptionsPinTheTransferAndARefusedUrlNeverConnects(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, $error ?? 'cannot listen');
        $address = (string) stream_socket_get_name($server, false);
        $port = substr($address, strrpos($address, ':') + 1);
        [$tab, $sent] = self::tab();
        // like pam-crawl's UrlGuard::pin(): pinned.test exists in no DNS, the guard hands curl its checked address
        $network = new GuardedNetwork(static function (string $url) use ($port): array {
            if (parse_url($url, PHP_URL_HOST) !== 'pinned.test') {
                throw new \InvalidArgumentException('refused');
            }

            return [CURLOPT_RESOLVE => ['pinned.test:' . $port . ':127.0.0.1']];
        });

        $network->start($tab, ['requestId' => 'refused', 'request' => ['url' => 'http://inside.test:' . $port . '/', 'method' => 'GET']]);
        self::assertSame([['Fetch.failRequest', 'refused', 'AccessDenied']], self::fired($sent));
        self::assertFalse($network->pending());
        self::assertFalse(@stream_socket_accept($server, 0.2), 'a refused URL reached the socket');

        $network->start($tab, ['requestId' => 'pinned', 'request' => ['url' => 'http://pinned.test:' . $port . '/page', 'method' => 'GET']]);
        $deadline = microtime(true) + 10;
        $host = null;
        while ($network->pending() && microtime(true) < $deadline) {
            $network->tick();
            $client = @stream_socket_accept($server, 0.01);
            if ($client !== false) {
                // newer libcurl writes the request on a later curl_multi_exec() than the connect:
                // keep ticking while the head arrives instead of blocking on the socket
                stream_set_blocking($client, false);
                $head = '';
                while (!str_contains($head, "\r\n\r\n") && !feof($client) && microtime(true) < $deadline) {
                    $network->tick();
                    $chunk = fread($client, 4096);
                    if ($chunk === false) {
                        break;
                    }
                    $head .= $chunk;
                    if ($chunk === '') {
                        usleep(1000);
                    }
                }
                preg_match('/^host: *(\S+)/mi', $head, $match);
                $host = $match[1] ?? null;
                fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
                fclose($client);
            }
        }
        $network->close();

        self::assertSame('pinned.test:' . $port, $host, 'Host keeps the name');
        $last = $sent[count($sent) - 1];
        $params = is_array($last['params'] ?? null) ? $last['params'] : [];
        self::assertSame('Fetch.fulfillRequest', $last['method'] ?? null);
        self::assertSame(200, $params['responseCode'] ?? null);
        self::assertSame(base64_encode('ok'), $params['body'] ?? null);
    }

    public function testRequestBodiesCountAgainstTheMemoryBoundUntilTheirTransferEnds(): void
    {
        [$tab, $sent] = self::tab();
        $network = new GuardedNetwork(static fn (string $url): string => $url, maxBodyBytes: 2048, maxBufferedBytes: 3000);

        $network->start($tab, self::post('r1', 1200));
        $network->start($tab, self::post('r2', 1200));
        $network->start($tab, self::post('r3', 1200)); // 3600 bytes would be held
        $network->start($tab, self::post('r4', 600)); // still fits: 3000

        self::assertSame([['Fetch.failRequest', 'r3', 'Aborted']], self::fired($sent));
        self::assertTrue($network->pending());
        $network->forget($tab); // the tab closed: its bodies are released
        $network->start($tab, self::post('r5', 2048));
        self::assertSame([['Fetch.failRequest', 'r3', 'Aborted']], self::fired($sent));
        $network->close();
    }

    public function testWaitingRequestsKeepTheirBodiesWithinTheBound(): void
    {
        [$tab, $sent] = self::tab();
        $network = new GuardedNetwork(static fn (string $url): string => $url, maxBodyBytes: 2048, maxBufferedBytes: 3000);
        for ($i = 0; $i < GuardedNetwork::MAX_TRANSFERS; $i++) {
            $network->start($tab, ['requestId' => 'g'.$i, 'request' => ['url' => 'http://127.0.0.1:9/'.$i, 'method' => 'GET']]);
        }

        $network->start($tab, self::post('w1', 2000)); // all transfers busy: waits, and its body counts
        $network->start($tab, self::post('w2', 2000));

        self::assertSame([['Fetch.failRequest', 'w2', 'Aborted']], self::fired($sent));
        $network->forget($tab);
        $network->start($tab, self::post('w3', 2000));
        self::assertCount(1, self::fired($sent));
        $network->close();
    }

    public function testChromeIsAskedToLeaveRequestBodiesOutOfNetworkEvents(): void
    {
        self::assertSame(['maxPostDataSize' => PageState::MAX_POST_DATA], ChromeEngine::networkParams());
        self::assertSame([], LightpandaEngine::networkParams());
    }

    /**
     * A paused POST to a discard address with a body of $bytes bytes (no transfer is ever driven here).
     *
     * @return array<string, mixed>
     */
    private static function post(string $requestId, int $bytes): array
    {
        return ['requestId' => $requestId, 'request' => [
            'url' => 'http://127.0.0.1:9/post',
            'method' => 'POST',
            'postDataEntries' => [['bytes' => base64_encode(str_repeat('a', $bytes))]],
        ]];
    }

    /**
     * A tab whose client records what it sends.
     *
     * @return array{Tab, \ArrayObject<int, array<string, mixed>>}
     */
    private static function tab(): array
    {
        $sent = new \ArrayObject();
        $transport = new class($sent) implements Transport {
            /** @param \ArrayObject<int, array<string, mixed>> $sent */
            public function __construct(private readonly \ArrayObject $sent)
            {
            }

            public function send(string $payload): void
            {
                $message = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
                $this->sent->append(is_array($message) ? $message : []);
            }

            public function receive(float $timeoutSeconds): ?string
            {
                return null;
            }

            public function close(): void
            {
            }
        };
        $client = \Closure::bind(static function (Transport $transport): Client {
            $channel = new Channel($transport);

            return new Client(new Connection($channel), $channel, 'ws://127.0.0.1:9/devtools/browser/test');
        }, null, Client::class)($transport);
        $engine = new class(new BrowserConfig()) extends Engine {
            public function name(): string
            {
                return 'chrome';
            }

            public function openTab(): Tab
            {
                throw new \LogicException('not used');
            }

            public function clients(): array
            {
                return [];
            }

            protected function shutdown(): void
            {
            }
        };

        return [new Tab($engine, $client, 'target-1', 'session-1'), $sent];
    }

    /**
     * @param \ArrayObject<int, array<string, mixed>> $sent
     * @return list<array{string, mixed, mixed}> method, requestId and errorReason of each command
     */
    private static function fired(\ArrayObject $sent): array
    {
        $out = [];
        foreach ($sent as $message) {
            $params = is_array($message['params'] ?? null) ? $message['params'] : [];
            $out[] = [is_string($message['method'] ?? null) ? $message['method'] : '', $params['requestId'] ?? null, $params['errorReason'] ?? null];
        }

        return $out;
    }
}
