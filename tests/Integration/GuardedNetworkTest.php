<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Integration;

use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Response;
use Pam\Crawl\Render\RenderOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A URL guard keeps Chrome off the network (push-in/pam-crawl SSRF): a page served under a
 * "public" name tries to reach an "internal" listener through a name that resolves to it,
 * its IP literal, a redirect and WebSockets. The guard refuses the internal port by URL and,
 * like pam-crawl's UrlGuard, by connected peer (CURLOPT_PREREQFUNCTION); the listener must
 * see no connection at all, while the public page still renders.
 */
#[Group('browser')]
final class GuardedNetworkTest extends TestCase
{
    private static ?FixtureServer $server = null;
    private static ?BrowserRenderer $renderer = null;
    /** @var resource|null */
    private static $internal = null;
    private static int $internalPort = 0;
    private static int $publicPort = 0;
    /** @var list<string> URLs the guard was asked about */
    private static array $checked = [];

    public static function setUpBeforeClass(): void
    {
        if (ChromeEngine::locate() === null) {
            return;
        }
        self::$server = FixtureServer::start();
        if (self::$server === null) {
            return;
        }
        self::$publicPort = (int) parse_url(self::$server->base, PHP_URL_PORT);
        $internal = stream_socket_server('tcp://127.0.0.1:0');
        if ($internal === false) {
            throw new \RuntimeException('No internal listener.');
        }
        self::$internal = $internal;
        $name = (string) stream_socket_get_name($internal, false);
        self::$internalPort = (int) substr($name, (int) strrpos($name, ':') + 1);
        $internalPort = self::$internalPort;
        $guard = static function (string $url) use ($internalPort): string {
            self::$checked[] = $url;
            $host = (string) parse_url($url, PHP_URL_HOST);
            if (filter_var($host, FILTER_VALIDATE_IP) !== false && (int) parse_url($url, PHP_URL_PORT) === $internalPort) {
                throw new \InvalidArgumentException("Address {$host} is private or reserved.");
            }
            return $url;
        };
        self::$renderer = BrowserRenderer::chrome(new BrowserConfig(
            tabs: 2,
            urlGuard: $guard,
            guardCurlOptions: [
                // "alias.test" stands for a public name whose DNS answer is internal (127.0.0.1.nip.io)
                CURLOPT_RESOLVE => ['public.test:'.self::$publicPort.':127.0.0.1', 'alias.test:'.$internalPort.':127.0.0.1'],
                CURLOPT_PREREQFUNCTION => static fn (\CurlHandle $h, string $ip, string $local, int $port): int
                    => $port === $internalPort ? CURL_PREREQFUNC_ABORT : CURL_PREREQFUNC_OK,
            ],
        ));
    }

    public static function tearDownAfterClass(): void
    {
        self::$renderer?->close();
        self::$renderer = null;
        self::$server?->stop();
        self::$server = null;
        if (is_resource(self::$internal)) {
            fclose(self::$internal);
        }
        self::$internal = null;
    }

    protected function setUp(): void
    {
        if (self::$renderer === null || self::$server === null) {
            self::markTestSkipped('Chrome or php -S not available');
        }
    }

    /** @param array<string, mixed> $options */
    private static function render(string $url, array $options = []): Response
    {
        $renderer = self::$renderer ?? throw new \LogicException();
        foreach ($renderer->render([new Request($url)], (new RenderOptions())->with($options)) as $response) {
            return $response;
        }
        throw new \LogicException('no response');
    }

    /**
     * Requests the internal listener received since the last call: queued connections that
     * sent bytes. The guard checks the connected peer in CURLOPT_PREREQFUNCTION, which curl
     * calls once the TCP connection is up and before it writes the request, so a refused
     * fetch shows up as a connection that closes without sending anything (pam-crawl's
     * plain fetches behave the same way).
     */
    private static function internalRequests(): int
    {
        $count = 0;
        while (is_resource(self::$internal) && ($client = @stream_socket_accept(self::$internal, 0)) !== false) {
            stream_set_timeout($client, 1);
            $data = fread($client, 1024);
            if (is_string($data) && $data !== '') {
                $count++;
            }
            fclose($client);
        }
        return $count;
    }

