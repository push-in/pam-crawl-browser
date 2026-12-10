<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Pam\Browser\Exception\CommandFailed;
use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Exception\ProtocolException;
use Pam\Crawl\Browser\Engine\ChromeEngine;
use Pam\Crawl\Browser\Engine\LightpandaEngine;
use Pam\Crawl\Browser\Engine\RemoteEngine;
use Pam\Crawl\Browser\Exception\EngineUnavailable;
use Pam\Crawl\Browser\Exception\Unsupported;
use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Response;
use Pam\Crawl\Render\Renderer;
use Pam\Crawl\Render\RenderOptions;

/**
 * pam-crawl Renderer over Chrome, Lightpanda or a remote CDP browser.
 *
 * Requests run in parallel tabs (a bounded pool per engine) and come back as
 * they complete. Browsers start lazily, at most one Chrome and one Lightpanda
 * per renderer, and close() stops exactly the processes this renderer started.
 */
final class BrowserRenderer implements Renderer
{
    private ?ChromeEngine $chrome = null;
    private ?LightpandaEngine $lightpanda = null;
    /** @var array<string, RemoteEngine> */
    private array $remotes = [];
    /** @var array<string, TabPool<Tab>> by engine key */
    private array $pools = [];
    /** @var array<string, Tab> session tabs by "engineKey|sessionId" */
    private array $sessions = [];
    private ?BrowserConfig $launched = null;
    private bool $closed = false;

    public function __construct(
        private readonly ?BrowserConfig $config = null,
        /** force an engine regardless of RenderOptions::$engine ('chrome' | 'lightpanda' | ws://...) */
        private readonly ?string $engine = null,
    ) {
    }

    /** Factory used by pam-crawl's Crawler when this package is installed. */
    public static function fromOptions(RenderOptions $options): self
    {
        return new self(BrowserConfig::fromOptions($options));
    }

    /** Headless Chrome only. */
    public static function chrome(?BrowserConfig $config = null): self
    {
        return new self($config, 'chrome');
    }

    /** Lightpanda (falls back to Chrome for screenshots/PDF/MHTML and failures). */
    public static function lightpanda(?BrowserConfig $config = null): self
    {
        return new self($config, 'lightpanda');
    }

    /** An existing browser at ws(s)://host:port/devtools/browser/... or http(s)://host:9222 (TLS verified). */
    public static function connect(string $endpoint, ?BrowserConfig $config = null): self
    {
        return new self($config, $endpoint);
    }

    /**
     * Which engine renders a request: 'chrome', 'lightpanda' or a CDP URL (pure; unit-tested).
     * 'auto' = Chrome, which we drive over its pipe; Lightpanda only when Chrome is not installed
     * and nothing needs pixels (screenshot, PDF, MHTML) or a Chrome profile. Lightpanda speaks CDP
     * on a loopback port without authentication, which other local accounts can reach.
     */
    public static function selectEngine(string $engine, RenderOptions $o, bool $lightpandaAvailable, bool $lightpandaCapture = false, bool $chromeAvailable = true): string
    {
        if (preg_match('#^(ws|http)s?://#i', trim($engine)) === 1) {
            return trim($engine); // URLs keep their case (tokens in the query string)
        }
        $engine = strtolower(trim($engine));
        // what Lightpanda cannot do: pixels (unless its own capture is allowed), MHTML, geolocation, iframe documents
        $chromeOnly = (($o->screenshot || $o->pdf) && !$lightpandaCapture) || $o->mhtml || $o->geolocation !== null || $o->processIframes;
        return match ($engine) {
            'chrome', 'chromium' => 'chrome',
            'lightpanda' => $chromeOnly || !$lightpandaAvailable ? 'chrome' : 'lightpanda',
            default => $lightpandaAvailable && !$chromeAvailable && !$chromeOnly && $o->userDataDir === null ? 'lightpanda' : 'chrome',
        };
    }

