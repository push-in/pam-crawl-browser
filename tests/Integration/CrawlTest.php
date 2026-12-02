<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Integration;

use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Browser\Engine\LightpandaEngine;
use Pam\Crawl\Crawl;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** End to end through pam-crawl: the core finds this plugin by itself (BrowserRenderer::fromOptions). */
#[Group('browser')]
final class CrawlTest extends TestCase
{
    private static ?FixtureServer $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = FixtureServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    protected function setUp(): void
    {
        if (self::$server === null || ChromeEngine::locate() === null) {
            self::markTestSkipped('Chrome or php -S not available');
        }
    }

    private static function url(string $path): string
    {
        return (self::$server ?? throw new \LogicException())->url($path);
    }

    private static function requireLightpanda(): void
    {
        if (LightpandaEngine::locate() === null) {
            self::markTestSkipped('Lightpanda not installed');
        }
    }

    public function testRenderedSpaMarkdown(): void
    {
        $page = Crawl::url(self::url('spa.html'))->render()->get();
        self::assertTrue($page->rendered);
        self::assertStringContainsString('quick brown fox was injected client side', (string) $page->markdown);
        $plain = Crawl::url(self::url('spa.html'))->get();
        self::assertFalse($plain->rendered);
        self::assertStringNotContainsString('quick brown fox', (string) $plain->markdown);
    }

    public function testAutoModeRendersOnlyTheShell(): void
    {
        $pages = [];
        foreach (Crawl::urls([self::url('spa.html'), self::url('static.html')])->render()->engine('chrome')->all() as $page) {
            $pages[basename($page->url)] = $page;
        }
        self::assertTrue($pages['spa.html']->rendered);
        self::assertStringContainsString('quick brown fox', (string) $pages['spa.html']->markdown);
        self::assertFalse($pages['static.html']->rendered, 'a server-rendered page stays on plain HTTP');
        self::assertStringContainsString('fully server rendered', (string) $pages['static.html']->markdown);
    }

    public function testBrowserScreenshotAndPdf(): void
    {
        $page = Crawl::url(self::url('static.html'))->browser()->screenshot()->capturePdf()->get();
        self::assertTrue($page->rendered);
        self::assertIsString($page->screenshot);
        self::assertStringStartsWith("\x89PNG\r\n\x1a\n", $page->screenshot);
        self::assertIsArray(getimagesizefromstring($page->screenshot));
        self::assertIsString($page->pdfBytes);
        self::assertStringStartsWith('%PDF-', $page->pdfBytes);
        self::assertStringContainsString('%%EOF', substr($page->pdfBytes, -32));
    }

    public function testJsResultsAndWaitFor(): void
    {
        $page = Crawl::url(self::url('spa.html'))->engine('chrome')->waitFor('css:main h1', 5.0)->js('return document.title')->get();
        self::assertSame(['SPA Loaded'], $page->jsResults);
        self::assertStringContainsString('Rendered by JavaScript', (string) $page->markdown);
    }

    public function testCaptureConsoleAndNetwork(): void
    {
        $page = Crawl::url(self::url('console.html'))->engine('chrome')->captureConsole()->captureNetwork()->get();
        self::assertContains('hello from the page 42', array_column($page->console, 'text'));
        self::assertNotEmpty($page->network);
    }

    public function testLightpandaRendersTheSpa(): void
    {
        self::requireLightpanda();
        $page = Crawl::url(self::url('spa.html'))->engine('lightpanda')->browser()->js('return document.title')->get();
        self::assertSame('lightpanda', $page->response->artifacts['renderer']);
        self::assertSame(['SPA Loaded'], $page->jsResults);
        self::assertStringContainsString('quick brown fox was injected client side', (string) $page->markdown);
    }

    public function testLightpandaFallsBackToChromeForPixels(): void
    {
        self::requireLightpanda();
        $page = Crawl::url(self::url('static.html'))->engine('lightpanda')->screenshot()->get();
        self::assertSame('chrome', $page->response->artifacts['renderer']);
        self::assertIsString($page->screenshot);
    }

    public function testOneRendererServesManyCrawlsAndStopsItsProcesses(): void
    {
        self::requireLightpanda();
        $renderer = BrowserRenderer::fromOptions(new \Pam\Crawl\Render\RenderOptions());
        $titles = [];
        foreach ([self::url('spa.html'), self::url('frames.html')] as $url) {
            $titles[] = Crawl::url($url)->browser($renderer)->engine('lightpanda')->get()->meta->title;
        }
        self::assertSame(['SPA Loaded', 'Frames and shadow'], $titles);
        self::assertSame(['lightpanda'], $renderer->engines());
        $pid = $renderer->lightpandaPid();
        self::assertGreaterThan(0, $pid);
        $renderer->close();
        self::assertFalse(is_dir('/proc/'.$pid) && !str_contains((string) @file_get_contents('/proc/'.$pid.'/stat'), ') Z '), 'Lightpanda process stopped');
        self::assertSame([], $renderer->engines());
    }
}