    public function testAPageCannotReachAnInternalAddressInAnyWay(): void
    {
        self::internalRequests();
        $url = 'http://public.test:'.self::$publicPort.'/guarded.html?internal='.self::$internalPort;
        $r = self::render($url, ['js' => ['return await window.guardResults']]);

        self::assertNull($r->error, (string) $r->error);
        self::assertSame(200, $r->status);
        self::assertStringContainsString('public content', $r->body);
        $js = $r->artifacts['js'] ?? null;
        self::assertIsArray($js);
        $results = $js[0] ?? null;
        self::assertIsArray($results);
        ksort($results);
        self::assertSame([
            'fetch-ip' => 'blocked',
            'fetch-name' => 'blocked',
            'img-name' => 'blocked',
            'img-redirect' => 'blocked',
            'ws-ip' => 'blocked',
            'ws-name' => 'blocked',
        ], $results);
        self::assertSame(0, self::internalRequests(), 'the internal listener got a request');
        // the guard saw the page's own requests and the redirect target
        self::assertContains('http://alias.test:'.self::$internalPort.'/img-redirect.png', self::$checked);
    }

    public function testANameThatResolvesInternallyIsRefusedForTheDocumentToo(): void
    {
        self::internalRequests();
        $r = self::render('http://alias.test:'.self::$internalPort.'/');

        self::assertNotNull($r->error);
        self::assertSame(0, self::internalRequests());
    }

    public function testABodyOverTheLimitFailsWithoutBreakingThePage(): void
    {
        $before = memory_get_peak_usage();
        $r = self::render('http://public.test:'.self::$publicPort.'/guarded-big.html', ['js' => ['return await window.bigResults']]);

        self::assertNull($r->error, (string) $r->error);
        self::assertStringContainsString('bounded bodies', $r->body);
        $js = $r->artifacts['js'] ?? null;
        self::assertIsArray($js);
        // the 1 MiB filler is not a decodable PNG either, so only "not buffered past the limit" is checked for it
        self::assertSame('failed', is_array($js[0] ?? null) ? ($js[0]['big'] ?? null) : null);
        // the transfer stops at the 16 MiB cap instead of holding the 20 MiB body
        self::assertLessThan(19 * 1024 * 1024, memory_get_peak_usage() - $before, 'the 20 MiB body was buffered');
    }

    public function testARequestTooLargeToPauseFailsAtOnce(): void
    {
        // #255: its Fetch.requestPaused is over the CDP message limit. Dropped without a
        // failRequest, the request stayed paused and the page waited for the render timeout
        $started = microtime(true);
        $r = self::render('http://public.test:'.self::$publicPort.'/guarded-huge-post.html', ['js' => ['return await window.postResult']]);

        self::assertNull($r->error, (string) $r->error);
        $js = $r->artifacts['js'] ?? null;
        self::assertIsArray($js);
        $result = $js[0] ?? null;
        self::assertIsArray($result);
        self::assertSame('failed', $result['outcome'] ?? null);
        self::assertLessThan(10.0, microtime(true) - $started);

        self::assertStringContainsString('quick brown fox', self::render('http://public.test:'.self::$publicPort.'/spa.html')->body);
    }

    public function testPublicPagesStillRender(): void
    {
        $r = self::render('http://public.test:'.self::$publicPort.'/spa.html', ['js' => ['return document.title']]);

        self::assertNull($r->error, (string) $r->error);
        self::assertSame(200, $r->status);
        self::assertStringContainsString('quick brown fox', $r->body);
        $js = $r->artifacts['js'] ?? null;
        self::assertIsArray($js);
        self::assertSame('SPA Loaded', $js[0] ?? null);
    }
}