    /**
     * @param list<Request> $requests
     * @return \Generator<int, Response>
     */
    public function render(array $requests, RenderOptions $options): \Generator
    {
        if ($this->closed) {
            throw new EngineUnavailable('The renderer is closed.');
        }
        $config = $this->launched ??= ($this->config ?? BrowserConfig::fromOptions($options));
        $engineName = $this->engine ?? $options->engine;
        $lightpandaOk = $this->lightpanda !== null || LightpandaEngine::locate($config->lightpandaPath) !== null;
        $chromeOk = $this->chrome !== null || ChromeEngine::locate($config->chromePath) !== null;
        $queue = [];
        foreach ($requests as $request) {
            $engine = self::selectEngine($engineName, $options, $lightpandaOk, $config->lightpandaCapture, $chromeOk);
            // with a URL guard only the local Chrome engine can keep pages off the network
            $queue[] = ['request' => $request, 'engine' => $config->guarded() && $engine === 'lightpanda' ? 'chrome' : $engine, 'attempt' => 0];
        }
        $scheduler = new Scheduler();
        $sessionKey = $options->sessionId;

        try {
            while ($queue !== [] || $scheduler->active() > 0) {
                // start as many jobs as there are free tabs
                foreach ($queue as $i => $item) {
                    $key = $item['engine'];
                    try {
                        $tab = $sessionKey !== null ? $this->sessionTab($key, $sessionKey, $config, $scheduler) : $this->pool($key, $config)->acquire();
                    } catch (EngineUnavailable $e) {
                        if ($key === 'lightpanda' && $config->fallbackToChrome) {
                            $queue[$i]['engine'] = 'chrome';
                            continue;
                        }
                        unset($queue[$i]);
                        yield self::failure($item['request'], $e->getMessage(), $key);
                        continue;
                    } catch (\Throwable $e) {
                        // the browser died or broke its connection since the last render: drop
                        // the engine and try this request once more on a new browser
                        $broken = $this->running($key);
                        if ($broken !== null) {
                            $this->discard($broken);
                        }
                        if ($broken !== null && $item['attempt'] === 0) {
                            $queue[$i]['attempt'] = 1;
                            continue;
                        }
                        unset($queue[$i]);
                        yield self::failure($item['request'], $e->getMessage(), $key);
                        continue;
                    }
                    if ($tab === null) {
                        continue; // pool (or session tab) busy
                    }
                    unset($queue[$i]);
                    $scheduler->start(new RenderJob($tab, $item['request'], $options, $config), $item);
                }
                $queue = array_values($queue);

                foreach ($scheduler->tick() as [$job, $item, $response, $error]) {
                    $tab = $job->tab;
                    $tab->uses++;
                    $healthy = $error === null && !$tab->state->crashed;
                    $this->release($tab, $healthy);
                    if ($error !== null) {
                        if ($item['attempt'] === 0 && !$this->isClosed() && $this->lostBrowser($tab->engine, $error)) {
                            // its browser died or broke the connection mid-render: once more on a new browser
                            $queue[] = ['request' => $item['request'], 'engine' => $item['engine'], 'attempt' => 1];
                            continue;
                        }
                        $fallback = $tab->engine->name() === 'lightpanda' && $config->fallbackToChrome && $item['attempt'] === 0
                            && ($error instanceof Unsupported || !str_contains($error->getMessage(), 'net::'));
                        if ($fallback) {
                            $queue[] = ['request' => $item['request'], 'engine' => 'chrome', 'attempt' => 1];
                            continue;
                        }
                        yield self::failure($item['request'], $error->getMessage(), $tab->engine->name());
                        continue;
                    }
                    if ($response !== null) {
                        yield $response;
                    }
                }
                if ($scheduler->active() > 0) {
                    $this->pump($scheduler->nextWake());
                }
            }
        } finally {
            // consumer stopped early or an error escaped: abandon running jobs and their tabs
            foreach ($scheduler->abandon() as $job) {
                $this->release($job->tab, false);
            }
        }
    }

    /** Close a crawl4ai session tab (kill_session). */
    public function killSession(string $sessionId): void
    {
        foreach ($this->sessions as $key => $tab) {
            if (str_ends_with($key, '|'.$sessionId)) {
                $tab->engine->closeTab($tab);
                unset($this->sessions[$key]);
            }
        }
    }

    /** @return list<string> */
    public function sessions(): array
    {
        return array_map(static fn (string $k): string => substr($k, (int) strpos($k, '|') + 1), array_keys($this->sessions));
    }

    /** PID of the Lightpanda process we started (0 if none). */
    public function lightpandaPid(): int
    {
        return $this->lightpanda?->pid() ?? 0;
    }

