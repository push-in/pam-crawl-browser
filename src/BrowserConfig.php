<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Pam\Crawl\Render\RenderOptions;

/**
 * Launch-level settings (crawl4ai BrowserConfig): which binaries, GPU, proxy,
 * profile, how many tabs. Page-level settings live in RenderOptions.
 */
final readonly class BrowserConfig
{
    public const array GPU_ARGS = ['--use-gl=angle', '--use-angle=gl-egl', '--ignore-gpu-blocklist', '--enable-gpu'];
    public const array GPU_ENV = [
        '__EGL_VENDOR_LIBRARY_FILENAMES' => '/usr/share/glvnd/egl_vendor.d/10_nvidia.json',
        '__NV_PRIME_RENDER_OFFLOAD' => '1',
    ];

    /**
     * @param list<string> $chromeArgs extra Chrome command-line switches, passed as they are
     *        (`--disable-web-security` and `--load-extension` included): never from user input
     * @param list<string> $gpuArgs
     * @param array<string, string> $gpuEnv environment for the Chrome process (only set when the file/driver exists)
     * @param list<string> $lightpandaArgs extra `lightpanda serve` options
     */
    public function __construct(
        /** null = /usr/bin/google-chrome, Playwright's Chromium, or PATH (env PAM_CRAWL_CHROME overrides) */
        public ?string $chromePath = null,
        /** null = ~/.local/share/pam-crawl/bin/lightpanda or PATH (env PAM_CRAWL_LIGHTPANDA overrides) */
        public ?string $lightpandaPath = null,
        public bool $headless = true,
        public bool $gpu = true,
        public array $gpuArgs = self::GPU_ARGS,
        public array $gpuEnv = self::GPU_ENV,
        public array $chromeArgs = [],
        public array $lightpandaArgs = [],
        /** persistent profile directory (crawl4ai user_data_dir / use_persistent_context) */
        public ?string $userDataDir = null,
        /** http://user:pass@host:port or socks5://host:port */
        public ?string $proxy = null,
        public bool $verifyTls = true,
        /** concurrent tabs per engine */
        public int $tabs = 4,
        /** close and reopen a tab after this many pages (bounded memory) */
        public int $recycleAfter = 50,
        public float $launchTimeout = 20.0,
        /** where browser downloads go; null = downloads are cancelled */
        public ?string $downloadsPath = null,
        /** crawl4ai screenshot_height_threshold: taller pages are captured in chunks */
        public int $screenshotHeightThreshold = 10_000,
        public int $maxPayloadBytes = 64 * 1024 * 1024,
        /** let Lightpanda produce its own screenshots/PDF instead of falling back to Chrome */
        public bool $lightpandaCapture = false,
        /** retry a request on Chrome when Lightpanda fails it */
        public bool $fallbackToChrome = true,
        /** extra CA bundle trusted for wss:// / https:// CDP endpoints (certificates are always verified) */
        public ?string $cdpCaFile = null,
        /**
         * pam-crawl's URL guard (throws \InvalidArgumentException for a refused URL). When set,
         * Chrome resolves and connects nothing itself and every request of a page is fetched
         * through the guard (GuardedNetwork); engines that cannot enforce it are unavailable.
         *
         * @var (\Closure(string): mixed)|null
         */
        public ?\Closure $urlGuard = null,
        /** @var array<int, mixed> curl options of every guarded fetch (the guard's peer-address check) */
        public array $guardCurlOptions = [],
        /** seconds a guarded fetch may take */
        public float $guardTimeout = 30.0,
    ) {
    }

    /**
     * Settings from RenderOptions (engine-independent fields and `extra`), with the
     * crawl's transport settings the core passes in `extra` (proxy, downloadsPath, verifyTls, tabs).
     */
    public static function fromOptions(RenderOptions $options): self
    {
        $x = $options->extra;
        $str = static fn (string $k): ?string => is_string($x[$k] ?? null) && $x[$k] !== '' ? $x[$k] : null;
        $list = static function (string $k) use ($x): array {
            $v = $x[$k] ?? [];
            return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
        };
        $softwareGl = in_array(strtolower((string) getenv('PAM_CRAWL_SOFTWARE_GL')), ['1', 'true', 'yes'], true);

        return new self(
            chromePath: $str('chromePath'),
            lightpandaPath: $str('lightpandaPath'),
            headless: $options->headless,
            gpu: is_bool($x['gpu'] ?? null) ? $x['gpu'] : !$softwareGl,
            chromeArgs: $list('chromeArgs'),
            lightpandaArgs: $list('lightpandaArgs'),
            userDataDir: $options->userDataDir,
            proxy: $str('proxy'),
            verifyTls: is_bool($x['verifyTls'] ?? null) ? $x['verifyTls'] : true,
            tabs: is_int($x['tabs'] ?? null) ? max(1, $x['tabs']) : 4,
            recycleAfter: is_int($x['recycleAfter'] ?? null) ? max(1, $x['recycleAfter']) : 50,
            launchTimeout: is_numeric($x['launchTimeout'] ?? null) ? (float) $x['launchTimeout'] : 20.0,
            downloadsPath: $str('downloadsPath'),
            screenshotHeightThreshold: is_int($x['screenshotHeightThreshold'] ?? null) ? max(500, $x['screenshotHeightThreshold']) : 10_000,
            lightpandaCapture: (bool) ($x['lightpandaCapture'] ?? false),
            fallbackToChrome: (bool) ($x['fallbackToChrome'] ?? true),
            cdpCaFile: $str('cdpCaFile'),
            urlGuard: ($x['urlGuard'] ?? null) instanceof \Closure ? $x['urlGuard'] : null,
            guardCurlOptions: is_array($x['guardCurlOptions'] ?? null) ? $x['guardCurlOptions'] : [],
            guardTimeout: is_numeric($x['timeout'] ?? null) && (float) $x['timeout'] > 0 ? min(120.0, (float) $x['timeout']) : 30.0,
        );
    }

    /** Whether pages may only reach the network through the URL guard. */
    public function guarded(): bool
    {
        return $this->urlGuard !== null;
    }

    /** @param array<string, mixed> $changes */
    public function with(array $changes): self
    {
        return self::build(self::class, array_merge(get_object_vars($this), $changes));
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $args
     * @return T
     */
    private static function build(string $class, array $args): object
    {
        return new $class(...$args);
    }
}
