<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Integration;

use Pam\Crawl\Browser\Cdp\Client;
use PHPUnit\Framework\TestCase;

/** wss:// CDP over a real local TLS socket (self-signed CA): verified when trusted, refused otherwise. */
final class SecureCdpIntegrationTest extends TestCase
{
    private static string $dir = '';
    /** @var resource|null */
    private static $process = null;
    /** @var array<int, resource> */
    private static array $pipes = [];
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $php = FixtureServer::php();
        if ($php === null || !function_exists('openssl_pkey_new')) {
            return;
        }
        self::$dir = sys_get_temp_dir().'/pam-crawl-wss-'.getmypid();
        @mkdir(self::$dir, 0700, true);
        $cnf = self::$dir.'/openssl.cnf';
        file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n[v3]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = digitalSignature, keyCertSign, keyEncipherment\nsubjectAltName = DNS:localhost\n");
        $config = ['config' => $cnf, 'x509_extensions' => 'v3', 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + $config);
        if ($key === false) {
            return;
        }
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key, $config);
        $cert = $csr instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($csr, null, $key, 1, $config) : false;
        if ($cert === false || !openssl_x509_export($cert, $certPem) || !openssl_pkey_export($key, $keyPem, null, $config)) {
            return;
        }
        file_put_contents(self::$dir.'/ca.pem', $certPem);
        file_put_contents(self::$dir.'/server.pem', $certPem.$keyPem);
        $pipes = [];
        $process = proc_open([$php, dirname(__DIR__).'/support/tls-ws-server.php', self::$dir.'/server.pem'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return;
        }
        self::$process = $process;
        self::$pipes = $pipes;
        stream_set_timeout($pipes[1], 10);
        self::$port = (int) trim((string) fgets($pipes[1]));
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$pipes as $pipe) {
            @fclose($pipe);
        }
        self::$pipes = [];
        if (is_resource(self::$process)) {
            proc_terminate(self::$process); // exactly the server we started
            proc_close(self::$process);
        }
        self::$process = null;
        foreach (glob(self::$dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (self::$dir !== '' && is_dir(self::$dir)) {
            rmdir(self::$dir);
        }
    }

    protected function setUp(): void
    {
        if (self::$port === 0) {
            self::markTestSkipped('php or ext-openssl not available for the TLS server');
        }
    }

    public function testUntrustedCertificateIsRefused(): void
    {
        $this->expectExceptionMessageMatches('/certificate|SSL|TLS|crypto/i');
        Client::connect('wss://localhost:'.self::$port.'/devtools/browser/x', 5.0);
    }

    public function testTrustedCertificateCarriesCdp(): void
    {
        $client = Client::connect('wss://localhost:'.self::$port.'/devtools/browser/x', 5.0, 1024 * 1024, self::$dir.'/ca.pem');
        try {
            $version = $client->call('Browser.getVersion', [], null, 5.0);
            self::assertSame('FakeTLS/1.0', $version['product'] ?? null);
            self::assertSame('Browser.getVersion', $version['method'] ?? null);
        } finally {
            $client->close();
        }
    }

    public function testWrongHostNameIsRefused(): void
    {
        $this->expectExceptionMessageMatches('/certificate|SSL|TLS|crypto|match/i');
        // the certificate names localhost only
        Client::connect('wss://127.0.0.1:'.self::$port.'/devtools/browser/x', 2.0, 1024 * 1024, self::$dir.'/ca.pem');
    }
}
