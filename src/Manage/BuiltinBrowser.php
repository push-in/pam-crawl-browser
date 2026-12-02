<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Manage;

use Pam\Crawl\Cli\Paths;

/**
 * crwl's builtin browser: one persistent Chrome with a fixed profile directory and
 * debugging port, shared by many crawls (`crawl ... --cdp builtin`). Its PID, port
 * and websocket URL live in a state file; `stop` signals only that saved PID.
 */
final class BuiltinBrowser
{
    public function __construct(
        private readonly string $dir = '',
        private readonly ?string $chromePath = null,
    ) {
    }

    public function dir(): string
    {
        return $this->dir !== '' ? $this->dir : Paths::builtinDir();
    }

    public function stateFile(): string
    {
        return $this->dir().'/state.json';
    }

    public function userDataDir(): string
    {
        return $this->dir().'/user-data';
    }

    /** @return array{pid: int, port: int, ws_url: string, http_url: string, user_data_dir: string, headless: bool, browser_type: string, executable: string, started_at: int}|null */
    public function state(): ?array
    {
        $raw = @file_get_contents($this->stateFile());
        $s = $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($s) || !is_int($s['pid'] ?? null) || !is_int($s['port'] ?? null) || !is_string($s['ws_url'] ?? null) || !is_string($s['user_data_dir'] ?? null)) {
            return null;
        }
        return [
            'pid' => $s['pid'],
            'port' => $s['port'],
            'ws_url' => $s['ws_url'],
            'http_url' => is_string($s['http_url'] ?? null) ? $s['http_url'] : 'http://127.0.0.1:'.$s['port'],
            'user_data_dir' => $s['user_data_dir'],
            'headless' => (bool) ($s['headless'] ?? true),
            'browser_type' => is_string($s['browser_type'] ?? null) ? $s['browser_type'] : 'chromium',
            'executable' => is_string($s['executable'] ?? null) ? $s['executable'] : '',
            'started_at' => is_int($s['started_at'] ?? null) ? $s['started_at'] : 0,
        ];
    }

    public function process(): ?ChromeProcess
    {
        $s = $this->state();
        return $s === null ? null : ChromeProcess::attach($s['pid'], $s['port'], $s['ws_url'], $s['user_data_dir'], $s['headless'], $s['executable']);
    }

    /**
     * Running state, or null (a stale state file is removed).
     * @return array{pid: int, port: int, ws_url: string, http_url: string, user_data_dir: string, headless: bool, browser_type: string, executable: string, started_at: int}|null
     */
    public function status(): ?array
    {
        $process = $this->process();
        if ($process === null) {
            return null;
        }
        if (!$process->running()) {
            @unlink($this->stateFile());
            return null;
        }
        return $this->state();
    }

    /**
     * @return array{pid: int, port: int, ws_url: string, http_url: string, user_data_dir: string, headless: bool, browser_type: string, executable: string, started_at: int}
     */
    public function start(int $port = 9222, bool $headless = true): array
    {
        if (($running = $this->status()) !== null) {
            throw new \RuntimeException('The builtin browser is already running at '.$running['ws_url'].' (use `crawl browser restart`).');
        }
        if (!is_dir($this->dir()) && !@mkdir($this->dir(), 0700, true) && !is_dir($this->dir())) {
            throw new \RuntimeException('Cannot create '.$this->dir());
        }
        $p = ChromeProcess::launch($this->userDataDir(), $port, $headless, detached: true, chromePath: $this->chromePath);
        $state = [
            'pid' => $p->pid,
            'port' => $p->port,
            'ws_url' => $p->wsUrl,
            'http_url' => $p->httpUrl(),
            'user_data_dir' => $p->userDataDir,
            'headless' => $headless,
            'browser_type' => 'chromium',
            'executable' => $p->executable,
            'started_at' => time(),
        ];
        $tmp = $this->stateFile().'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        @chmod($tmp, 0600);
        rename($tmp, $this->stateFile());
        return $state;
    }

    /** Stops the saved PID (only if it still is our Chrome); false when nothing was running. */
    public function stop(): bool
    {
        $process = $this->process();
        if ($process === null) {
            return false;
        }
        $was = $process->running();
        if ($was && !$process->stop()) {
            throw new \RuntimeException("The builtin browser (PID {$process->pid}) did not stop.");
        }
        @unlink($this->stateFile());
        @unlink($process->userDataDir.'/DevToolsActivePort');
        return $was;
    }
}
