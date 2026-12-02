<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Crawl\Browser\CommandPlan;
use Pam\Crawl\Browser\Scripts;
use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Options;
use Pam\Crawl\Render\RenderOptions;
use PHPUnit\Framework\TestCase;

final class CommandPlanTest extends TestCase
{
    /**
     * @param list<array{string, array<string, mixed>, bool}> $commands
     * @return array<string, array<string, mixed>>
     */
    private static function byMethod(array $commands): array
    {
        $out = [];
        foreach ($commands as [$method, $params]) {
            $out[$method] = $params;
        }
        return $out;
    }

    public function testDefaultsOnlySetViewport(): void
    {
        $c = self::byMethod(CommandPlan::tabCommands(new RenderOptions()));
        self::assertSame(['Emulation.setDeviceMetricsOverride'], array_keys($c));
        self::assertSame(1280, $c['Emulation.setDeviceMetricsOverride']['width']);
        self::assertSame(800, $c['Emulation.setDeviceMetricsOverride']['height']);
        self::assertFalse($c['Emulation.setDeviceMetricsOverride']['mobile']);
    }

    public function testEmulationMapping(): void
    {
        $o = new RenderOptions(viewport: [390, 844], deviceScaleFactor: 3.0, mobile: true, locale: 'pt-BR', timezone: 'America/Sao_Paulo',
            geolocation: ['latitude' => -23.5, 'longitude' => -46.6]);
        $c = self::byMethod(CommandPlan::tabCommands($o));
        self::assertSame(390, $c['Emulation.setDeviceMetricsOverride']['width']);
        self::assertSame(3.0, $c['Emulation.setDeviceMetricsOverride']['deviceScaleFactor']);
        self::assertTrue($c['Emulation.setDeviceMetricsOverride']['mobile']);
        self::assertTrue($c['Emulation.setTouchEmulationEnabled']['enabled']);
        self::assertSame('pt-BR', $c['Emulation.setLocaleOverride']['locale']);
        self::assertSame('America/Sao_Paulo', $c['Emulation.setTimezoneOverride']['timezoneId']);
        self::assertSame(-23.5, $c['Emulation.setGeolocationOverride']['latitude']);
        self::assertSame(10.0, $c['Emulation.setGeolocationOverride']['accuracy']);

        $r = CommandPlan::requestCommands($o, new Request('https://example.com:8443/a'), 'Mozilla/5.0 (X11; Linux x86_64) Chrome/151.0');
        $grant = array_values(array_filter($r, static fn (array $c): bool => $c[0] === 'Browser.grantPermissions'))[0];
        self::assertTrue($grant[2], 'browser-level command');
        self::assertSame('https://example.com:8443', $grant[1]['origin']);
        $ua = self::byMethod($r)['Network.setUserAgentOverride'];
        self::assertSame('pt-BR,pt;q=0.9', $ua['acceptLanguage']);
        self::assertSame('Linux x86_64', $ua['platform']);
    }

    public function testBlockedResourcesEnableFetch(): void
    {
        $o = new RenderOptions(blockResources: ['images', 'CSS', 'font', 'bogus', 'image']);
        self::assertSame(['image', 'stylesheet', 'font'], CommandPlan::blockedTypes($o));
        $c = self::byMethod(CommandPlan::tabCommands($o));
        self::assertFalse($c['Fetch.enable']['handleAuthRequests']);
        self::assertSame([['urlPattern' => '*', 'requestStage' => 'Request']], $c['Fetch.enable']['patterns']);
    }

    public function testProxyCredentialsEnableAuthHandling(): void
    {
        $o = new RenderOptions(extra: ['proxy' => 'http://us%40er:p%3Ass@proxy.local:3128']);
        self::assertSame(['us@er', 'p:ss'], CommandPlan::credentials($o));
        $c = self::byMethod(CommandPlan::tabCommands($o));
        self::assertTrue($c['Fetch.enable']['handleAuthRequests']);
        self::assertNull(CommandPlan::credentials(new RenderOptions(extra: ['proxy' => 'http://proxy.local:3128'])));
    }

    public function testUserAgentPrecedence(): void
    {
        $browser = 'Mozilla/5.0 Chrome/151.0.0.0';
        $plain = new Request('https://a.test/');
        self::assertSame($browser, CommandPlan::userAgent(new RenderOptions(), $plain, $browser));
        self::assertSame($browser, CommandPlan::userAgent(new RenderOptions(extra: ['userAgent' => Options::DEFAULT_USER_AGENT]), $plain, $browser), 'the core default UA is replaced by the real one');
        self::assertSame('Custom/1', CommandPlan::userAgent(new RenderOptions(extra: ['userAgent' => 'Custom/1']), $plain, $browser));
        self::assertSame('Rot/1', CommandPlan::userAgent(new RenderOptions(extra: ['userAgent' => 'Custom/1', 'userAgents' => ['Rot/1']]), $plain, $browser));
        self::assertSame('Req/1', CommandPlan::userAgent(new RenderOptions(extra: ['userAgents' => ['Rot/1']]), new Request('https://a.test/', headers: ['User-Agent' => 'Req/1']), $browser));
    }

    public function testHeadersAndCookies(): void
    {
        $o = new RenderOptions(extra: ['headers' => ['X-A' => '1', 'User-Agent' => 'no', 'Accept-Language' => 'en'], 'cookies' => ['sid' => 'abc']]);
        $request = new Request('https://shop.test/p?q=1', headers: ['accept-language' => 'pt', 'Cookie' => 'a=1; b=2']);
        self::assertSame(['X-A' => '1', 'accept-language' => 'pt'], CommandPlan::headers($o, $request));
        $cookies = CommandPlan::cookies($o, $request);
        self::assertSame(['sid', 'a', 'b'], array_column($cookies, 'name'));
        self::assertSame('https://shop.test/', $cookies[0]['url']);
        self::assertSame([], CommandPlan::cookies($o, new Request('data:text/html,hi')));
        $empty = self::byMethod(CommandPlan::requestCommands(new RenderOptions(), new Request('https://a.test/'), null));
        self::assertInstanceOf(\stdClass::class, $empty['Network.setExtraHTTPHeaders']['headers'], 'empty headers encode as a JSON object');
    }

    public function testInitScripts(): void
    {
        self::assertSame([Scripts::mutationClock()], CommandPlan::initScripts(new RenderOptions()));
        self::assertSame([], CommandPlan::initScripts(new RenderOptions(waitFor: 'css:main')));
        $scripts = CommandPlan::initScripts(new RenderOptions(stealth: true, flattenShadowDom: true, initScripts: ['window.x = 1'], locale: 'fr-FR', extra: ['settle' => false]));
        self::assertCount(3, $scripts);
        self::assertStringContainsString('webdriver', $scripts[0]);
        self::assertStringContainsString('["fr-FR","fr"]', $scripts[0]);
        self::assertStringContainsString("mode: 'open'", $scripts[1]);
        self::assertSame('window.x = 1', $scripts[2]);
    }

    public function testKeyIsStable(): void
    {
        $a = CommandPlan::key(CommandPlan::tabCommands(new RenderOptions()), []);
        self::assertSame($a, CommandPlan::key(CommandPlan::tabCommands(new RenderOptions()), []));
        self::assertNotSame($a, CommandPlan::key(CommandPlan::tabCommands(new RenderOptions(viewport: [800, 600])), []));
    }
}
