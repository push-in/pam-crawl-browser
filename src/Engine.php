<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Pam\Browser\Exception\MessageTooLarge;
use Pam\Browser\Protocol\Event;
use Pam\Crawl\Browser\Cdp\Client;

/**
 * A running browser reachable over CDP (Chrome, Lightpanda, a remote endpoint).
 * Owns its processes and connections; tabs are created and closed here.
 */
abstract class Engine
{
    /** Events routed to tabs by CDP session id. */
    public const array TAB_EVENTS = [
        'Page.lifecycleEvent', 'Page.domContentEventFired', 'Page.loadEventFired', 'Page.frameNavigated',
        'Page.navigatedWithinDocument', 'Page.javascriptDialogOpening',
        'Network.requestWillBeSent', 'Network.responseReceived', 'Network.loadingFinished', 'Network.loadingFailed',
        'Runtime.consoleAPICalled', 'Runtime.exceptionThrown', 'Log.entryAdded',
        'Fetch.requestPaused', 'Fetch.authRequired', 'Inspector.targetCrashed',
        'Target.attachedToTarget', 'Target.detachedFromTarget',
    ];

    /** @var array<string, Tab> by "client id|session id" (Lightpanda reuses session ids across connections) */
    protected array $tabs = [];
    /** @var array<int, true> spl ids of clients with listeners installed */
    private array $wired = [];
    protected bool $closed = false;
    /** Tab currently capturing pixels: headless Chrome only paints the active tab, so captures are serialized. */
    public ?Tab $capturing = null;
    private ?string $defaultUserAgent = null;

    /** fetches every request of a guarded engine's pages (BrowserConfig::$urlGuard) */
    public readonly ?GuardedNetwork $network;

    public function __construct(protected readonly BrowserConfig $config)
    {
        $this->network = $config->urlGuard !== null
            ? new GuardedNetwork($config->urlGuard, $config->guardCurlOptions, $config->verifyTls, $config->proxy, $config->guardTimeout)
            : null;
    }

    /** 'chrome' | 'lightpanda' | 'remote' */
    abstract public function name(): string;

    /** Open a new tab, enabled for rendering. */
    abstract public function openTab(): Tab;

    /** @return list<Client> */
    abstract public function clients(): array;

    abstract protected function shutdown(): void;

    /** 'screenshot' | 'pdf' | 'mhtml' | 'downloads' | 'permissions' | 'log' */
    public function supports(string $feature): bool
    {
        return true;
    }

    public function closeTab(Tab $tab): void
    {
        if ($tab->closed) {
            return;
        }
        $tab->closed = true;
        $this->network?->forget($tab);
        unset($this->tabs[self::tabKey($tab->client, $tab->sessionId)]);
        try {
            if (!$tab->client->closed()) {
                $tab->client->send('Target.closeTarget', ['targetId' => $tab->targetId], null, false);
                if ($tab->browserContextId !== null) {
                    $tab->client->send('Target.disposeBrowserContext', ['browserContextId' => $tab->browserContextId], null, false);
                }
            }
        } catch (\Throwable) {
            // the browser may be gone already
        }
    }

    /** Wait for I/O on every connection, at most $timeout seconds. */
    public function pump(float $timeout): void
    {
        if ($this->network !== null && $this->network->pending()) {
            // guarded fetches are in flight: keep both the CDP socket and curl moving
            $this->network->tick();
            $timeout = min($timeout, 0.005);
        }
        $this->pumpClients($timeout);
        $this->network?->tick();
    }

    private function pumpClients(float $timeout): void
    {
        $clients = $this->clients();
        if ($clients === []) {
            if ($timeout > 0) {
                usleep((int) ($timeout * 1_000_000));
            }
            return;
        }
        if (count($clients) === 1) {
            $clients[0]->pump($timeout);
            return;
        }
        foreach ($clients as $client) {
            $client->pump(0.0005);
        }
        if ($timeout > 0.002) {
            usleep((int) (min($timeout, 0.01) * 1_000_000));
        }
    }

    /** The browser's own user agent without "Headless", so pages see a normal browser. */
    public function defaultUserAgent(): ?string
    {
        if ($this->defaultUserAgent === null) {
            $client = $this->clients()[0] ?? null;
            if ($client === null) {
                return null;
            }
            try {
                $ua = $client->call('Browser.getVersion', [], null, 5.0)['userAgent'] ?? '';
            } catch (\Throwable) {
                $ua = '';
            }
            $this->defaultUserAgent = is_string($ua) ? str_replace('HeadlessChrome/', 'Chrome/', $ua) : '';
        }
        return $this->defaultUserAgent !== '' ? $this->defaultUserAgent : null;
    }

    final public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->network?->close();
        try {
            $this->shutdown();
        } catch (\Throwable) {
            // best effort; processes are still terminated by their owners
        }
        foreach ($this->tabs as $tab) {
            $tab->closed = true;
        }
        $this->tabs = [];
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Network.enable parameters. Without maxPostDataSize Chrome copies every request body a
     * page sends into Network.requestWillBeSent, binary bytes escaped as \u00XX: a 20 MiB
     * ArrayBuffer POST becomes a ~147 MiB event, past the CDP message limit. Network capture
     * keeps at most PageState::MAX_POST_DATA bytes of a body anyway.
     *
     * @return array<string, mixed>
     */
    public static function networkParams(): array
    {
        return ['maxPostDataSize' => PageState::MAX_POST_DATA];
    }

