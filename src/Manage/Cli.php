<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Manage;

use Pam\Crawl\Browser\Cdp\Client;
use Pam\Crawl\Cli\Args;
use Pam\Crawl\Cli\UsageError;

/**
 * crwl's browser commands, run through the core CLI (`crawl browser|cdp|profiles|shrink`):
 *
 *   crawl browser status|start|stop|view|restart   persistent builtin CDP browser
 *   crawl cdp [--port 9222] [-d DIR] [--headless] [--incognito]
 *   crawl profiles [list] | create NAME | delete NAME [--force]
 *   crawl shrink NAME [--level aggressive] [--dry-run]
 */
final class Cli
{
    /**
     * @param resource $in
     * @param resource $out
     * @param resource $err
     */
    public function __construct(
        private $in = STDIN,
        private $out = STDOUT,
        private $err = STDERR,
        private readonly BuiltinBrowser $builtin = new BuiltinBrowser(),
        private readonly Profiles $profiles = new Profiles(),
    ) {
    }

    /**
     * Entry point the core CLI calls (Pam\Crawl\Cli\Application::BROWSER_CLI).
     *
     * @param list<string> $args
     */
    public static function run(string $command, array $args): int
    {
        return (new self())->dispatch($command, $args);
    }

    /** @param list<string> $args */
    public function dispatch(string $command, array $args): int
    {
        try {
            return match ($command) {
                'browser' => $this->browser($args),
                'cdp' => $this->cdp($args),
                'profiles' => $this->profilesCommand($args),
                'shrink' => $this->shrink($args),
                default => throw new UsageError("unknown command {$command}"),
            };
        } catch (UsageError $e) {
            fwrite($this->err, "crawl {$command}: {$e->getMessage()}\n");
            return 2;
        } catch (\Throwable $e) {
            fwrite($this->err, "crawl {$command}: {$e->getMessage()}\n");
            return 1;
        }
    }

