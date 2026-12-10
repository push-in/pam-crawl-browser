<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Browser\Exception\EngineUnavailable;
use Pam\Crawl\Browser\Manage\ChromeProcess;
use Pam\Crawl\Browser\Support\ChromeDiagnostics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

/**
 * A Chrome that dies before CDP says why: fake browsers (shell scripts) print what a real
 * one prints when its sandbox cannot start, and die the same way (SIGABRT).
 */
#[RequiresOperatingSystemFamily('Linux')]
final class ChromeStartupDiagnosticsTest extends TestCase
{
    private const SANDBOX_FATAL = '[2041:2041:1208/211530.215:FATAL:sandbox/linux/suid/client/setuid_sandbox_host.cc:163] '
        .'The SUID sandbox helper binary was found, but is not configured correctly. Rather than run without '
        .'sandboxing I\'m aborting now. You need to make sure that /opt/chrome/chrome-sandbox is owned by root '
        .'and has mode 4755.';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/pam-crawl-fake-chrome-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));
    }

    public function testAManagedChromeWhoseSandboxAbortsSaysWhyAndWhereToRead(): void
    {
        $chrome = $this->fake(sprintf('echo %s >&2; kill -ABRT $$', escapeshellarg(self::SANDBOX_FATAL)));

        $message = $this->managedLaunchFailure($chrome);

        self::assertStringStartsWith('Chrome exited during startup: terminated by signal 6 (SIGABRT).', $message);
        self::assertStringNotContainsString('exit code -1', $message);
        self::assertStringContainsString("Its stderr ended with:\n".self::SANDBOX_FATAL, $message);
        self::assertStringEndsWith("\n".ChromeDiagnostics::SANDBOX_HINT, $message);
        self::assertStringContainsString('"Chrome on Linux" in the README', $message);
        self::assertStringNotContainsString('profile already open', $message);
    }

    public function testAManagedChromeThatExitsSilentlyStillAsksAboutTheProfile(): void
    {
        $message = $this->managedLaunchFailure($this->fake('exit 21'));

        self::assertSame('Chrome exited during startup: exit code 21. Is the profile already open in another Chrome?', $message);
    }

    public function testAManagedChromeGetsOnlyFatalLogsUnlessTheCallerChoseOtherwise(): void
    {
        $profile = $this->directory.'/profile';
        self::assertContains('--log-level=3', ChromeProcess::arguments($profile, 0, true));
        foreach (['--log-level=0', '--enable-logging=stderr'] as $switch) {
            $arguments = ChromeProcess::arguments($profile, 0, true, [$switch]);
            self::assertNotContains('--log-level=3', $arguments);
            self::assertContains($switch, $arguments);
        }
    }

    public function testTheCrawlerEngineAddsTheSandboxHintToPamBrowsersReport(): void
    {
        $chrome = $this->fake(sprintf('echo %s >&2; kill -ABRT $$', escapeshellarg(self::SANDBOX_FATAL)));

        try {
            new ChromeEngine(new BrowserConfig(chromePath: $chrome, launchTimeout: 5.0, userDataDir: $this->directory.'/engine'));
            self::fail('The fake Chrome started.');
        } catch (EngineUnavailable $exception) {
            $message = $exception->getMessage();
        }

        self::assertStringStartsWith('Chrome failed to start: Chrome/Chromium exited before exposing CDP: terminated by signal 6 (SIGABRT).', $message);
        self::assertStringContainsString('setuid_sandbox_host.cc', $message);
        self::assertStringEndsWith("\n".ChromeDiagnostics::SANDBOX_HINT, $message);
        self::assertSame(1, substr_count($message, "Chrome's sandbox could not start"), 'one hint, this package\'s');
        self::assertStringNotContainsString('LaunchOptions', $message);
    }

    public function testAManagedChromeThatSaysWhyIsNotAskedAboutTheProfile(): void
    {
        $message = $this->managedLaunchFailure($this->fake('echo "Received signal 11 SEGV_MAPERR" >&2; exit 21'));

        self::assertSame("Chrome exited during startup: exit code 21. Its stderr ended with:\nReceived signal 11 SEGV_MAPERR", $message);
    }

    public function testAHangingChromeWithoutAUsableSandboxGetsTheHintAtTheTimeout(): void
    {
        try {
            ChromeProcess::launch($this->directory.'/managed', 0, true, chromePath: $this->fake('echo "No usable sandbox! Update your kernel" >&2; exec sleep 30'), timeout: 1.0)->stop();
            self::fail('The fake Chrome started.');
        } catch (EngineUnavailable $exception) {
            $message = $exception->getMessage();
        }

        self::assertSame(
            "Chrome did not open its DevTools endpoint in time. Its stderr ended with:\nNo usable sandbox! Update your kernel\n".ChromeDiagnostics::SANDBOX_HINT,
            $message,
        );
    }

    public function testOnlyTheEndOfALongStderrIsReadAndItStartsOnAWholeLine(): void
    {
        // 1 MiB of noise before the FATAL line: the report reads the last 64 KiB, from a line start
        $chrome = $this->fake(sprintf(
            'i=0; while [ $i -lt 10240 ]; do printf "%%0100d\n" $i; i=$((i+1)); done >&2; echo %s >&2; kill -ABRT $$',
            escapeshellarg(self::SANDBOX_FATAL),
        ));

        $message = $this->managedLaunchFailure($chrome);

        self::assertStringContainsString("\n".self::SANDBOX_FATAL."\n".ChromeDiagnostics::SANDBOX_HINT, $message);
        $tail = explode("\n", substr($message, strpos($message, "Its stderr ended with:\n") + 23));
        foreach (array_slice($tail, 0, -2) as $line) {
            self::assertMatchesRegularExpression('/^\d{100}$/', $line, 'every noise line is whole');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function tails(): iterable
    {
        yield 'colours and a carriage return' => ["\033[31mred\033[0m\r\nnext", "red\nnext"];
        yield 'last lines only' => [implode("\n", range(1, 50))."\n", implode("\n", range(31, 50))];
        yield 'not UTF-8' => ["caf\xE9", 'caf?'];
        yield 'bare control characters' => ["bell\x07 back\x08space\x00 nul\x1B", 'bell backspace nul'];
        yield 'C1 controls in UTF-8 (only the control goes)' => ["a\u{9B}31mb\u{85}c", 'a31mbc'];
    }

    #[DataProvider('tails')]
    public function testTheTailIsShortAndPrintable(string $output, string $expected): void
    {
        self::assertSame($expected, ChromeDiagnostics::tail($output));
    }

    public function testTheTailKeepsWholeLinesWithin2KiB(): void
    {
        $tail = ChromeDiagnostics::tail(str_repeat(str_repeat('x', 199)."\n", 50));

        self::assertLessThanOrEqual(ChromeDiagnostics::TAIL_BYTES, strlen($tail));
        self::assertSame([199], array_unique(array_map('strlen', explode("\n", $tail))));
    }

    private function managedLaunchFailure(string $chrome): string
    {
        try {
            ChromeProcess::launch($this->directory.'/managed', 0, true, chromePath: $chrome, timeout: 5.0)->stop();
            self::fail('The fake Chrome started.');
        } catch (EngineUnavailable $exception) {
            return $exception->getMessage();
        }
    }

    private function fake(string $body): string
    {
        $path = $this->directory.'/chrome-'.bin2hex(random_bytes(4));
        self::assertNotFalse(file_put_contents($path, "#!/bin/sh\n".$body."\n"));
        chmod($path, 0700);

        return $path;
    }
}
