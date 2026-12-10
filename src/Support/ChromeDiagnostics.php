<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Support;

/**
 * Why Chrome did not start: how it ended, the end of what it wrote to stderr, and what to do
 * when its sandbox could not start (the usual cause on a non-root Linux host).
 *
 * @internal
 */
final class ChromeDiagnostics
{
    /** At most this many bytes of stderr in a message... */
    public const TAIL_BYTES = 2048;

    /** ...and at most this many lines. */
    public const TAIL_LINES = 20;

    public const SANDBOX_HINT = 'Chrome\'s sandbox could not start: on Linux without root it needs unprivileged user '
        .'namespaces (Ubuntu 23.10+ restricts them with AppArmor) or the SUID chrome-sandbox helper. See "Chrome on '
        .'Linux" in the README of pushinbr/pam-crawl-browser.';

    /** Signals whose numbers are the same on Linux and macOS. */
    private const SIGNALS = [
        1 => 'SIGHUP', 2 => 'SIGINT', 3 => 'SIGQUIT', 4 => 'SIGILL', 5 => 'SIGTRAP', 6 => 'SIGABRT',
        8 => 'SIGFPE', 9 => 'SIGKILL', 11 => 'SIGSEGV', 13 => 'SIGPIPE', 14 => 'SIGALRM', 15 => 'SIGTERM',
    ];

    /** @param array{signaled: bool, termsig: int, exitcode: int} $status from proc_get_status() */
    public static function describeExit(array $status): string
    {
        if ($status['signaled']) {
            $name = self::SIGNALS[$status['termsig']] ?? null;

            return $name === null
                ? sprintf('terminated by signal %d', $status['termsig'])
                : sprintf('terminated by signal %d (%s)', $status['termsig'], $name);
        }

        return sprintf('exit code %d', $status['exitcode']);
    }

    public static function isSandboxFailure(string $text): bool
    {
        return str_contains($text, 'setuid_sandbox_host') || str_contains($text, 'No usable sandbox');
    }

    /** The last lines of $output within TAIL_BYTES, whole, without terminal control characters. */
    public static function tail(string $output): string
    {
        $output = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $output);
        $output = (string) preg_replace('/\x1B\[[0-?]*[ -\/]*[@-~]|\x1B\][^\x07\x1B]*(?:\x07|\x1B\\\\)?|\x1B./s', '', $output);
        $output = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $output);
        $output = preg_match('//u', $output) === 1
            ? (string) preg_replace('/[\x{80}-\x{9F}]/u', '', $output)
            : (string) preg_replace('/[^\x0A\x20-\x7E]/', '?', $output);
        $output = rtrim($output, "\n");
        if (strlen($output) > self::TAIL_BYTES) {
            $output = substr($output, -self::TAIL_BYTES);
            $output = ltrim($output, "\x80..\xBF");
            $newline = strpos($output, "\n");
            if ($newline !== false) {
                $output = substr($output, $newline + 1);
            }
        }

        return $output === '' ? '' : implode("\n", array_slice(explode("\n", $output), -self::TAIL_LINES));
    }

    /**
     * Chrome logs ERROR lines to stderr by default, and a page can provoke them in a loop;
     * the stderr file lives as long as the browser. --log-level=3 keeps the fatal ones, unless
     * the caller chose the logging itself.
     *
     * @param list<string> $arguments
     */
    public static function wantsDefaultLogLevel(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            $switch = strtolower(ltrim($argument, '-/'));
            if (str_starts_with($switch, 'log-level') || str_starts_with($switch, 'enable-logging')) {
                return false;
            }
        }

        return true;
    }
}