    /** @param list<string> $args */
    private function browser(array $args): int
    {
        $action = $args[0] ?? 'status';
        $a = Args::parse(array_slice($args, 1), [
            'port' => [Args::VALUE, ['-p']],
            'headless' => [Args::FLAG, []],
            'browser-type' => [Args::VALUE, ['-b']],
            'url' => [Args::VALUE, ['-u']],
            'open' => [Args::FLAG, []],
            'json' => [Args::FLAG, []],
        ]);
        $type = $a->string('browser-type');
        if ($type !== null && !in_array($type, ['chromium', 'chrome'], true)) {
            throw new UsageError('--browser-type must be chromium (the builtin browser is Chrome/Chromium)');
        }
        switch ($action) {
            case 'status':
                $s = $this->builtin->status();
                if ($a->has('json')) {
                    $this->line(json_encode(['running' => $s !== null] + ($s ?? []), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                    return 0;
                }
                if ($s === null) {
                    $this->line("Builtin browser is not running.\nStart it with `crawl browser start`.");
                    return 0;
                }
                $this->describe('Builtin browser is running', $s);
                return 0;
            case 'start':
                $s = $this->builtin->start((int) ($a->int('port') ?? 9222), $a->get('headless') === null || $a->has('headless'));
                $this->describe('Builtin browser started', $s);
                $this->line("Use it with: crawl <url> --cdp builtin   (or -b browser_mode=builtin)");
                return 0;
            case 'stop':
                $this->line($this->builtin->stop() ? 'Builtin browser stopped.' : 'No builtin browser is running.');
                return 0;
            case 'restart':
                $previous = $this->builtin->state();
                $this->builtin->stop();
                $port = $a->int('port') ?? $previous['port'] ?? 9222;
                $headless = $a->get('headless') !== null ? $a->has('headless') : ($previous['headless'] ?? true);
                $this->describe('Builtin browser restarted', $this->builtin->start($port, $headless));
                return 0;
            case 'view':
                return $this->view($a);
            default:
                throw new UsageError('browser needs status, start, stop, view or restart');
        }
    }

    private function view(Args $a): int
    {
        $s = $this->builtin->status();
        if ($s === null) {
            $this->line("No builtin browser is running.\nStart it with `crawl browser start`.");
            return 1;
        }
        $url = $a->string('url');
        if ($url !== null) {
            $client = Client::connect($s['ws_url'], 5.0);
            try {
                $client->call('Target.createTarget', ['url' => $url], null, 10.0);
            } finally {
                $client->close();
            }
            $this->line("Opened {$url} in the builtin browser.");
        }
        $this->line("CDP websocket:  {$s['ws_url']}");
        $this->line("DevTools HTTP:  {$s['http_url']}  (tabs: {$s['http_url']}/json/list)");
        foreach (self::targets($s['http_url']) as $target) {
            $this->line('  - '.$target['title'].' '.$target['url'].($target['devtools'] !== '' ? "\n    inspect: ".$target['devtools'] : ''));
        }
        if (!$a->has('open')) {
            $this->line('Add --open to watch it in a Chrome window (DevTools inspector).');
            return 0;
        }
        // a separate, visible Chrome on a temporary profile showing the builtin browser's inspector
        $tmp = sys_get_temp_dir().'/pam-crawl-view-'.bin2hex(random_bytes(4));
        $viewer = ChromeProcess::launch($tmp, 0, headless: false, url: $s['http_url'].'/json/list');
        $this->line('Viewer window opened (PID '.$viewer->pid.'). Press Enter here or close the window when done.');
        $this->waitForUser($viewer);
        $viewer->stop();
        Profiles::remove($tmp);
        return 0;
    }

    /** @param list<string> $args */
    private function cdp(array $args): int
    {
        $a = Args::parse($args, [
            'user-data-dir' => [Args::VALUE, ['-d']],
            'port' => [Args::VALUE, ['-P', '-p']],
            'browser-type' => [Args::VALUE, ['-b']],
            'headless' => [Args::FLAG, []],
            'incognito' => [Args::FLAG, []],
            'url' => [Args::VALUE, ['-u']],
        ]);
        $type = $a->string('browser-type');
        if ($type !== null && !in_array($type, ['chromium', 'chrome'], true)) {
            throw new UsageError('--browser-type must be chromium');
        }
        $dir = $a->string('user-data-dir');
        $temporary = $dir === null || $a->has('incognito');
        if ($temporary) {
            $dir = sys_get_temp_dir().'/pam-crawl-cdp-'.bin2hex(random_bytes(4));
        } elseif (str_starts_with((string) $dir, '~/')) {
            $dir = rtrim((string) getenv('HOME'), '/').substr((string) $dir, 1);
        }
        $extra = $a->has('incognito') ? ['--incognito'] : [];
        $process = ChromeProcess::launch((string) $dir, (int) ($a->int('port') ?? 9222), $a->has('headless'), extraArgs: $extra, url: $a->string('url'));
        $this->line("CDP URL:        {$process->wsUrl}");
        $this->line("DevTools HTTP:  {$process->httpUrl()}");
        $this->line('User data:      '.($temporary ? 'temporary (deleted on exit)' : $process->userDataDir));
        $this->line('PID:            '.$process->pid);
        $this->line("Press q + Enter (or Ctrl-C) to stop the browser.");
        $this->waitForUser($process);
        $process->stop();
        if ($temporary) {
            Profiles::remove($process->userDataDir);
        }
        $this->line('Browser stopped.');
        return 0;
    }

    /** @param list<string> $args */
    private function profilesCommand(array $args): int
    {
        $action = $args[0] ?? 'list';
        $a = Args::parse(array_slice($args, 1), [
            'force' => [Args::FLAG, ['-f']],
            'url' => [Args::VALUE, ['-u']],
            'headless' => [Args::FLAG, []],
            'json' => [Args::FLAG, []],
        ]);
        switch ($action) {
            case 'list':
                $rows = $this->profiles->list();
                if ($a->has('json')) {
                    $this->line(json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                    return 0;
                }
                if ($rows === []) {
                    $this->line('No profiles in '.$this->profiles->dir().". Create one with `crawl profiles create NAME`.");
                    return 0;
                }
                $this->line(sprintf('%-24s %10s  %-16s  %s', 'NAME', 'SIZE', 'MODIFIED', 'PATH'));
                foreach ($rows as $p) {
                    $this->line(sprintf('%-24s %10s  %-16s  %s%s', $p['name'], Profiles::formatSize($p['size']), date('Y-m-d H:i', $p['modified']), $p['path'], $p['in_use'] ? '  (in use)' : ''));
                }
                return 0;
            case 'create':
                return $this->create($a->positional[0] ?? throw new UsageError('profiles create needs a NAME'), $a);
            case 'delete':
                $name = $a->positional[0] ?? throw new UsageError('profiles delete needs a NAME');
                if ($this->profiles->find($name) === null) {
                    throw new \RuntimeException("Profile not found: {$name}");
                }
                if (!$a->has('force')) {
                    fwrite($this->out, "Delete profile '{$name}'? [y/N] ");
                    $answer = strtolower(trim((string) fgets($this->in)));
                    if (!in_array($answer, ['y', 'yes'], true)) {
                        $this->line('Cancelled.');
                        return 1;
                    }
                }
                $this->profiles->delete($name);
                $this->line("Profile '{$name}' deleted.");
                return 0;
            default:
                throw new UsageError('profiles needs list, create NAME or delete NAME');
        }
    }

    /** Opens a visible Chrome on the profile; the user logs in, then presses Enter (or closes the window). */
    private function create(string $name, Args $a): int
    {
        $dir = $this->profiles->path($name);
        $existed = is_dir($dir);
        if ($existed && Profiles::inUse($dir)) {
            throw new \RuntimeException("Profile '{$name}' is already open in a browser.");
        }
        $process = ChromeProcess::launch($dir, 0, $a->has('headless'), url: $a->string('url'));
        $this->line(($existed ? 'Updating' : 'Creating')." profile '{$name}' in {$process->userDataDir}");
        $this->line('A browser window is open: log in to the sites you need, then press Enter (or q + Enter) here to save.');
        $this->line('Closing the browser window also saves the profile.');
        $this->waitForUser($process);
        $cookies = $this->saveStorageState($process);
        $process->stop();
        $this->line("Profile '{$name}' saved ({$cookies} cookies). Use it with: crawl <url> --profile {$name}");
        return 0;
    }

    /** Playwright-style storage_state.json (portable cookies), as crawl4ai keeps next to the profile. */
    private function saveStorageState(ChromeProcess $process): int
    {
        if (!$process->running()) {
            return 0;
        }
        try {
            $client = Client::connect($process->wsUrl, 5.0);
            try {
                $cookies = $client->call('Storage.getCookies', [], null, 10.0)['cookies'] ?? [];
            } finally {
                $client->close();
            }
        } catch (\Throwable) {
            return 0;
        }
        $cookies = is_array($cookies) ? array_values($cookies) : [];
        $file = $process->userDataDir.'/storage_state.json';
        @file_put_contents($file, json_encode(['cookies' => $cookies, 'origins' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        @chmod($file, 0600);
        return count($cookies);
    }

    /** @param list<string> $args */
    private function shrink(array $args): int
    {
        $a = Args::parse($args, [
            'level' => [Args::VALUE, ['-l'], 'aggressive'],
            'dry-run' => [Args::FLAG, ['-n']],
            'force' => [Args::FLAG, ['-f']],
            'json' => [Args::FLAG, []],
        ]);
        $name = $a->positional[0] ?? throw new UsageError('shrink needs a PROFILE name or path');
        $level = (string) $a->choice('level', array_keys(Profiles::KEEP), 'aggressive');
        $r = $this->profiles->shrink($name, $level, $a->has('dry-run'), $a->has('force'));
        if ($a->has('json')) {
            $this->line(json_encode($r, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return $r['errors'] === [] ? 0 : 1;
        }
        $this->line('Shrink results ('.strtoupper($level).($a->has('dry-run') ? ', dry run' : '').'):');
        $this->line('  '.($a->has('dry-run') ? 'Would remove' : 'Removed').': '.count($r['removed']).' items'.($r['removed'] !== [] ? ' ('.implode(', ', array_slice($r['removed'], 0, 12)).(count($r['removed']) > 12 ? ', ...' : '').')' : ''));
        $this->line('  Kept: '.count($r['kept']).' items');
        $this->line('  Space freed: '.Profiles::formatSize($r['bytes_freed']));
        $this->line('  Size before: '.Profiles::formatSize($r['size_before']));
        if ($r['size_after'] !== null) {
            $this->line('  Size after: '.Profiles::formatSize($r['size_after']));
        }
        foreach ($r['errors'] as $error) {
            fwrite($this->err, "  error: {$error}\n");
        }
        return $r['errors'] === [] ? 0 : 1;
    }

    /**
     * Blocks until the user types a line (Enter, q), stdin closes on a terminal,
     * the browser exits, or SIGINT/SIGTERM arrives.
     */
    private function waitForUser(ChromeProcess $process): void
    {
        $stop = false;
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $handler = static function () use (&$stop): void {
                $stop = true;
            };
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGTERM, $handler);
        }
        $stdinOpen = true;
        while (!$stop && $process->running()) {
            if (!$stdinOpen) {
                usleep(250_000);
                continue;
            }
            $type = strtoupper((string) stream_get_meta_data($this->in)['stream_type']);
            if ($type !== 'MEMORY' && $type !== 'TEMP') { // memory streams cannot be select()ed and never block
                $read = [$this->in];
                $write = $except = null;
                $ready = @stream_select($read, $write, $except, 0, 250_000);
                if ($ready === false) {
                    $stdinOpen = false; // not selectable: wait for the browser or a signal
                    continue;
                }
                if ($ready === 0) {
                    continue;
                }
            }
            $line = fgets($this->in);
            if ($line === false) {
                // stdin closed (e.g. started with </dev/null): keep running until Ctrl-C/SIGTERM or the browser exits
                $stdinOpen = false;
                continue;
            }
            break; // any line (Enter, q, quit) stops
        }
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
        }
    }

    /** @param array<string, mixed> $s */
    private function describe(string $title, array $s): void
    {
        $this->line($title.':');
        $this->line('  CDP URL:        '.self::str($s['ws_url'] ?? null));
        $this->line('  DevTools HTTP:  '.self::str($s['http_url'] ?? null));
        $this->line('  PID:            '.self::str($s['pid'] ?? null));
        $this->line('  Headless:       '.(($s['headless'] ?? true) ? 'yes' : 'no'));
        $this->line('  User data dir:  '.self::str($s['user_data_dir'] ?? null));
        $started = $s['started_at'] ?? null;
        if (is_int($started) && $started > 0) {
            $this->line('  Started:        '.date('Y-m-d H:i:s', $started));
        }
    }

    /** @return list<array{title: string, url: string, devtools: string}> page targets from /json/list */
    private static function targets(string $httpUrl): array
    {
        $ctx = stream_context_create(['http' => ['timeout' => 2.0, 'ignore_errors' => true]]);
        $raw = @file_get_contents($httpUrl.'/json/list', false, $ctx);
        $list = $raw !== false ? json_decode($raw, true) : null;
        $out = [];
        foreach (is_array($list) ? $list : [] as $t) {
            if (is_array($t) && ($t['type'] ?? null) === 'page') {
                $front = self::str($t['devtoolsFrontendUrl'] ?? null);
                $out[] = [
                    'title' => self::str($t['title'] ?? null),
                    'url' => self::str($t['url'] ?? null),
                    'devtools' => $front !== '' && str_starts_with($front, '/') ? $httpUrl.$front : $front,
                ];
            }
        }
        return $out;
    }

    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    private function line(string $text): void
    {
        fwrite($this->out, $text."\n");
    }
}