    /** @return list<string> engines currently running */
    public function engines(): array
    {
        $out = [];
        if ($this->chrome !== null) {
            $out[] = 'chrome';
        }
        if ($this->lightpanda !== null) {
            $out[] = 'lightpanda';
        }
        foreach (array_keys($this->remotes) as $url) {
            $out[] = $url;
        }
        return $out;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        foreach ($this->sessions as $tab) {
            $tab->engine->closeTab($tab);
        }
        $this->sessions = [];
        foreach ($this->pools as $pool) {
            $pool->close();
        }
        $this->pools = [];
        foreach ([$this->chrome, $this->lightpanda, ...array_values($this->remotes)] as $engine) {
            $engine?->close();
        }
        $this->chrome = $this->lightpanda = null;
        $this->remotes = [];
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return TabPool<Tab> */
    private function pool(string $key, BrowserConfig $config): TabPool
    {
        if (!isset($this->pools[$key])) {
            $engine = $this->engineFor($key, $config);
            /** @var TabPool<Tab> $pool */
            $pool = new TabPool(
                max(1, $config->tabs),
                static fn (): Tab => $engine->openTab(),
                static function (Tab $tab) use ($engine): void {
                    $engine->closeTab($tab);
                },
                max(1, $config->recycleAfter),
            );
            $this->pools[$key] = $pool;
        }
        return $this->pools[$key];
    }

    private function sessionTab(string $key, string $sessionId, BrowserConfig $config, Scheduler $scheduler): ?Tab
    {
        $id = $key.'|'.$sessionId;
        $tab = $this->sessions[$id] ?? null;
        if ($tab !== null && $tab->closed) {
            unset($this->sessions[$id]);
            $tab = null;
        }
        if ($tab === null) {
            $tab = $this->engineFor($key, $config)->openTab();
            $tab->sessionKey = $sessionId;
            $this->sessions[$id] = $tab;
        }
        return $scheduler->uses($tab) ? null : $tab; // one job at a time per session tab
    }

    private function release(Tab $tab, bool $healthy): void
    {
        if ($tab->sessionKey !== null) {
            if (!$healthy && $tab->state->crashed) {
                $tab->engine->closeTab($tab);
            }
            return; // session tabs stay open until killSession()/close()
        }
        foreach ($this->pools as $pool) {
            $pool->release($tab, $healthy);
        }
    }

    private function engineFor(string $key, BrowserConfig $config): Engine
    {
        if ($key === 'chrome') {
            return $this->chrome ??= new ChromeEngine($config);
        }
        if ($key === 'lightpanda') {
            return $this->lightpanda ??= new LightpandaEngine($config);
        }
        return $this->remotes[$key] ??= new RemoteEngine($config, $key);
    }

    private function pump(float $wake): void
    {
        $engines = array_values(array_filter([$this->chrome, $this->lightpanda, ...array_values($this->remotes)]));
        $timeout = max(0.0, min(0.05, $wake - microtime(true)));
        if ($engines === []) {
            return;
        }
        $share = $timeout / count($engines);
        foreach ($engines as $engine) {
            try {
                $engine->pump($share);
            } catch (\Throwable) {
                // The CDP connection broke (the browser exited, or it broke the WebSocket
                // framing): every later read would fail. Drop the engine so its jobs fail
                // now and the next render starts a new browser.
                $this->discard($engine);
            }
        }
    }

    /** close() may run between two yields of render(): checked through a call, not the narrowed property. */
    private function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Whether a job failed because its browser's connection is gone; the engine is then
     * discarded. A CDP error, a dropped message or a crashed tab leave the browser usable.
     */
    private function lostBrowser(Engine $engine, \Throwable $error): bool
    {
        if ($engine->isClosed()) {
            return true; // discarded by pump() while the job waited
        }
        if (!$error instanceof ProtocolException || $error instanceof CommandFailed || $error instanceof MessageTooLarge) {
            return false;
        }
        try {
            $engine->pump(0.0); // a closed or broken connection throws on read
        } catch (\Throwable) {
            $this->discard($engine);
            return true;
        }
        return false;
    }

    private function running(string $key): ?Engine
    {
        return match ($key) {
            'chrome' => $this->chrome,
            'lightpanda' => $this->lightpanda,
            default => $this->remotes[$key] ?? null,
        };
    }

    private function discard(Engine $engine): void
    {
        $key = match (true) {
            $engine === $this->chrome => 'chrome',
            $engine === $this->lightpanda => 'lightpanda',
            default => array_search($engine, $this->remotes, true),
        };
        foreach ($this->sessions as $id => $tab) {
            if ($tab->engine === $engine) {
                unset($this->sessions[$id]);
            }
        }
        if (is_string($key) && isset($this->pools[$key])) {
            $this->pools[$key]->close();
            unset($this->pools[$key]);
        }
        $engine->close(); // closes its tabs: their jobs fail with "The tab was closed."
        if ($engine === $this->chrome) {
            $this->chrome = null;
        } elseif ($engine === $this->lightpanda) {
            $this->lightpanda = null;
        } elseif (is_string($key)) {
            unset($this->remotes[$key]);
        }
    }

    private static function failure(Request $request, string $message, string $engine): Response
    {
        return new Response($request, $request->url, 0, [], '', 0.0, $message, false, '', '', 0.0, null, null, ['renderer' => $engine, 'error' => $message]);
    }
}