    /** Create a page target on $client, attach (flattened) and enable the domains rendering needs. */
    protected function attach(Client $client, ?string $browserContextId = null, bool $logDomain = true): Tab
    {
        $this->wire($client);
        $params = ['url' => 'about:blank'];
        if ($browserContextId !== null) {
            $params['browserContextId'] = $browserContextId;
        }
        $targetId = $client->call('Target.createTarget', $params, null, 10.0)['targetId'] ?? null;
        if (!is_string($targetId) || $targetId === '') {
            throw new Exception\BrowserRenderException('The browser did not create a tab.');
        }
        $sessionId = $client->call('Target.attachToTarget', ['targetId' => $targetId, 'flatten' => true], null, 10.0)['sessionId'] ?? null;
        if (!is_string($sessionId) || $sessionId === '') {
            throw new Exception\BrowserRenderException('The browser did not attach to the tab.');
        }
        $tab = new Tab($this, $client, $targetId, $sessionId, $browserContextId);
        $this->tabs[self::tabKey($client, $sessionId)] = $tab;
        $ids = [];
        foreach (['Page.enable' => [], 'Runtime.enable' => [], 'Network.enable' => static::networkParams()] as $method => $params) {
            $ids[] = $client->send($method, $params, $sessionId);
        }
        $ids[] = $client->send('Page.setLifecycleEventsEnabled', ['enabled' => true], $sessionId);
        $optional = $logDomain ? [$client->send('Log.enable', [], $sessionId)] : [];
        // background tabs keep rendering (timers, rAF, screenshots) as if focused
        $optional[] = $client->send('Emulation.setFocusEmulationEnabled', ['enabled' => true], $sessionId);
        $deadline = microtime(true) + 10.0;
        foreach ([...$ids, ...$optional] as $i => $id) {
            while (true) {
                try {
                    if ($client->result($id) !== null) {
                        break;
                    }
                } catch (\Pam\Browser\Exception\CommandFailed $e) {
                    if ($i < count($ids)) {
                        throw $e;
                    }
                    break; // optional domain not supported
                }
                if (microtime(true) > $deadline) {
                    throw new Exception\RenderTimeout('Timed out enabling the tab.');
                }
                $client->pump(0.05);
            }
        }

        return $tab;
    }

    /**
     * A Fetch.requestPaused too large to read (Chrome copies the request body into it twice)
     * would keep its request paused until the render times out. The request id comes first in
     * the event: fail the request on this client's tabs; tabs that did not pause it answer
     * with an error nobody waits for.
     */
    private function droppedEvent(Client $client, MessageTooLarge $dropped): void
    {
        $requestId = self::pausedRequestId($dropped);
        if ($requestId === null) {
            return;
        }
        foreach ($this->tabs as $tab) {
            if ($tab->client === $client) {
                $tab->fire('Fetch.failRequest', ['requestId' => $requestId, 'errorReason' => 'Aborted']);
            }
        }
    }

    /** The requestId of a dropped Fetch.requestPaused, from its first bytes (pure; unit-tested). */
    public static function pausedRequestId(MessageTooLarge $dropped): ?string
    {
        if ($dropped->eventMethod() !== 'Fetch.requestPaused') {
            return null;
        }
        return preg_match('/"params"\s*:\s*\{\s*"requestId"\s*:\s*"([A-Za-z0-9._-]{1,128})"/', $dropped->prefix, $m) === 1 ? $m[1] : null;
    }

    private static function tabKey(Client $client, string $sessionId): string
    {
        return spl_object_id($client).'|'.$sessionId;
    }

    private function wire(Client $client): void
    {
        $key = spl_object_id($client);
        if (isset($this->wired[$key])) {
            return;
        }
        $this->wired[$key] = true;
        $client->onDroppedEvent(function (MessageTooLarge $dropped) use ($client): void {
            $this->droppedEvent($client, $dropped);
        });
        foreach (self::TAB_EVENTS as $method) {
            $client->on($method, function (Event $event) use ($client): void {
                if ($event->sessionId !== null) {
                    ($this->tabs[self::tabKey($client, $event->sessionId)] ?? null)?->onEvent($event);
                }
            });
        }
        foreach (['Browser.downloadWillBegin', 'Browser.downloadProgress'] as $method) {
            $client->on($method, function (Event $event) use ($client): void {
                $frame = $event->parameters['frameId'] ?? null;
                $guid = is_string($event->parameters['guid'] ?? null) ? $event->parameters['guid'] : '';
                foreach ($this->tabs as $tab) {
                    if ($tab->client !== $client) {
                        continue;
                    }
                    if ($frame !== null ? $tab->targetId === $frame : isset($tab->state->downloads[$guid])) {
                        $tab->state->handle($event);
                        break;
                    }
                }
            });
        }
    }
}
