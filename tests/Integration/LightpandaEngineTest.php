<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Integration;

use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\Engine\LightpandaEngine;
use Pam\Crawl\Browser\Exception\EngineUnavailable;
use PHPUnit\Framework\TestCase;

/**
 * The Lightpanda engine against tests/support/fake-lightpanda.php, which follows the
 * `serve --unix-socket` rules of Lightpanda 1.0.2+ (push-in/pam-team#417): CDP has no
 * authentication there, so it must never be reachable on a TCP port.
 */
final class LightpandaEngineTest extends TestCase
{
    private string $dir = '';
    private string $binary = '';
    private string $log = '';

    protected function setUp(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || !function_exists('posix_geteuid')) {
            self::markTestSkipped('Unix-domain sockets and POSIX ownership only');
        }
        $this->dir = sys_get_temp_dir().'/pam-crawl-lp-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $this->binary = $this->dir.'/lightpanda';
        $this->log = $this->dir.'/calls.log';
        // exec keeps the pid: the engine's pid() is the fake itself
        file_put_contents($this->binary, sprintf(
            "#!/bin/sh\nexec %s %s \"\$@\"\n",
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__).'/support/fake-lightpanda.php'),
        ));
        chmod($this->binary, 0700);
        putenv('FAKE_LIGHTPANDA_LOG='.$this->log);
        putenv('FAKE_LIGHTPANDA_OLD');
    }

    protected function tearDown(): void
    {
        putenv('FAKE_LIGHTPANDA_LOG');
        putenv('FAKE_LIGHTPANDA_OLD');
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testCdpRunsOverAUnixSocketInADirectoryOnlyThisUserCanEnter(): void
    {
        $engine = new LightpandaEngine(new BrowserConfig(lightpandaPath: $this->binary, launchTimeout: 10.0));
        try {
            $socket = $engine->socketPath();
            $directory = dirname($socket);
            self::assertStringStartsWith('pam-crawl-lightpanda-', basename($directory));

            $dirStat = lstat($directory);
            self::assertIsArray($dirStat);
            self::assertSame(0040000, $dirStat['mode'] & 0170000, 'a real directory, not a symlink');
            self::assertSame(0700, $dirStat['mode'] & 0777);
            self::assertSame(posix_geteuid(), $dirStat['uid']);
            $socketStat = lstat($socket);
            self::assertIsArray($socketStat);
            self::assertSame(0140000, $socketStat['mode'] & 0170000, 'the CDP endpoint is a socket file');

            $command = json_decode((string) strtok((string) file_get_contents($this->log), "\n"), true);
            self::assertIsArray($command);
            self::assertSame(['serve', '--unix-socket', $socket], array_slice($command, 0, 3));
            self::assertNotContains('--host', $command);
            self::assertNotContains('--port', $command);

            // two tabs: one WebSocket each, both over the socket
            $first = $engine->openTab();
            $second = $engine->openTab();
            self::assertSame(['T1', 'S1'], [$first->targetId, $first->sessionId]);
            self::assertSame(['T2', 'S2'], [$second->targetId, $second->sessionId]);
            self::assertCount(2, $engine->clients());
            self::assertSame('ws+unix://'.$socket.':/', $first->client->url);
            $calls = (string) file_get_contents($this->log);
            self::assertSame(2, substr_count($calls, "Target.attachToTarget\n"));
            self::assertStringContainsString("Page.enable\n", $calls);

            $engine->closeTab($first);
            self::assertCount(1, $engine->clients());
        } finally {
            $engine->close();
        }
        self::assertDirectoryDoesNotExist($directory, 'close() removes the socket and its directory');
        self::assertSame('', $engine->socketPath());
    }

    public function testTheDirectoryGoesAwayEvenWhenLightpandaWasKilled(): void
    {
        $engine = new LightpandaEngine(new BrowserConfig(lightpandaPath: $this->binary, launchTimeout: 10.0));
        $directory = dirname($engine->socketPath());
        posix_kill($engine->pid(), 9); // SIGKILL: Lightpanda cannot remove its socket
        $deadline = microtime(true) + 5.0;
        while (posix_kill($engine->pid(), 0) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        self::assertFileExists($directory.'/cdp.sock');
        $engine->close();
        self::assertDirectoryDoesNotExist($directory);
    }

    public function testALightpandaWithoutUnixSocketsFailsWithAClearMessageAndLeavesNothing(): void
    {
        putenv('FAKE_LIGHTPANDA_OLD=1');
        $before = self::socketDirectories();
        try {
            new LightpandaEngine(new BrowserConfig(lightpandaPath: $this->binary, launchTimeout: 10.0));
            self::fail('expected EngineUnavailable');
        } catch (EngineUnavailable $e) {
            self::assertStringContainsString('Lightpanda 1.0.2 or newer', $e->getMessage());
        }
        self::assertSame([], array_values(array_diff(self::socketDirectories(), $before)));
    }

    public function testLightpandaArgsCannotPutCdpBackOnAPort(): void
    {
        $before = self::socketDirectories();
        try {
            new LightpandaEngine(new BrowserConfig(lightpandaPath: $this->binary, launchTimeout: 10.0, lightpandaArgs: ['--port', '9222']));
            self::fail('expected EngineUnavailable');
        } catch (EngineUnavailable $e) {
            self::assertStringContainsString('must not set --host or --port', $e->getMessage());
        }
        self::assertSame([], array_values(array_diff(self::socketDirectories(), $before)));
    }

    /** @return list<string> */
    private static function socketDirectories(): array
    {
        return array_merge(
            glob(rtrim(sys_get_temp_dir(), '/').'/pam-crawl-lightpanda-*') ?: [],
            glob('/tmp/pam-crawl-lightpanda-*') ?: [],
        );
    }
}
