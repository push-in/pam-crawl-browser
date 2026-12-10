<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Integration;

use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Response;
use Pam\Crawl\Render\RenderOptions;
use Pam\Crawl\Render\VirtualScroll;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Real headless Chrome (GPU) against local fixtures, driven through the Renderer contract. */
#[Group('browser')]
final class ChromeRendererTest extends TestCase
{
    private static ?FixtureServer $server = null;
    /** a second origin (another port) for cross-origin iframes */
    private static ?FixtureServer $other = null;
    private static ?BrowserRenderer $renderer = null;
    private static string $downloads = '';

    public static function setUpBeforeClass(): void
    {
        if (ChromeEngine::locate() === null) {
            return;
        }
        self::$server = FixtureServer::start();
        self::$other = FixtureServer::start();
        self::$downloads = sys_get_temp_dir().'/pam-crawl-browser-test-'.getmypid();
        self::$renderer = BrowserRenderer::chrome(new BrowserConfig(tabs: 3, screenshotHeightThreshold: 4000, downloadsPath: self::$downloads));
    }

    public static function tearDownAfterClass(): void
    {
        self::$renderer?->close();
        self::$renderer = null;
        self::$server?->stop();
        self::$server = null;
        self::$other?->stop();
        self::$other = null;
        foreach (glob(self::$downloads.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir(self::$downloads)) {
            rmdir(self::$downloads);
        }
    }

    protected function setUp(): void
    {
        if (self::$renderer === null || self::$server === null) {
            self::markTestSkipped('Chrome or php -S not available');
        }
    }

    private static function url(string $path): string
    {
        return (self::$server ?? throw new \LogicException())->url($path);
    }

    /** @param array<string, mixed> $options */
    private static function one(string $path, array $options = []): Response
    {
        $renderer = self::$renderer ?? throw new \LogicException();
        foreach ($renderer->render([new Request(self::url($path))], (new RenderOptions())->with($options)) as $response) {
            return $response;
        }
        throw new \LogicException('no response');
    }

    public function testSpaIsRenderedWithJsResults(): void
    {
        $r = self::one('spa.html', ['js' => ['return document.title', 'return 6 * 7', 'throw new Error("nope")']]);
        self::assertNull($r->error);
        self::assertSame(200, $r->status);
        self::assertSame('chrome', $r->artifacts['renderer']);
        self::assertStringContainsString('quick brown fox', $r->body);
        self::assertSame('text/html; charset=utf-8', $r->header('content-type'));
        $js = $r->artifacts['js'];
        self::assertIsArray($js);
        self::assertSame('SPA Loaded', $js[0]);
        self::assertSame(42, $js[1]);
        self::assertIsArray($js[2]);
        self::assertFalse($js[2]['success']);
    }

    public function testARequestBodyLargerThanACdpMessageDoesNotBreakTheRenderer(): void
    {
        // Network.enable without maxPostDataSize made Chrome copy this 12 MiB body into an
        // ~88 MiB Network.requestWillBeSent event: over the 64 MiB CDP message limit, that
        // render threw and every later render on the renderer threw too
        $r = self::one('post-body.html', ['js' => ['return await window.postResult']]);
        self::assertNull($r->error, (string) $r->error);
        $js = $r->artifacts['js'] ?? null;
        self::assertIsArray($js);
        self::assertSame(200, $js[0] ?? null);

        $after = self::one('spa.html', ['js' => ['return document.title']]);
        self::assertNull($after->error, (string) $after->error);
        $js = $after->artifacts['js'] ?? null;
        self::assertIsArray($js);
        self::assertSame('SPA Loaded', $js[0] ?? null);
    }

    public function testAConsoleLogOverTheMessageLimitDoesNotBreakTheRenderer(): void
    {
        // #255: a 70 MiB console.log() is an event over the 64 MiB CDP message limit. With
        // pam-browser 1.0.3 the transport never consumed it: that render and every later one threw
        $r = self::one('console-huge.html', ['js' => ['return document.title']]);
        self::assertNull($r->error, (string) $r->error);
        $js = $r->artifacts['js'] ?? null;
        self::assertIsArray($js);
        self::assertSame('logged', $js[0] ?? null);

        $after = self::one('spa.html', ['js' => ['return document.title']]);
        self::assertNull($after->error, (string) $after->error);
        $js = $after->artifacts['js'] ?? null;
        self::assertIsArray($js);
        self::assertSame('SPA Loaded', $js[0] ?? null);
    }

    public function testLargeConsoleEventsAreNotKeptAfterTheRender(): void
    {
        // #255: pam-browser 1.0.3 kept the last 256 events of every method for waitForEvent(),
        // even after listeners had them: these 20 x 10 MiB stayed allocated (~200 MiB)
        $before = memory_get_usage();
        $r = self::one('console-many.html', ['js' => ['return document.title']]);
        self::assertNull($r->error, (string) $r->error);
        unset($r);
        $kept = memory_get_usage() - $before;
        self::assertLessThan(16 * 1024 * 1024, $kept, sprintf('%.1f MiB of console events stayed in memory', $kept / 1048576));
    }

    public function testChromeSpeaksCdpOverItsPipeAndOpensNoDebuggingPort(): void
    {
        // #137: a debugging port on 127.0.0.1 lets any local account drive the browser
        $renderer = BrowserRenderer::chrome(new BrowserConfig(tabs: 1));
        try {
            foreach ($renderer->render([new Request(self::url('spa.html'))], (new RenderOptions())->with(['js' => ['return document.title']])) as $response) {
                self::assertNull($response->error, (string) $response->error);
            }
            $pid = self::chromePid($renderer);
            self::assertGreaterThan(0, $pid);
            $engine = (new \ReflectionProperty(BrowserRenderer::class, 'chrome'))->getValue($renderer);
            self::assertInstanceOf(ChromeEngine::class, $engine);
            $process = (new \ReflectionProperty(ChromeEngine::class, 'process'))->getValue($engine);
            self::assertInstanceOf(\Pam\Browser\Chromium\BrowserProcess::class, $process);
            self::assertNull($process->webSocketUrl);
            self::assertFileDoesNotExist($process->userDataDirectory.'/DevToolsActivePort');
            $cmdline = @file_get_contents('/proc/'.$pid.'/cmdline');
            if (is_string($cmdline)) {
                // Never the whole command line in a failure message: it carries the profile path and any chromeArgs.
                $arguments = explode("\0", $cmdline);
                self::assertTrue(in_array('--remote-debugging-pipe', $arguments, true), 'Chrome runs without --remote-debugging-pipe');
                self::assertSame([], array_values(preg_grep('/^--remote-debugging-(port|address)/', $arguments) ?: []), 'Chrome opens a debugging port');
            }
        } finally {
            $renderer->close();
        }
    }

    public function testANewChromeStartsWhenTheOldOneDied(): void
    {
        $renderer = BrowserRenderer::chrome(new BrowserConfig(tabs: 1));
        try {
            $render = static function () use ($renderer): Response {
                foreach ($renderer->render([new Request(self::url('spa.html'))], (new RenderOptions())->with(['js' => ['return document.title']])) as $response) {
                    return $response;
                }
                throw new \LogicException('no response');
            };
            self::assertNull($render()->error);
            $pid = self::chromePid($renderer);
            self::assertGreaterThan(0, $pid);
            posix_kill($pid, SIGKILL);
            for ($i = 0; $i < 100 && posix_kill($pid, 0); $i++) {
                usleep(50_000);
            }

            // the pooled tab belongs to the dead browser: the render discards the engine and
            // runs the request again on a new Chrome instead of failing until restart
            $again = $render();
            self::assertNull($again->error, (string) $again->error);
            $js = $again->artifacts['js'] ?? null;
            self::assertIsArray($js);
            self::assertSame('SPA Loaded', $js[0] ?? null);
            self::assertNotSame($pid, self::chromePid($renderer));
        } finally {
            $renderer->close();
        }
    }

    /** PID of the Chrome process a renderer launched (test-only reflection). */
    private static function chromePid(BrowserRenderer $renderer): int
    {
        $engine = (new \ReflectionProperty(BrowserRenderer::class, 'chrome'))->getValue($renderer);
        if (!$engine instanceof ChromeEngine) {
            return 0;
        }
        $process = (new \ReflectionProperty(ChromeEngine::class, 'process'))->getValue($engine);
        if (!$process instanceof \Pam\Browser\Chromium\BrowserProcess) {
            return 0;
        }
        $handle = (new \ReflectionProperty(\Pam\Browser\Chromium\BrowserProcess::class, 'process'))->getValue($process);

        return is_resource($handle) ? proc_get_status($handle)['pid'] : 0;
    }

    public function testParallelTabsYieldEveryPage(): void
    {
        $renderer = self::$renderer ?? throw new \LogicException();
        $paths = ['spa.html', 'static.html', 'consent.html', 'frames.html', 'scroll.html', 'emulation.html'];
        $seen = [];
        $t = microtime(true);
        foreach ($renderer->render(array_map(static fn (string $p): Request => new Request(self::url($p)), $paths), new RenderOptions()) as $response) {
            self::assertSame(200, $response->status, $response->url);
            $seen[] = basename($response->url);
        }
        sort($seen);
        $expected = $paths;
        sort($expected);
        self::assertSame($expected, $seen);
        self::assertLessThan(15.0, microtime(true) - $t);
    }

    public function testWaitForAndTimeout(): void
    {
        $ok = self::one('spa.html', ['waitFor' => 'css:main h1', 'waitForTimeout' => 5.0]);
        self::assertNull($ok->error);
        self::assertStringContainsString('Rendered by JavaScript', $ok->body);
        $js = self::one('spa.html', ['waitFor' => 'js:() => document.title === "SPA Loaded"', 'waitForTimeout' => 5.0]);
        self::assertNull($js->error);
        $bad = self::one('static.html', ['waitFor' => '#never-there', 'waitForTimeout' => 0.5]);
        self::assertNotNull($bad->error);
        self::assertStringContainsString('Wait condition failed', $bad->error);
        self::assertStringContainsString('Server rendered article', $bad->body, 'the HTML is still returned');
    }

    public function testScreenshotPdfAndMhtml(): void
    {
        $r = self::one('static.html', ['screenshot' => true, 'pdf' => true, 'mhtml' => true]);
        self::assertIsString($r->artifacts['screenshot']);
        self::assertStringStartsWith("\x89PNG", $r->artifacts['screenshot']);
        self::assertIsString($r->artifacts['pdf']);
        self::assertStringStartsWith('%PDF-', $r->artifacts['pdf']);
        self::assertIsString($r->artifacts['mhtml']);
        self::assertStringContainsString('Server rendered article', quoted_printable_decode($r->artifacts['mhtml']));
    }

    public function testTallPageScreenshotIsCapturedInChunksAndStitched(): void
    {
        $r = self::one('tall.html', ['screenshot' => true]);
        $png = $r->artifacts['screenshot'];
        self::assertIsString($png);
        if (!function_exists('imagecreatefromstring')) {
            self::assertCount(3, is_array($r->artifacts['screenshots'] ?? null) ? $r->artifacts['screenshots'] : []);
            return;
        }
        $size = getimagesizefromstring($png);
        self::assertIsArray($size);
        self::assertSame(9000, $size[1], 'three 4000px chunks stitched into the full height');
    }

    public function testFullPageScanLoadsInfiniteScroll(): void
    {
        $r = self::one('scroll.html', ['scanFullPage' => true, 'scrollDelay' => 0.1, 'maxScrollSteps' => 20]);
        self::assertStringContainsString('Feed item number 15', $r->body);
        $plain = self::one('scroll.html');
        self::assertStringNotContainsString('Feed item number 15', $plain->body);
    }

    public function testVirtualScrollCollectsRecycledRows(): void
    {
        $r = self::one('virtual.html', ['virtualScroll' => new VirtualScroll('#list', 30, 'container_height', 0.05)]);
        $stats = $r->artifacts['virtualScroll'];
        self::assertIsArray($stats);
        self::assertTrue($stats['replaced']);
        self::assertStringContainsString('Virtual row 1<', $r->body);
        self::assertStringContainsString('Virtual row 40<', $r->body);
        self::assertSame(1, substr_count($r->body, 'Virtual row 3<'), 'rows are deduplicated');
    }

    public function testIframesAndShadowDom(): void
    {
        $r = self::one('frames.html', ['processIframes' => true, 'flattenShadowDom' => true]);
        self::assertStringContainsString('Content from the same origin iframe', $r->body);
        self::assertStringContainsString('extracted-iframe-content-0', $r->body);
        self::assertStringContainsString('<div id="host"><p>Text inside a closed shadow root</p></div>', $r->body);
        $plain = self::one('frames.html');
        self::assertStringContainsString('<div id="host"></div>', $plain->body);
        self::assertStringContainsString('<iframe', $plain->body);
    }

    public function testCrossOriginIframesAreInlined(): void
    {
        $port = (int) parse_url((self::$other ?? throw new \LogicException())->base, PHP_URL_PORT);
        $r = self::one('cross.php?port='.$port, ['processIframes' => true]);
        self::assertNull($r->error);
        // localhost:<other> is another site (out-of-process frame, own CDP session);
        // 127.0.0.1:<other> is same-site but cross-origin (isolated world in the page's process)
        self::assertStringContainsString('Frame content from cross-site origin', $r->body);
        self::assertStringContainsString('Frame content from same-site origin', $r->body);
        self::assertStringContainsString('Content from the same origin iframe', $r->body);
        self::assertStringNotContainsString('<iframe', $r->body);
        self::assertStringContainsString('data-cross-origin="1"', $r->body);
        $stats = $r->artifacts['iframes'] ?? null;
        self::assertIsArray($stats);
        self::assertSame(3, $stats['inlined']);
        self::assertSame(2, $stats['crossOrigin']);

        $plain = self::one('cross.php?port='.$port);
        self::assertSame(3, substr_count($plain->body, '<iframe'));
    }

    public function testNetworkResponseBodies(): void
    {
        $r = self::one('bodies.html', ['captureNetwork' => true, 'extra' => ['networkBodies' => true, 'networkBodyMaxBytes' => 64]]);
        $network = $r->artifacts['network'] ?? null;
        self::assertIsArray($network);
        $byUrl = [];
        foreach ($network as $entry) {
            if (is_array($entry) && ($entry['event_type'] ?? null) === 'response' && is_string($entry['url'] ?? null)) {
                $byUrl[basename((string) parse_url($entry['url'], PHP_URL_PATH))] = $entry;
            }
        }
        self::assertArrayHasKey('frame-child.html', $byUrl);
        $child = $byUrl['frame-child.html'];
        self::assertIsString($child['body']);
        self::assertStringStartsWith('<!doctype html>', $child['body']);
        self::assertSame(64, strlen($child['body']));
        self::assertTrue($child['body_truncated']);
        self::assertFalse($child['body_base64']);
        self::assertArrayHasKey('pixel.png', $byUrl);
        self::assertNull($byUrl['pixel.png']['body']);
        self::assertSame('binary', $byUrl['pixel.png']['body_skipped']);

        $binary = self::one('bodies.html', ['captureNetwork' => true, 'extra' => ['networkBodies' => true, 'networkBinaryBodies' => true]]);
        $entries = $binary->artifacts['network'] ?? [];
        self::assertIsArray($entries);
        foreach ($entries as $entry) {
            if (is_array($entry) && ($entry['event_type'] ?? null) === 'response' && is_string($entry['url'] ?? null) && str_ends_with($entry['url'], '/pixel.png')) {
                self::assertTrue($entry['body_base64']);
                self::assertIsString($entry['body']);
                self::assertStringStartsWith("\x89PNG", (string) base64_decode($entry['body'], true));
                return;
            }
        }
        self::fail('pixel.png response not captured');
    }

    public function testConsentPopupRemoval(): void
    {
        $r = self::one('consent.html', ['removeConsentPopups' => true, 'removeOverlays' => true]);
        self::assertStringNotContainsString('Accept cookies banner text', $r->body);
        self::assertStringContainsString('The real article text', $r->body);
    }

    public function testIdentityHeadersCookiesAndStealth(): void
    {
        $r = self::one('headers.php', [
            'stealth' => true,
            'js' => ['return [navigator.webdriver === undefined || navigator.webdriver === false, navigator.userAgent]'],
            'extra' => ['userAgent' => 'PamCrawlTest/1.0', 'headers' => ['X-Test' => 'yes'], 'cookies' => ['session' => 's3cr3t']],
        ]);
        self::assertSame(200, $r->status);
        self::assertSame(['yes'], $r->headers['x-fixture'] ?? null);
        preg_match('#<pre id="h">(.*)</pre>#', $r->body, $m);
        self::assertSame(['ua' => 'PamCrawlTest/1.0', 'x' => 'yes', 'cookie' => 'session=s3cr3t'], json_decode(html_entity_decode($m[1] ?? ''), true));
        $js = $r->artifacts['js'];
        self::assertIsArray($js);
        self::assertSame([true, 'PamCrawlTest/1.0'], $js[0]);
        $default = self::one('static.html', ['js' => ['return navigator.userAgent']]);
        self::assertIsArray($default->artifacts['js']);
        self::assertIsString($default->artifacts['js'][0]);
        self::assertStringNotContainsString('Headless', $default->artifacts['js'][0]);
    }

    public function testEmulation(): void
    {
        $r = self::one('emulation.html', [
            'viewport' => [390, 844], 'deviceScaleFactor' => 2.0, 'mobile' => true, 'locale' => 'pt-BR', 'timezone' => 'America/Sao_Paulo',
            'geolocation' => ['latitude' => -23.55, 'longitude' => -46.63],
            'js' => ['return [innerWidth, devicePixelRatio, navigator.language, Intl.DateTimeFormat().resolvedOptions().timeZone]',
                'return await new Promise(r => navigator.geolocation.getCurrentPosition(p => r(p.coords.latitude), e => r(e.message)))'],
        ]);
        $js = $r->artifacts['js'];
        self::assertIsArray($js);
        self::assertSame([390, 2, 'pt-BR', 'America/Sao_Paulo'], $js[0]);
        self::assertSame(-23.55, $js[1]);
    }

    public function testRedirectStatusAndErrors(): void
    {
        $r = self::one('redirect.php');
        self::assertSame(200, $r->status);
        self::assertStringEndsWith('/static.html', $r->url);
        self::assertSame([['url' => self::url('redirect.php'), 'status' => 302]], $r->artifacts['redirects']);
        $missing = self::one('missing.php');
        self::assertSame(404, $missing->status);
        self::assertNull($missing->error);
        $down = self::one('static.html', ['extra' => []]);
        self::assertNull($down->error);
        $closed = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($closed);
        $port = (int) substr((string) stream_socket_get_name($closed, false), strrpos((string) stream_socket_get_name($closed, false), ':') + 1);
        fclose($closed);
        $refused = (self::$renderer ?? throw new \LogicException())->render([new Request('http://127.0.0.1:'.$port.'/')], new RenderOptions());
        foreach ($refused as $response) {
            self::assertNotNull($response->error);
            self::assertStringContainsString('ERR_CONNECTION_REFUSED', $response->error);
        }
    }

    public function testNetworkAndConsoleCapture(): void
    {
        $r = self::one('console.html', ['captureNetwork' => true, 'captureConsole' => true]);
        $console = $r->artifacts['console'];
        self::assertIsArray($console);
        $texts = array_column($console, 'text', 'type');
        self::assertSame('hello from the page 42', $texts['log'] ?? null);
        self::assertSame('careful', $texts['warning'] ?? null);
        self::assertStringContainsString('boom', is_string($texts['pageerror'] ?? null) ? $texts['pageerror'] : '');
        $network = $r->artifacts['network'];
        self::assertIsArray($network);
        $responses = array_values(array_filter($network, static fn (mixed $e): bool => is_array($e) && $e['event_type'] === 'response'));
        self::assertNotEmpty($responses);
        self::assertSame(200, $responses[0]['status']);
    }

    public function testBlockResources(): void
    {
        $r = self::one('blocked.html', ['blockResources' => ['image', 'stylesheet'], 'captureNetwork' => true]);
        self::assertStringContainsString('Resources page', $r->body);
        $network = $r->artifacts['network'];
        self::assertIsArray($network);
        $failed = array_values(array_filter($network, static fn (mixed $e): bool => is_array($e) && $e['event_type'] === 'request_failed'));
        $urls = array_map(static fn (array $e): string => is_string($e['url']) ? basename($e['url']) : '', $failed);
        sort($urls);
        self::assertSame(['pixel.png', 'style.css'], $urls);
    }

    public function testDownloadsAreSaved(): void
    {
        $r = self::one('download.php');
        self::assertNull($r->error);
        self::assertNotNull($r->file);
        self::assertSame("id,name\n1,alpha\n2,beta\n", file_get_contents($r->file));
        self::assertSame([$r->file], $r->artifacts['downloads']);
    }

    public function testSessionKeepsTheTab(): void
    {
        $renderer = self::$renderer ?? throw new \LogicException();
        $first = new RenderOptions(sessionId: 'login', js: ['window.__token = "t-123"; return true']);
        foreach ($renderer->render([new Request(self::url('static.html'))], $first) as $response) {
            self::assertSame([true], $response->artifacts['js']);
        }
        $second = new RenderOptions(sessionId: 'login', js: ['return window.__token || null'], extra: ['jsOnly' => true]);
        foreach ($renderer->render([new Request(self::url('static.html'))], $second) as $response) {
            self::assertSame(['t-123'], $response->artifacts['js']);
            self::assertSame('login', $response->artifacts['sessionId']);
        }
        self::assertSame(['login'], $renderer->sessions());
        $renderer->killSession('login');
        self::assertSame([], $renderer->sessions());
    }
}
