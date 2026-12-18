<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Browser\Exception\MessageTooLarge;
use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Browser\Engine;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Browser\Engine\LightpandaEngine;
use Pam\Crawl\Browser\Exception\EngineUnavailable;
use Pam\Crawl\Render\RenderOptions;
use PHPUnit\Framework\TestCase;

final class EngineTest extends TestCase
{
    public function testThePausedRequestOfADroppedEventIsFound(): void
    {
        self::assertSame('interception-job-7.0', Engine::pausedRequestId(new MessageTooLarge(1, 1, '{"method":"Fetch.requestPaused","params":{"requestId":"interception-job-7.0","request":{"url":"https://example.com/"')));
        self::assertNull(Engine::pausedRequestId(new MessageTooLarge(1, 1, '{"method":"Network.requestWillBeSent","params":{"requestId":"1.2","loaderId":"x"')));
        self::assertNull(Engine::pausedRequestId(new MessageTooLarge(1, 1, '{"method":"Fetch.requestPaused","params":{"request":{"url":"https://example.com/"')));
        self::assertNull(Engine::pausedRequestId(new MessageTooLarge(1, 1, '{"id":5,"result":{"requestId":"interception-job-7.0"')));
    }

    public function testAutoPrefersChromeOverItsPipeWhenBothAreInstalled(): void
    {
        // #421: auto keeps preferring Chrome, which needs nothing Lightpanda lacks
        $plain = new RenderOptions();
        self::assertSame('chrome', BrowserRenderer::selectEngine('auto', $plain, true));
        self::assertSame('chrome', BrowserRenderer::selectEngine('auto', $plain, true, false, true));
        self::assertSame('chrome', BrowserRenderer::selectEngine('auto', new RenderOptions(screenshot: true), true, true, true));
        self::assertSame('lightpanda', BrowserRenderer::selectEngine('lightpanda', $plain, true, false, true), 'asked for by name, it still runs');
    }

    public function testAutoTakesLightpandaOnlyWithoutChromeAndUnlessPixelsAreNeeded(): void
    {
        $plain = new RenderOptions();
        $noChrome = static fn (RenderOptions $o, bool $lightpanda = true, bool $capture = false): string => BrowserRenderer::selectEngine('auto', $o, $lightpanda, $capture, false);
        self::assertSame('lightpanda', $noChrome($plain));
        self::assertSame('chrome', $noChrome($plain, false));
        self::assertSame('chrome', $noChrome(new RenderOptions(screenshot: true)));
        self::assertSame('chrome', $noChrome(new RenderOptions(pdf: true)));
        self::assertSame('chrome', $noChrome(new RenderOptions(mhtml: true)));
        self::assertSame('chrome', $noChrome(new RenderOptions(userDataDir: '/tmp/p')));
        self::assertSame('lightpanda', $noChrome(new RenderOptions(screenshot: true), true, true));
        self::assertSame('chrome', $noChrome(new RenderOptions(processIframes: true)));
        self::assertSame('chrome', BrowserRenderer::selectEngine('lightpanda', new RenderOptions(geolocation: ['latitude' => 1.0, 'longitude' => 2.0]), true));
    }

    public function testExplicitEngines(): void
    {
        self::assertSame('chrome', BrowserRenderer::selectEngine('chrome', new RenderOptions(), true));
        self::assertSame('lightpanda', BrowserRenderer::selectEngine('lightpanda', new RenderOptions(), true));
        self::assertSame('chrome', BrowserRenderer::selectEngine('lightpanda', new RenderOptions(pdf: true), true), 'per-request fallback');
        self::assertSame('chrome', BrowserRenderer::selectEngine('lightpanda', new RenderOptions(), false));
        self::assertSame('ws://10.0.0.2:9222/devtools/browser/x', BrowserRenderer::selectEngine('ws://10.0.0.2:9222/devtools/browser/x', new RenderOptions(screenshot: true), true));
        self::assertSame('http://127.0.0.1:9222', BrowserRenderer::selectEngine('http://127.0.0.1:9222', new RenderOptions(), true));
    }

    public function testChromeArgumentsUseTheGpuAndNeverDisableIt(): void
    {
        $args = ChromeEngine::arguments(new BrowserConfig(proxy: 'http://u:p@proxy:8080', verifyTls: false, chromeArgs: ['--lang=pt-BR']));
        self::assertContains('--headless=new', $args);
        foreach (BrowserConfig::GPU_ARGS as $gpu) {
            self::assertContains($gpu, $args);
        }
        self::assertNotContains('--disable-gpu', $args);
        self::assertEmpty(preg_grep('/swiftshader/i', $args));
        self::assertContains('--proxy-server=http://proxy:8080', $args);
        self::assertContains('--ignore-certificate-errors', $args);
        self::assertContains('--lang=pt-BR', $args);

        $soft = ChromeEngine::arguments(new BrowserConfig(gpu: false, headless: false));
        self::assertNotContains('--enable-gpu', $soft);
        self::assertNotContains('--headless=new', $soft);
    }

