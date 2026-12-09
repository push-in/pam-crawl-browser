<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Browser\Exception\MessageTooLarge;
use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Browser\Engine;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Browser\Engine\LightpandaEngine;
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

    public function testAutoPrefersLightpandaUnlessPixelsAreNeeded(): void
    {
        $plain = new RenderOptions();
        self::assertSame('lightpanda', BrowserRenderer::selectEngine('auto', $plain, true));
        self::assertSame('chrome', BrowserRenderer::selectEngine('auto', $plain, false));
        self::assertSame('chrome', BrowserRenderer::selectEngine('auto', new RenderOptions(screenshot: true), true));
        self::assertSame('chrome', BrowserRenderer::selectEngine('auto', new RenderOptions(pdf: true), true));
        self::assertSame('chrome', BrowserRenderer::selectEngine('auto', new RenderOptions(mhtml: true), true));
        self::assertSame('chrome', BrowserRenderer::selectEngine('auto', new RenderOptions(userDataDir: '/tmp/p'), true));
        self::assertSame('lightpanda', BrowserRenderer::selectEngine('auto', new RenderOptions(screenshot: true), true, true));
        self::assertSame('chrome', BrowserRenderer::selectEngine('auto', new RenderOptions(processIframes: true), true));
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
        $args = LightpandaEngine::arguments('/bin/lightpanda', 9333, new BrowserConfig(proxy: 'http://u:p@proxy:8080', verifyTls: false, lightpandaArgs: ['--obey-robots']));
        self::assertSame(['/bin/lightpanda', 'serve', '--host', '127.0.0.1', '--port', '9333'], array_slice($args, 0, 6));
        self::assertContains('--http-proxy', $args);
        self::assertContains('http://u:p@proxy:8080', $args);
        self::assertContains('--insecure-disable-tls-host-verification', $args);
        self::assertContains('--cdp-allow-timezone-override', $args);
        self::assertSame('--obey-robots', $args[count($args) - 1]);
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
