<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Engine;

use Pam\Browser\Chromium\BrowserProcess;
use Pam\Browser\Chromium\LaunchOptions;
use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\Cdp\Client;
use Pam\Crawl\Browser\Engine;
use Pam\Crawl\Browser\Exception\EngineUnavailable;
use Pam\Crawl\Browser\Support\ChromeDiagnostics;
use Pam\Crawl\Browser\Tab;

/** Google Chrome / Chromium launched by us (pam-browser BrowserProcess), CDP over its pipe, flattened tab sessions. */
final class ChromeEngine extends Engine
{
    /** crawl4ai's default switches, minus the ones that would disable the GPU. */
    public const array BASE_ARGS = [
        '--disable-background-timer-throttling',
        '--disable-backgrounding-occluded-windows',
        '--disable-renderer-backgrounding',
        '--disable-breakpad',
        '--disable-client-side-phishing-detection',
        '--disable-component-extensions-with-background-pages',
        '--disable-default-apps',
        '--disable-extensions',
        '--disable-features=TranslateUI,MediaRouter,DialMediaRouteProvider,OptimizationHints',
        '--disable-hang-monitor',
        '--disable-ipc-flooding-protection',
        '--disable-popup-blocking',
        '--disable-prompt-on-repost',
        '--disable-dev-shm-usage',
        '--disable-domain-reliability',
        '--disable-blink-features=AutomationControlled',
        '--force-color-profile=srgb',
        '--metrics-recording-only',
        '--password-store=basic',
        '--use-mock-keychain',
        '--mute-audio',
        '--hide-scrollbars',
        '--no-default-browser-check',
    ];

    /** with a URL guard: Chrome resolves nothing and WebRTC sends no UDP of its own */
    public const array GUARD_ARGS = [
        '--host-resolver-rules=MAP * ~NOTFOUND',
        '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
    ];

    private ?BrowserProcess $process = null;
    private ?Client $client = null;

    public function __construct(BrowserConfig $config)
    {
        parent::__construct($config);
        $executable = self::locate($config->chromePath);
        if ($executable === null) {
            throw new EngineUnavailable('Chrome/Chromium was not found: install Google Chrome or set extra["chromePath"] / PAM_CRAWL_CHROME.');
        }
        $restore = $config->gpu ? self::applyEnv($config->gpuEnv) : [];
        try {
            $this->process = BrowserProcess::launch(new LaunchOptions(
                executable: $executable,
                userDataDirectory: $config->userDataDir,
                headless: false, // pam-browser's headless mode adds --disable-gpu; we pass --headless=new ourselves
                timeoutSeconds: min(300.0, max(1.0, $config->launchTimeout)),
                arguments: self::arguments($config),
                maxMessageBytes: $config->maxPayloadBytes,
            ));
            // CDP over the browser's pipe: no debugging port for other local accounts to drive
            $this->client = Client::over(
                $this->process->pipeTransport() ?? throw new EngineUnavailable('pam-browser launched Chrome without its CDP pipe.'),
                'pipe',
            );
        } catch (\Throwable $e) {
            $this->process?->close();
            throw new EngineUnavailable('Chrome failed to start: '.self::startupReport($e->getMessage()), 0, $e);
        } finally {
            self::restoreEnv($restore);
        }
        try {
            $behavior = $config->downloadsPath !== null
                ? ['behavior' => 'allow', 'downloadPath' => self::directory($config->downloadsPath), 'eventsEnabled' => true]
                : ['behavior' => 'deny', 'eventsEnabled' => true];
            $this->client->call('Browser.setDownloadBehavior', $behavior, null, 5.0);
        } catch (\Throwable) {
            // older Chrome: downloads keep the default behaviour
        }
    }

    public function name(): string
    {
        return 'chrome';
    }

    public function openTab(): Tab
    {
        if ($this->client === null || $this->closed) {
            throw new EngineUnavailable('Chrome is closed.');
        }
        return $this->attach($this->client);
    }

    public function clients(): array
    {
        return $this->client !== null && !$this->client->closed() ? [$this->client] : [];
    }

    /**
     * Command line for Chrome (pure; unit-tested).
     *
     * @return list<string>
     */
    public static function arguments(BrowserConfig $config): array
    {
        $args = self::BASE_ARGS;
        if ($config->headless) {
            $args[] = '--headless=new';
        }
        if ($config->gpu) {
            array_push($args, ...$config->gpuArgs);
        }
        $args[] = '--window-size=1280,800';
        if (!$config->verifyTls) {
            $args[] = '--ignore-certificate-errors';
        }
        if ($config->guarded()) {
            // Nothing resolves (IP literals and WebSockets included): pages reach the network
            // only through Fetch and GuardedNetwork, which also uses the proxy.
            array_push($args, ...self::GUARD_ARGS);
        } elseif ($config->proxy !== null) {
            $args[] = '--proxy-server='.self::proxyServer($config->proxy);
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $args[] = '--no-sandbox';
        }
        foreach ($config->chromeArgs as $arg) {
            if ($arg === '' || in_array($arg, $args, true)) {
                continue;
            }
            if ($config->guarded() && preg_match('/^--(host-resolver-rules|host-rules|proxy-|force-webrtc-ip-handling-policy|webrtc-ip-handling-policy)/i', $arg) === 1) {
                continue; // would reopen the network the guard closed
            }
            $args[] = $arg;
        }
        return $args;
    }