    public function testProxyHelpers(): void
    {
        self::assertSame('socks5://10.0.0.1:1080', ChromeEngine::proxyServer('socks5://10.0.0.1:1080'));
        self::assertSame('http://proxy:3128', ChromeEngine::proxyServer('proxy:3128'));
        self::assertSame(['user', 'secret'], ChromeEngine::proxyCredentials('http://user:secret@proxy:3128'));
        self::assertNull(ChromeEngine::proxyCredentials(null));
    }

    public function testLightpandaArguments(): void
    {
        $args = LightpandaEngine::arguments('/bin/lightpanda', '/tmp/pam-crawl-lightpanda-x/cdp.sock', new BrowserConfig(proxy: 'http://u:p@proxy:8080', verifyTls: false, lightpandaArgs: ['--obey-robots']));
        self::assertSame(['/bin/lightpanda', 'serve', '--unix-socket', '/tmp/pam-crawl-lightpanda-x/cdp.sock'], array_slice($args, 0, 4));
        // #417: CDP without authentication never goes on a TCP port
        self::assertNotContains('--host', $args);
        self::assertNotContains('--port', $args);
        self::assertContains('--http-proxy', $args);
        self::assertContains('http://u:p@proxy:8080', $args);
        self::assertContains('--insecure-disable-tls-host-verification', $args);
        self::assertContains('--cdp-allow-timezone-override', $args);
        self::assertSame('--obey-robots', $args[count($args) - 1]);
    }

    public function testLightpandaSocketDirectoryIsNewAndPrivate(): void
    {
        if (!function_exists('posix_geteuid')) {
            self::markTestSkipped('POSIX ownership only');
        }
        $base = sys_get_temp_dir().'/pam-crawl-base-'.bin2hex(random_bytes(4));
        mkdir($base, 0755);
        $old = umask(0);
        try {
            $one = LightpandaEngine::privateDirectory($base);
            $two = LightpandaEngine::privateDirectory($base);
            self::assertNotSame($one, $two);
            foreach ([$one, $two] as $dir) {
                self::assertSame($base, dirname($dir));
                $stat = lstat($dir);
                self::assertIsArray($stat);
                self::assertSame(0700, $stat['mode'] & 0777, 'even with umask 0');
                self::assertSame(posix_geteuid(), $stat['uid']);
                self::assertLessThan(104, strlen($dir.'/cdp.sock'));
            }
        } finally {
            umask($old);
            foreach (glob($base.'/*') ?: [] as $dir) {
                rmdir($dir);
            }
            rmdir($base);
        }
    }

    public function testLightpandaSocketDirectoryFallsBackToTmpWhenTheBaseCannotHoldTheSocket(): void
    {
        // sockaddr_un holds 104 bytes on macOS, and Lightpanda refuses ':' in the path
        foreach (['/'.str_repeat('a', 60), '/var/tmp/x:y'] as $base) {
            $dir = LightpandaEngine::privateDirectory($base);
            try {
                self::assertSame('/tmp', dirname($dir));
            } finally {
                rmdir($dir);
            }
        }
    }

    public function testLightpandaSocketDirectoryNeedsAWritableBase(): void
    {
        $this->expectException(EngineUnavailable::class);
        $this->expectExceptionMessage('Unable to create a private directory for the Lightpanda socket in /nonexistent-pam-crawl');
        LightpandaEngine::privateDirectory('/nonexistent-pam-crawl');
    }

    public function testConfigFromRenderOptions(): void
    {
        $c = BrowserConfig::fromOptions(new RenderOptions(headless: false, userDataDir: '/tmp/profile', extra: [
            'proxy' => 'http://p:1', 'tabs' => 3, 'verifyTls' => false, 'downloadsPath' => '/tmp/dl', 'gpu' => false,
            'chromeArgs' => ['--a', 7], 'screenshotHeightThreshold' => 4000,
        ]));
        self::assertFalse($c->headless);
        self::assertSame('/tmp/profile', $c->userDataDir);
        self::assertSame('http://p:1', $c->proxy);
        self::assertSame(3, $c->tabs);
        self::assertFalse($c->verifyTls);
        self::assertSame('/tmp/dl', $c->downloadsPath);
        self::assertFalse($c->gpu);
        self::assertSame(['--a'], $c->chromeArgs);
        self::assertSame(4000, $c->screenshotHeightThreshold);
        self::assertSame(8, $c->with(['tabs' => 8])->tabs);
    }
}
