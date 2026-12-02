<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Integration;

use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Browser\Manage\BuiltinBrowser;
use Pam\Crawl\Browser\Manage\ChromeProcess;
use Pam\Crawl\Browser\Manage\Cli;
use Pam\Crawl\Browser\Manage\Profiles;
use Pam\Crawl\Cli\CrawlCommand;
use Pam\Crawl\Cli\Output;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Builtin browser, standalone CDP browser and profiles against real Chrome, always
 * headless (no window ever opens), on free high ports and temporary data dirs.
 */
#[Group('browser')]
final class ManageIntegrationTest extends TestCase
{
    private static ?FixtureServer $server = null;
    private string $dir;
    /** @var array<string, string|false> */
    private array $env = [];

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
        $this->dir = sys_get_temp_dir().'/pam-crawl-manage-it-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        foreach (['XDG_DATA_HOME', 'CRAWL_CONFIG_FILE'] as $name) {
            $this->env[$name] = getenv($name);
        }
        putenv('XDG_DATA_HOME='.$this->dir.'/data');
        putenv('CRAWL_CONFIG_FILE='.$this->dir.'/none.json');
    }

    protected function tearDown(): void
    {
        (new BuiltinBrowser())->stop(); // only ever the PID this test started (state file in the temp data dir)
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        Profiles::remove($this->dir);
    }

    private static function url(string $path): string
    {
        return (self::$server ?? throw new \LogicException())->url($path);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public function testBuiltinBrowserLifecycleAndCrawl(): void
    {
        $port = self::freePort();
        [$code, $out] = self::cli('browser', ['start', '--port', (string) $port]);
        self::assertSame(0, $code, $out);
        $builtin = new BuiltinBrowser();
        $state = $builtin->status();
        self::assertNotNull($state);
        self::assertSame($port, $state['port']);
        self::assertStringStartsWith('ws://127.0.0.1:'.$port.'/devtools/browser/', $state['ws_url']);
        self::assertTrue($state['headless']);
        self::assertTrue(ChromeProcess::alive($state['pid']));
        self::assertSame(1, self::cli('browser', ['start', '--port', (string) $port])[0], 'a second start is refused');

        [$code, $out] = self::cli('browser', ['view', '--url', self::url('static.html')]);
        self::assertSame(0, $code);
        self::assertStringContainsString('static.html', $out);
        self::assertStringContainsString($state['ws_url'], $out);

        $page = self::crawl([self::url('profile-show.html'), '--cdp', 'builtin', '-o', 'md']);
        self::assertStringContainsString('Account page', $page);

        [$code] = self::cli('browser', ['restart']);
        self::assertSame(0, $code);
        $restarted = $builtin->status();
        self::assertNotNull($restarted);
        self::assertNotSame($state['pid'], $restarted['pid']);
        self::assertSame($port, $restarted['port']);
        self::assertFalse(ChromeProcess::alive($state['pid']));

        [$code, $out] = self::cli('browser', ['stop']);
        self::assertSame(0, $code);
        self::assertStringContainsString('stopped', $out);
        self::assertNull($builtin->status());
        self::assertFalse(ChromeProcess::alive($restarted['pid']));
        self::assertFalse(ChromeProcess::portInUse($port));
    }

    public function testStandaloneCdpBrowserStopsOnQ(): void
    {
        $port = self::freePort();
        [$code, $out] = self::cli('cdp', ['--headless', '--port', (string) $port], "q\n");
        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('#CDP URL: +ws://127\.0\.0\.1:'.$port.'/devtools/browser/#', $out);
        self::assertStringContainsString('Browser stopped.', $out);
        self::assertFalse(ChromeProcess::portInUse($port));
    }

    public function testProfileCreateUseShrinkDelete(): void
    {
        [$code, $out] = self::cli('profiles', ['create', 'acct', '--headless', '--url', self::url('profile-login.html')], self::delayedLine());
        self::assertSame(0, $code, $out);
        self::assertStringContainsString("Profile 'acct' saved (1 cookies)", $out);
        $dir = (new Profiles())->find('acct');
        self::assertNotNull($dir);
        self::assertFalse(Profiles::inUse($dir), 'Chrome released the profile');
        $state = json_decode((string) file_get_contents($dir.'/storage_state.json'), true);
        self::assertIsArray($state);
        self::assertContains('profile-cookie-42', array_column(is_array($state['cookies'] ?? null) ? $state['cookies'] : [], 'value'));

        self::assertStringContainsString('profile-cookie-42', self::crawl([self::url('profile-show.html'), '--profile', 'acct', '-o', 'md']));
        self::assertSame(0, self::cli('shrink', ['acct', '--level', 'minimal'])[0]);
        self::assertStringContainsString('profile-cookie-42', self::crawl([self::url('profile-show.html'), '-p', 'acct', '-o', 'md']), 'login survives shrink');

        [, $out] = self::cli('profiles', ['list']);
        self::assertStringContainsString('acct', $out);
        self::assertSame(0, self::cli('profiles', ['delete', 'acct', '--force'])[0]);
        self::assertNull((new Profiles())->find('acct'));
    }

    /** stdin that sends "q" a moment after the page had time to run its script */
    private static function delayedLine(): string
    {
        return "\0delay\n";
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private static function cli(string $command, array $args, string $stdin = ''): array
    {
        if ($stdin === "\0delay\n") {
            // a pipe that delivers the line after 1.5 s, like a user pressing Enter
            $proc = proc_open([PHP_BINARY, '-r', 'usleep(1500000); echo "q\n";'], [1 => ['pipe', 'w']], $pipes);
            self::assertIsResource($proc);
            $in = $pipes[1];
        } else {
            $in = fopen('php://memory', 'w+');
            self::assertIsResource($in);
            fwrite($in, $stdin);
            rewind($in);
        }
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Cli($in, $out, $err))->dispatch($command, $args);
        if (isset($proc)) {
            fclose($in);
            proc_close($proc);
        }
        rewind($out);
        rewind($err);
        return [$code, stream_get_contents($out).stream_get_contents($err), ''];
    }

    /** @param list<string> $args */
    private static function crawl(array $args): string
    {
        $file = tempnam(sys_get_temp_dir(), 'pam-crawl-out');
        self::assertIsString($file);
        try {
            $code = CrawlCommand::fromArgs($args)->run(Output::toFile($file, false));
            $text = (string) file_get_contents($file);
            self::assertSame(0, $code, $text);
            return $text;
        } finally {
            @unlink($file);
        }
    }
}
