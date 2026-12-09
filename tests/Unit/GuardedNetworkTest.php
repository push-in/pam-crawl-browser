<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\CommandPlan;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Browser\GuardedNetwork;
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
}
