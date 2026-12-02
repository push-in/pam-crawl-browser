<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Browser\Cdp\Client;
use Pam\Crawl\Browser\Cdp\NativeStreamConnector;
use Pam\Crawl\Browser\Engine\RemoteEngine;
use Pam\Crawl\Render\RenderOptions;
use PHPUnit\Framework\TestCase;

final class SecureCdpTest extends TestCase
{
    public function testPlainWebSocketsUseAPlainConnector(): void
    {
        [$url, $connector] = Client::route('ws://127.0.0.1:9222/devtools/browser/abc');
        self::assertSame('ws://127.0.0.1:9222/devtools/browser/abc', $url);
        self::assertNull($connector->tls);
        self::assertSame('tcp://127.0.0.1:9222', $connector->address('tcp://127.0.0.1:9222'));
    }

    public function testSecureWebSocketsDefaultTo443OverVerifiedTls(): void
    {
        [$url, $connector] = Client::route('wss://cdp.example.com/devtools/browser/abc?token=SeCrEt');
        self::assertSame('ws://cdp.example.com:443/devtools/browser/abc?token=SeCrEt', $url);
        self::assertNotNull($connector->tls);
        self::assertTrue($connector->tls['verify_peer']);
        self::assertTrue($connector->tls['verify_peer_name']);
        self::assertFalse($connector->tls['allow_self_signed']);
        self::assertTrue($connector->tls['SNI_enabled']);
        self::assertSame('cdp.example.com', $connector->tls['peer_name']);
        self::assertArrayNotHasKey('cafile', $connector->tls);
        self::assertSame('tls://cdp.example.com:443', $connector->address('tcp://cdp.example.com:443'));

        [$url, $connector] = Client::route('WSS://[::1]:9443/devtools/page/1', '/etc/ca.pem');
        self::assertSame('ws://[::1]:9443/devtools/page/1', $url);
        self::assertSame('::1', $connector->tls['peer_name'] ?? null);
        self::assertSame('/etc/ca.pem', $connector->tls['cafile'] ?? null);
    }

    public function testTlsOptions(): void
    {
        $o = NativeStreamConnector::tlsOptions('browser.internal', '/ca.pem');
        self::assertSame('browser.internal', $o['peer_name']);
        self::assertSame('/ca.pem', $o['cafile']);
        self::assertSame(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, $o['crypto_method']);
        self::assertArrayNotHasKey('cafile', NativeStreamConnector::tlsOptions('h', ''));
    }

    public function testDiscoveryOverHttpsSpeaksWss(): void
    {
        self::assertSame('wss://cdp.example.com/devtools/browser/x', RemoteEngine::secure('ws://cdp.example.com:443/devtools/browser/x', 'cdp.example.com', 443));
        self::assertSame('wss://h:8443/devtools/browser/x?t=1', RemoteEngine::secure('ws://h:8443/devtools/browser/x?t=1', 'h', 8443));
        self::assertSame('wss://already/x', RemoteEngine::secure('wss://already/x', 'h', 443));
    }

    public function testRemoteEndpointsKeepTheirCaseAndScheme(): void
    {
        $o = new RenderOptions();
        self::assertSame('wss://cdp.example.com/devtools/browser/x?token=AbC', BrowserRenderer::selectEngine(' wss://cdp.example.com/devtools/browser/x?token=AbC', $o, true));
        self::assertSame('https://cdp.example.com', BrowserRenderer::selectEngine('https://cdp.example.com', $o, true));
    }

    public function testCaFileComesFromRenderOptions(): void
    {
        self::assertSame('/ca.pem', BrowserConfig::fromOptions(new RenderOptions(extra: ['cdpCaFile' => '/ca.pem']))->cdpCaFile);
        self::assertNull(BrowserConfig::fromOptions(new RenderOptions())->cdpCaFile);
    }
}
