<div align="center">

# PAM Crawl Browser

### The JavaScript renderer for PAM Crawl: headless Chrome and Lightpanda over CDP, with crawl4ai browser parity.

[![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)](https://github.com/push-in/pam)
[![PAM Runtime](https://img.shields.io/badge/runtime-PAM-20C997)](https://github.com/push-in/pam)
[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-crawl-browser?color=25c2a0)](https://packagist.org/packages/pushinbr/pam-crawl-browser)
[![CI](https://img.shields.io/github/actions/workflow/status/push-in/pam-crawl-browser/ci.yml?branch=main&label=CI)](https://github.com/push-in/pam-crawl-browser/actions)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue)](LICENSE)

**SPAs · js_code · wait_for · screenshots · PDF · MHTML · virtual scroll · sessions · stealth · network/console capture**

[Start here](#start-here) · [Features](#whats-included) · [Engines](#engines) · [Testing](#testing) · [Architecture](#architecture)

</div>

[PAM Crawl](https://github.com/push-in/pam-crawl) is a browserless crawler. This
optional plugin gives it a real browser for the pages that need one: client-side
rendered apps, infinite feeds, consent walls, and everything crawl4ai can only do
with Playwright (`js_code`, `wait_for`, screenshots, PDF, sessions...). Install it
and the core picks it up by itself; nothing else changes in your code.

Requests render in parallel tabs over the Chrome DevTools Protocol (CDP, via
[pushinbr/pam-browser](https://packagist.org/packages/pushinbr/pam-browser)),
on Google Chrome (GPU-accelerated) or on [Lightpanda](https://lightpanda.io), a
headless browser that renders an SPA with about 40 MB of memory.

## Start here

### 1. Install PAM

```bash
curl --proto '=https' --proto-redir '=https' --tlsv1.2 \
    --connect-timeout 15 --max-time 60 --max-filesize 1048576 -fsSL \
    https://github.com/push-in/pam/releases/latest/download/install.sh | sh

pam doctor
```

### 2. Create your project and install the libraries

```bash
mkdir my-crawler && cd my-crawler
pam composer init --no-interaction
pam composer require pushinbr/pam-crawl pushinbr/pam-crawl-browser
```

You also need a browser: Google Chrome or Chromium (`/usr/bin/google-chrome`,
or Playwright's Chromium), and optionally the Lightpanda binary at
`~/.local/share/pam-crawl/bin/lightpanda`.

### 3. Create `example.php`

```php
<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use Pam\Crawl\Crawl;

// 1. Auto mode: plain HTTP first, a browser only for pages that need JavaScript
$page = Crawl::url('https://react.dev/')->render()->get();
echo $page->rendered ? "rendered in a browser\n" : "plain HTTP was enough\n";
echo substr((string) $page->markdown, 0, 300), "\n\n";

// 2. Always render, run JavaScript, wait for an element, take a screenshot and a PDF
$page = Crawl::url('https://news.ycombinator.com/')
    ->browser()
    ->waitFor('css:.athing', 10)
    ->js('return document.querySelectorAll(".athing").length')
    ->screenshot()
    ->capturePdf()
    ->get();

printf("%d stories\n", $page->jsResults[0]);
file_put_contents('hn.png', $page->screenshot);
file_put_contents('hn.pdf', $page->pdfBytes);

// 3. Infinite scroll, consent banners and overlays, a fast engine
foreach (Crawl::urls(['https://example.com/', 'https://www.php.net/'])
    ->engine('lightpanda')            // 'auto' (default), 'chrome', 'lightpanda' or ws://...
    ->scrollFullPage(delay: 0.2)
    ->renderOptions(fn ($o) => $o->with(['removeConsentPopups' => true, 'removeOverlays' => true]))
    ->browser() as $page) {
    printf("%s  %s  (%s)\n", $page->status, $page->url, $page->response->artifacts['renderer']);
}
```

### 4. Run it

```bash
pam example.php
```

It also runs on plain PHP 8.5 (`php example.php`); see [Engines](#engines) for
the browser binaries.

## What's included

Every browser-only feature of crawl4ai's `AsyncPlaywrightCrawlerStrategy`, mapped
onto `RenderOptions` (the core's builder methods set them for you):

| crawl4ai | PAM Crawl | Notes |
|---|---|---|
| `wait_until`, `page_timeout` | `->waitUntil('networkidle')`, `pageTimeout` | `domcontentloaded`, `load`, `networkidle` |
| `wait_for` (`css:` / `js:` / auto) | `->waitFor('css:.item', 10)` | smart_wait semantics, CSP-proof polling |
| `js_code`, `js_code_before_wait` | `->js('return document.title')` | results in `$page->jsResults` |
| `delay_before_return_html` | `delayBeforeReturn` | |
| `wait_for_images` | `waitForImages` | |
| `scan_full_page`, `scroll_delay`, `max_scroll_steps` | `->scrollFullPage(0.2, 20)` | infinite feeds |
| `virtual_scroll_config` | `->virtualScroll('#feed', 30)` | recycled DOM rows merged uniquely |
| `process_iframes` | `processIframes` | same-origin and cross-origin (OOPIF) iframes inlined |
| `flatten_shadow_dom` | `flattenShadowDom` | closed roots forced open |
| `remove_overlay_elements`, `remove_consent_popups` | `removeOverlays`, `removeConsentPopups` | crawl4ai's own scripts |
| `simulate_user`, `override_navigator`, `magic` | `->magic()` or `stealth`, `simulateUser` | webdriver, plugins, languages, WebGL vendor, chrome object |
| `init_scripts` | `initScripts` | before any page script |
| text mode / resource blocking | `->blockResources('image', 'font')` | `Fetch.requestPaused` |
| viewport, device scale, mobile | `->viewport(390, 844, 3, mobile: true)` | |
| `locale`, `timezone_id`, `geolocation` | `locale`, `timezone`, `geolocation` | permission granted per origin |
| `user_agent`, `headers`, `cookies` | `->userAgent()`, `->headers()`, `->cookies()` | the same identity as HTTP crawling |
| `proxy_config` | `->proxy('http://user:pass@host:port')` | auth answered over CDP |
| `user_data_dir`, persistent context | `userDataDir` | logged-in profiles |
| `session_id`, `kill_session` | `->tab('login')`, `$renderer->killSession()` | the tab survives across calls |
| `screenshot`, `screenshot_height_threshold` | `->screenshot()` | tall pages captured in chunks and stitched |
| `pdf` | `->capturePdf()` | `$page->pdfBytes` |
| `capture_mhtml` | `->captureMhtml()` | `$page->mhtml` |
| `capture_network_requests` | `->captureNetwork()` | requests, responses, failures, timing; bodies with `extra['networkBodies' => true]` |
| `capture_console_messages` | `->captureConsole()` | console + page errors |
| `accept_downloads`, `downloads_path` | `->downloads('/dir')` | `$page->response->file` |
| status, headers, redirects | `$page->status`, `$page->response->headers` | main document only, final URL |

Plus, beyond crawl4ai: parallel tabs in one PHP process (default `min(8, concurrency)`,
`extra['tabs']`), a settle step that waits until the network and the DOM are quiet
(catches SPAs without a `wait_for`; `extra['settle' => false]` disables it), and
per-request fallback from Lightpanda to Chrome.

`extra` keys: `tabs`, `recycleAfter`, `settle`, `settleTimeout`, `settleQuiet`,
`jsOnly` (session steps without navigating), `screenshotWait`,
`screenshotHeightThreshold`, `downloadTimeout`, `maxCaptureEntries`, `chromePath`,
`lightpandaPath`, `chromeArgs`, `lightpandaArgs`, `gpu`, `lightpandaCapture`,
`fallbackToChrome`, `launchTimeout`, `networkBodies`, `networkBodyMaxBytes`,
`networkBodyTotalBytes`, `networkBinaryBodies`, `cdpCaFile`.

Artifacts land in `$page->response->artifacts`: `renderer`, `js`, `jsBeforeWait`,
`screenshot`, `screenshots` (chunks when ext-gd is missing), `pdf`, `mhtml`,
`network`, `console`, `redirects`, `downloads`, `virtualScroll`, `iframes`,
`sessionId`, `warnings`, `timing`.

### Using the renderer directly

```php
use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Crawl;

$renderer = BrowserRenderer::chrome(new BrowserConfig(tabs: 4, userDataDir: __DIR__.'/profile'));
// or BrowserRenderer::lightpanda(), BrowserRenderer::connect('ws://10.0.0.5:9222/devtools/browser/…'),
// or BrowserRenderer::fromOptions($renderOptions) (what the core does)

$crawler = Crawl::site('https://shop.example/')->depth(2)->browser($renderer);
foreach ($crawler as $page) {
    // ...
}
$renderer->close(); // stops exactly the browser processes it started
```

## Engines

| | Chrome | Lightpanda |
|---|---|---|
| What | Google Chrome / Chromium, headless | [Lightpanda](https://lightpanda.io), no rendering engine |
| Found at | `/usr/bin/google-chrome`, Playwright's Chromium, `PATH`, `PAM_CRAWL_CHROME` | `~/.local/share/pam-crawl/bin/lightpanda`, `PATH`, `PAM_CRAWL_LIGHTPANDA` |
| SPA render (fixture, warm) | 0.85 s | 0.84 s |
| 16 SPAs, 8 tabs | 1.9 s | 1.7 s |
| Memory (PSS, 1 tab / 8 tabs) | 355 MB / 469 MB (21 processes) | 23 MB / 42 MB (1 process) |
| JS, wait_for, scroll, virtual scroll, shadow DOM, consent, stealth | yes | yes |
| Headers, cookies, UA, locale, timezone, viewport, blocking | yes | yes (images/CSS are never loaded) |
| Network and console capture, status, redirects | yes | yes |
| Screenshots, PDF, MHTML | yes | no: routed to Chrome* |
| Geolocation, iframe inlining | yes | no: routed to Chrome |
| Downloads, persistent profiles | yes | no |

`engine`: `auto` (default) uses Lightpanda when it is installed and the request
needs nothing Lightpanda lacks, otherwise Chrome; `chrome`; `lightpanda`
(unsupported features and failed renders fall back to Chrome per request); or a
CDP endpoint (`ws://`/`wss://host:port/devtools/browser/...` or `http://`/`https://host:9222`)
of a browser you run yourself (never launched or killed by us).

\* Lightpanda nightlies can rasterize pages; set `extra['lightpandaCapture' => true]` to use them.

Chrome runs on the GPU by default: `--use-gl=angle --use-angle=gl-egl
--ignore-gpu-blocklist --enable-gpu` with `__EGL_VENDOR_LIBRARY_FILENAMES` pointing
at the NVIDIA EGL vendor file (when present) and `__NV_PRIME_RENDER_OFFLOAD=1`, and
never SwiftShader. Set `PAM_CRAWL_SOFTWARE_GL=1` (or `extra['gpu' => false]`) on
machines without a GPU. Each renderer starts at most one Chrome and one Lightpanda,
lazily, and `close()` (or the destructor) stops exactly those processes by their own
process handles.

### Remote browsers over TLS

`BrowserRenderer::connect('wss://cdp.example.com/devtools/browser/…')` or
`https://cdp.example.com` (discovery via `/json/version`). The TLS socket runs in its own
CDP channel; certificates and host names are always verified (SNI). Trust a private CA
with `extra['cdpCaFile' => '/path/ca.pem']`.

### Network response bodies

With `captureNetwork` and `extra['networkBodies' => true]`, each `response` entry gets
`body` (UTF-8 text, cut at `networkBodyMaxBytes`, default 1 MiB, flagged
`body_truncated`), `body_size` and `body_base64` (`Network.getResponseBody` after
`loadingFinished`, at most 16 in flight). The total is capped by `networkBodyTotalBytes`
(16 MiB) and responses over 32 MiB are never requested. Binary types are skipped
(`body_skipped: "binary"`) unless `networkBinaryBodies` is true (then base64).

### Cross-origin iframes

`processIframes` inlines same-origin iframes in page JavaScript and cross-origin ones
over CDP: out-of-process (cross-site) frames through `Target.setAutoAttach` sessions
(`flatten`), same-site cross-origin frames through an isolated world. Each becomes
`div.extracted-iframe-content-N[data-cross-origin]`; `artifacts['iframes']` reports
`inlined`, `skipped` and `crossOrigin`.

## CLI: builtin browser, CDP and profiles

The plugin implements crwl's browser commands; they run through the core CLI
(`pam crawl ...`, `vendor/bin/crawl ...`):

```bash
pam crawl browser start [--port 9222] [--no-headless]     # persistent builtin Chrome with CDP
pam crawl browser status [--json]                         # PID, port, ws:// URL, profile dir
pam crawl browser view [--url URL] [--open]               # CDP + DevTools URLs, tabs; --open = viewer window
pam crawl browser restart [--port N] | stop
pam crawl https://example.com --cdp builtin                # crawl through it (-b browser_mode=builtin)
pam crawl cdp [--port 9222] [-d DIR] [--headless] [--incognito]   # standalone CDP browser until q / Ctrl-C
pam crawl profiles create work [--url https://login.example.com]  # visible Chrome: log in, press Enter
pam crawl profiles list | delete work [--force]
pam crawl https://example.com/account --profile work      # RenderOptions::$userDataDir
pam crawl shrink work --level aggressive --dry-run        # light | medium | aggressive | minimal
```

- The builtin browser runs detached (its own session) with the profile
  `~/.local/share/pam-crawl/builtin-browser/user-data` and records PID, port and
  websocket URL in `state.json` next to it. `stop` closes it over CDP and, if needed,
  signals only that saved PID, after checking `/proc/PID/cmdline` still is Chrome on
  that profile (a stale or reused PID is never signalled).
- `crawl cdp` and `profiles create` stay in the foreground and stop exactly the Chrome
  they launched when you press Enter/`q`, on Ctrl-C/SIGTERM, or when the window closes.
- Profiles live in `~/.local/share/pam-crawl/profiles/<name>` (`$XDG_DATA_HOME`
  respected). `create` also saves a portable `storage_state.json` (cookies), like
  crawl4ai. Open profiles (Chrome's `SingletonLock`) are never deleted or shrunk.
- `shrink` keeps exactly crawl4ai's `KEEP_PATTERNS` per level (cookies, local storage,
  IndexedDB, preferences...) and deletes caches, history and the rest; `--dry-run`
  only reports.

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

## Responsible use

A browser makes it easy to crawl harder than a site expects. Keep the tab count and
the per-host concurrency modest, respect robots.txt (`->respectRobots()`) and each
site's terms of service, and use stealth and proxies only where you are allowed to.

## License

Open source under the [Apache License 2.0](LICENSE). See [NOTICE](NOTICE).

This product includes software developed by UncleCode (https://x.com/unclecode) as part of the Crawl4AI project (https://github.com/unclecode/crawl4ai).