    /** "http://user:pass@host:port" -> "http://host:port" (credentials go to Fetch.authRequired). */
    public static function proxyServer(string $proxy): string
    {
        $parts = parse_url(str_contains($proxy, '://') ? $proxy : 'http://'.$proxy);
        if (!is_array($parts) || !isset($parts['host'])) {
            return $proxy;
        }
        return ($parts['scheme'] ?? 'http').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** @return array{string, string}|null */
    public static function proxyCredentials(?string $proxy): ?array
    {
        if ($proxy === null) {
            return null;
        }
        $parts = parse_url(str_contains($proxy, '://') ? $proxy : 'http://'.$proxy);
        if (!is_array($parts) || !isset($parts['user'])) {
            return null;
        }
        return [rawurldecode($parts['user']), rawurldecode($parts['pass'] ?? '')];
    }

    /**
     * pam-browser's report (1.1.2+ ends it with Chrome's stderr): a sandbox failure gets this
     * package's hint, about BrowserConfig and the README, instead of pam-browser's, about its
     * own LaunchOptions.
     */
    private static function startupReport(string $message): string
    {
        if (!ChromeDiagnostics::isSandboxFailure($message)) {
            return $message;
        }
        $position = strpos($message, "\nChrome's sandbox could not start:");

        return ($position === false ? $message : substr($message, 0, $position))."\n".ChromeDiagnostics::SANDBOX_HINT;
    }

    public static function locate(?string $path = null): ?string
    {
        $env = getenv('PAM_CRAWL_CHROME');
        $home = (string) (getenv('HOME') ?: '');
        $candidates = array_filter([$path, is_string($env) && $env !== '' ? $env : null, '/usr/bin/google-chrome', '/usr/bin/google-chrome-stable']);
        foreach (glob($home.'/.cache/ms-playwright/chromium-*/chrome-linux*/chrome') ?: [] as $playwright) {
            $candidates[] = $playwright;
        }
        array_push($candidates, '/usr/bin/chromium', '/usr/bin/chromium-browser', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome');
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        foreach (['google-chrome', 'chromium', 'chromium-browser', 'chrome'] as $name) {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
                if ($dir !== '' && is_file($dir.'/'.$name) && is_executable($dir.'/'.$name)) {
                    return $dir.'/'.$name;
                }
            }
        }
        return null;
    }

    protected function shutdown(): void
    {
        if ($this->client !== null) {
            // graceful exit first: Chrome flushes its profile and stops its child processes
            try {
                $this->client->send('Browser.close', [], null, false);
                $deadline = microtime(true) + 3.0;
                while (microtime(true) < $deadline) {
                    $this->client->pump(0.05); // throws once Chrome closes the pipe
                }
            } catch (\Throwable) {
                // closed: Chrome is exiting
            }
            $this->client->close();
            $this->client = null;
        }
        $profile = $this->process?->userDataDirectory;
        // terminates exactly the Chrome process we launched (its proc_open handle), if still running
        $this->process?->close();
        $this->process = null;
        if ($profile !== null && $this->config->userDataDir === null) {
            self::removeProfile($profile); // late writes from exiting child processes
        }
    }

    /**
     * Set environment variables for the child process; returns the previous values.
     *
     * @param array<string, string> $env
     * @return array<string, string|false>
     */
    private static function applyEnv(array $env): array
    {
        $previous = [];
        foreach ($env as $name => $value) {
            if ($name === '__EGL_VENDOR_LIBRARY_FILENAMES' && !is_file($value)) {
                continue; // no NVIDIA EGL vendor file on this machine
            }
            $previous[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        return $previous;
    }

    /** @param array<string, string|false> $previous */
    private static function restoreEnv(array $previous): void
    {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
    }

    /** Remove a temporary profile created by pam-browser (never a user-provided one). */
    private static function removeProfile(string $directory): void
    {
        if (!str_starts_with(basename($directory), 'pam-browser-')) {
            return;
        }
        for ($attempt = 0; $attempt < 10 && is_dir($directory); $attempt++) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                if ($item instanceof \SplFileInfo) {
                    $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
            }
            if (@rmdir($directory)) {
                return;
            }
            usleep(50_000);
        }
    }

    private static function directory(string $path): string
    {
        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }
        return (string) (realpath($path) ?: $path);
    }
}
