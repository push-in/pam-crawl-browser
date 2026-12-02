<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Crawl\Browser\Manage\BuiltinBrowser;
use Pam\Crawl\Browser\Manage\ChromeProcess;
use Pam\Crawl\Browser\Manage\Cli;
use Pam\Crawl\Browser\Manage\Profiles;
use PHPUnit\Framework\TestCase;

/** Profile listing, deletion and crawl4ai shrink levels on fake profile trees; CLI dispatch without a browser. */
final class ManageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pam-crawl-manage-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/profiles', 0700, true);
    }

    protected function tearDown(): void
    {
        Profiles::remove($this->dir);
    }

    private function fakeProfile(string $name): string
    {
        $p = $this->dir.'/profiles/'.$name;
        foreach (['Default/Cache/Cache_Data', 'Default/Code Cache/js', 'Default/Network', 'Default/Local Storage/leveldb', 'Default/IndexedDB', 'Default/Session Storage', 'Default/GPUCache'] as $d) {
            mkdir($p.'/'.$d, 0700, true);
        }
        $files = [
            'Local State' => '{}', 'Default/Preferences' => '{}', 'Default/Secure Preferences' => '{}', 'Default/History' => str_repeat('h', 100),
            'Default/History-journal' => '', 'Default/Login Data' => 'l', 'Default/Network/Cookies' => 'c', 'Default/Cache/Cache_Data/data_0' => str_repeat('x', 5000),
            'Default/Code Cache/js/index' => str_repeat('y', 300), 'Default/Local Storage/leveldb/000003.log' => 'ls', 'Default/Favicons' => 'f',
            'Default/storage_state.json' => '{"cookies":[]}', 'Default/Visited Links' => 'v',
        ];
        foreach ($files as $file => $content) {
            file_put_contents($p.'/'.$file, $content);
        }
        return $p;
    }

    /** @return list<string> */
    private static function entries(string $dir): array
    {
        $names = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        sort($names);
        return $names;
    }

    public function testShrinkLevelsFollowCrawl4ai(): void
    {
        $profiles = new Profiles($this->dir.'/profiles');
        $p = $this->fakeProfile('a');
        $dry = $profiles->shrink('a', 'aggressive', dryRun: true);
        self::assertContains('Cache', $dry['removed']);
        self::assertContains('History', $dry['removed']);
        self::assertSame(['IndexedDB', 'Local Storage', 'Network', 'Preferences', 'storage_state.json'], $dry['kept']);
        self::assertNull($dry['size_after']);
        self::assertGreaterThan(5000, $dry['bytes_freed']);
        self::assertFileExists($p.'/Default/Cache/Cache_Data/data_0', 'dry run deletes nothing');

        $light = $profiles->shrink('a', 'light');
        self::assertSame(['Cache', 'Code Cache', 'Favicons', 'GPUCache'], $light['removed']);
        self::assertFileExists($p.'/Default/History');
        self::assertFileExists($p.'/Default/History-journal');
        self::assertDirectoryDoesNotExist($p.'/Default/Cache');

        $medium = $profiles->shrink('a', 'medium');
        self::assertSame(['History', 'History-journal', 'Visited Links'], $medium['removed']);
        self::assertContains('Login Data', $medium['kept']);

        $minimal = $profiles->shrink($p, 'minimal');
        self::assertSame(['IndexedDB', 'Login Data', 'Preferences', 'Secure Preferences', 'Session Storage'], $minimal['removed']);
        self::assertSame(['Local Storage', 'Network', 'storage_state.json'], self::entries($p.'/Default'));
        self::assertFileExists($p.'/Default/Network/Cookies');
        self::assertFileExists($p.'/Local State');
        self::assertLessThan($minimal['size_before'], (int) $minimal['size_after']);
    }

    public function testShrinkRefusesOpenProfilesAndBadLevels(): void
    {
        $profiles = new Profiles($this->dir.'/profiles');
        $p = $this->fakeProfile('open');
        symlink('host-123', $p.'/SingletonLock');
        try {
            $profiles->shrink('open');
            self::fail('an open profile was shrunk');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('open in a browser', $e->getMessage());
        }
        self::assertSame([], $profiles->shrink('open', 'light', dryRun: true)['errors']);
        $this->expectException(\InvalidArgumentException::class);
        $profiles->shrink('open', 'extreme');
    }

    public function testListAndDelete(): void
    {
        $profiles = new Profiles($this->dir.'/profiles');
        $this->fakeProfile('one');
        $this->fakeProfile('two');
        mkdir($this->dir.'/profiles/not-a-profile');
        $outside = $this->dir.'/outside';
        mkdir($outside);
        symlink($outside, $this->dir.'/profiles/two/Default/link');
        touch($this->dir.'/profiles/one', time() - 100);
        $rows = $profiles->list();
        self::assertSame(['two', 'one'], array_column($rows, 'name'));
        self::assertGreaterThan(5000, $rows[0]['size']);
        $profiles->delete('two');
        self::assertDirectoryDoesNotExist($this->dir.'/profiles/two');
        self::assertDirectoryExists($outside, 'symlinks are never followed');
        try {
            $profiles->delete('../outside');
            self::fail('path traversal accepted');
        } catch (\InvalidArgumentException) {
        }
        try {
            $profiles->delete('not-a-profile');
            self::fail('a non-profile directory was deleted');
        } catch (\InvalidArgumentException) {
        }
        self::assertDirectoryExists($this->dir.'/profiles/not-a-profile');
    }

    public function testCliProfilesShrinkAndStatusWithoutBrowser(): void
    {
        $this->fakeProfile('cli');
        [$code, $out] = $this->cli('profiles', ['list']);
        self::assertSame(0, $code);
        self::assertStringContainsString('cli', $out);
        [$code, $out] = $this->cli('shrink', ['cli', '--level', 'medium', '--dry-run']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Would remove', $out);
        [$code, $out] = $this->cli('shrink', ['cli', '--json']);
        self::assertSame(0, $code);
        self::assertIsArray(json_decode($out, true));
        self::assertSame(2, $this->cli('shrink', ['cli', '--level', 'nope'])[0]);
        [$code, $out] = $this->cli('profiles', ['delete', 'cli'], "n\n");
        self::assertSame(1, $code);
        self::assertStringContainsString('Cancelled', $out);
        self::assertSame(0, $this->cli('profiles', ['delete', 'cli'], "y\n")[0]);
        self::assertSame(1, $this->cli('profiles', ['delete', 'cli', '-f'])[0]);
        [$code, $out] = $this->cli('browser', ['status', '--json']);
        self::assertSame(0, $code);
        self::assertSame(['running' => false], json_decode($out, true));
        self::assertSame(0, $this->cli('browser', ['stop'])[0]);
        self::assertSame(1, $this->cli('browser', ['view'])[0]);
        self::assertSame(2, $this->cli('browser', ['dance'])[0]);
    }

    public function testStaleStateIsIgnoredAndNeverSignalled(): void
    {
        $builtin = new BuiltinBrowser($this->dir.'/builtin');
        mkdir($this->dir.'/builtin');
        // our own PID: alive, but not Chrome on this profile, so it must not be treated (or stopped) as the browser
        file_put_contents($builtin->stateFile(), json_encode(['pid' => getmypid(), 'port' => 1, 'ws_url' => 'ws://127.0.0.1:1/x', 'user_data_dir' => $this->dir.'/builtin/user-data']));
        self::assertNull($builtin->status());
        self::assertFileDoesNotExist($builtin->stateFile());
        file_put_contents($builtin->stateFile(), json_encode(['pid' => getmypid(), 'port' => 1, 'ws_url' => 'ws://127.0.0.1:1/x', 'user_data_dir' => $this->dir.'/builtin/user-data']));
        self::assertFalse($builtin->stop());
        self::assertTrue(ChromeProcess::alive((int) getmypid()));
    }

    public function testChromeArguments(): void
    {
        $args = ChromeProcess::arguments('/p', 9333, true, ['--lang=pt-BR', '--headless=new']);
        self::assertContains('--remote-debugging-port=9333', $args);
        self::assertContains('--remote-debugging-address=127.0.0.1', $args);
        self::assertContains('--user-data-dir=/p', $args);
        self::assertContains('--lang=pt-BR', $args);
        self::assertSame(1, count(array_keys($args, '--headless=new', true)));
        self::assertNotContains('--headless=new', ChromeProcess::arguments('/p', 0, false));
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function cli(string $command, array $args, string $stdin = ''): array
    {
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, $stdin);
        rewind($in);
        $code = (new Cli($in, $out, $err, new BuiltinBrowser($this->dir.'/builtin'), new Profiles($this->dir.'/profiles')))->dispatch($command, $args);
        rewind($out);
        rewind($err);
        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }
}
