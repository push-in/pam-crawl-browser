# Architecture and testing

[← Back to README](../README.md)

## Architecture

```
Crawler (pam-crawl) ──► BrowserRenderer::render(requests, RenderOptions)
                           │  selectEngine(): auto | chrome | lightpanda | ws://
                           ├─ TabPool per engine (bounded, recycled) + session tabs
                           ├─ Scheduler: RenderJob generators, one per tab, interleaved
                           │     configure → navigate → settle → scan → js → wait_for
                           │     → virtual scroll → iframes/overlays → HTML → PDF/MHTML/PNG
                           └─ Engine: ChromeEngine | LightpandaEngine | RemoteEngine
                                 └─ Cdp\Client = pam-browser Connection (events)
                                                + Channel (non-blocking commands)
                                                + WebSocketTransport over plain sockets
```

- `Cdp\Channel` decorates pam-browser's transport so many tabs keep commands in
  flight on one socket; pam-browser's `Connection` keeps dispatching events.
- `PageState` turns CDP events into status, headers, redirects, network idle,
  captured network/console entries and downloads, with bounded buffers.
- Lightpanda gets one websocket per tab (one browser context per connection).
- Everything runs in one PHP thread: no extensions beyond `json`/`dom`, no Node.

## Testing

```bash
pam composer verify            # phpstan level 9 + phpunit
pam vendor/bin/phpunit --testsuite unit
pam vendor/bin/phpunit --testsuite integration
```

Unit tests cover the pure logic (option → CDP command mapping, engine selection,
command lines, virtual-scroll merging, the tab pool, the CDP channel and the event
state). Integration tests start `php -S` on a free port with the fixtures in
`tests/fixtures` (an SPA, infinite scroll, a virtual list, an iframe with a closed
shadow root, a consent banner, redirects, downloads...) and render them with real
headless Chrome and Lightpanda, also end to end through `Crawl::url(...)`: two fixture
servers on different ports for cross-origin iframes, a local `wss://` CDP endpoint with a
generated certificate, network bodies, and the builtin browser / `cdp` / profile
commands on free high ports and temporary data directories. Everything runs headless;
no window ever opens. They are skipped when no browser or no `php` binary is available
(`PAM_CRAWL_TEST_PHP` chooses one).
