# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Security
- The Lightpanda engine no longer opens a TCP port. It starts `lightpanda serve
  --unix-socket` with the socket in a new directory that only the current user can enter
  (mode 0700, under the system temporary directory), and speaks CDP over that socket.
  Before, Lightpanda served CDP without authentication on a free port of 127.0.0.1: any
  local account, or a process sharing the loopback, could drive it while it ran (the
  pages it rendered, the cookies of its session), and could take the port in the moment
  between the engine picking it and Lightpanda binding it (push-in/pam-team#417).

### Changed
- `engine('lightpanda')` needs Lightpanda 1.0.2 or newer, the first release with
  `--unix-socket`; with an older one it fails at start-up with a message that says so.
  `lightpandaArgs` can no longer set `--host` or `--port`.
- `LightpandaEngine::arguments()` takes the socket path instead of a port number.

## [0.1.9] - 2026-12-18

### Security
- The guarded network applies the curl options the URL guard returns for a URL to that
  transfer, last. With pushinbr/pam-crawl 0.1.6 or newer, `UrlGuard::pin()` returns
  `CURLOPT_RESOLVE` with the address it checked, so a page's request to a name that
  resolves inside never gets a TCP connection, and a DNS answer that changes after the
  check is never used (push-in/pam-team#251). With an older pam-crawl nothing changes: the
  connected-address check still refuses such a request, after connecting.

## [0.1.8] - 2026-12-10

### Fixed
- A Chrome that dies before CDP says why. The managed browser (`crawl browser start`,
  `crawl cdp`, `crawl profiles create`) reports how Chrome ended (`terminated by signal 6
  (SIGABRT)` or the exit code) and the last 20 lines or 2 KiB of its stderr. Before, it said
  only "Chrome exited during startup"; the engine said "exit code -1". The engine gets the
  same report from pam-browser 1.1.2, now the minimum. The managed browser's stderr goes to a
  private temporary file with no name on disk, instead of `/dev/null`.
- When Chrome's sandbox cannot start (`setuid_sandbox_host`, `No usable sandbox`), the message
  says so and points to the new "Chrome on Linux" section of the README: a Chrome with an
  AppArmor profile, the `kernel.apparmor_restrict_unprivileged_userns` sysctl, or
  `--no-sandbox` as a last resort. The package still adds `--no-sandbox` only as root.
- The managed browser starts Chrome with `--log-level=3` unless `extraArgs` sets `--log-level`
  or `--enable-logging`: at Chrome's default level a page can make it log errors in a loop,
  into a file that lives as long as the browser.

## [0.1.7] - 2026-12-10

### Security
- `engine('auto')`, the default, picks Chrome whenever Chrome is installed, and Lightpanda
  only when it is not. Lightpanda serves CDP on a loopback port without authentication,
  which any account on the same machine can connect to while it runs; the Chrome we
  launch speaks CDP over its own pipe. It used to pick Lightpanda whenever it was
  installed. `engine('lightpanda')` and `BrowserRenderer::lightpanda()` are unchanged; the
  README and `docs/engines.md` say where to use them. `BrowserRenderer::selectEngine()`
  takes Chrome's availability as a new last argument (default `true`).
- The docs warn that `chromeArgs` and `lightpandaArgs` (`RenderOptions::$extra`) reach the
  browser's command line as they are: a service must not fill them from user input.
- The integration test that checks Chrome's command line no longer prints it when it
  fails (it carries the profile path and any `chromeArgs`).

## [0.1.6] - 2026-12-09

### Security
- The Chrome engine speaks CDP over the browser's pipe (`--remote-debugging-pipe`, from
  `pushinbr/pam-browser` 1.1, now required) instead of a debugging port on 127.0.0.1. The
  port had no authentication: any local account, or a process sharing the loopback, could
  drive the renderer's Chrome, open `file://` pages and read what its profile was logged
  into. A PHP process killed outright no longer leaves that Chrome running. The browsers
  of `crawl browser start` and `crawl cdp` still listen on a port, because other processes
  attach to them by design.

### Added
- `Cdp\Client::over()` builds a client on a transport that is already open.

## [0.1.5] - 2026-12-09

### Security
- Requires `pushinbr/pam-browser` 1.0.4. A page could disable the renderer until the process
  restarted, or exhaust its memory, through the size of Chrome's DevTools messages: one
  `console.log()` of 70 MiB made every later render throw, and 20 of 10 MiB kept about
  200 MiB allocated after the render (a fatal error under the PAM runtime's 128M
  `memory_limit`). Oversized messages are now discarded as they arrive, the message cap
  follows `memory_limit`, and the client keeps no events for `waitForEvent()`.

### Fixed
- A renderer whose browser died or broke its CDP connection threw on every later render. It
  now drops that engine, runs the affected requests once more on a new browser, and starts a
  new one for later renders.
- With a URL guard, a request whose `Fetch.requestPaused` was over the message limit stayed
  paused until the render timed out; it now fails at once.
- A PDF, MHTML snapshot or screenshot over the message limit failed the whole render; it is
  now left out of the artifacts with a warning.

## [0.1.4] - 2026-12-09

### Security
- URL guard for untrusted URLs (`BrowserConfig::$urlGuard`, `$guardCurlOptions`; from
  `RenderOptions::$extra['urlGuard']`): Chrome starts with `--host-resolver-rules="MAP * ~NOTFOUND"`
  and no WebRTC UDP of its own, and every request of a page is paused with `Fetch`, checked by
  the guard and fetched with curl under the guard's curl options (`GuardedNetwork`). Before,
  only the first URL was checked: a public name resolving to an internal address, a redirect,
  a subresource, a `fetch()` or a WebSocket reached internal services from pam-crawl's
  `/screenshot`, `/pdf` and `/execute_js`. Lightpanda and remote CDP browsers are unavailable
  while a guard is set. A page gets at most 32 guarded transfers at a time, 512 waiting
  requests, 16 MiB per request or response body and 64 MiB of request and response bodies in
  memory, waiting requests included.

### Fixed
- A page that POSTed a large body (about 9 MiB of binary data, as an `ArrayBuffer`) broke the
  renderer for good: Chrome copied the body into `Network.requestWillBeSent`, past the 64 MiB
  CDP message limit, and every later render threw. `Network.enable` now asks Chrome for at most
  64 KiB of post data, which is what network capture keeps; `post_data` of a larger body is now
  `null` instead of its first 64 KiB.

## [0.1.3] - 2026-12-02

### Changed
- Documentation links point to https://pamphp.com. No code changes.

## [0.1.2] - 2026-12-02

### Added
- `examples/`: auto rendering, screenshot + PDF, js()/waitFor(), infinite scroll, login in one tab,
  Lightpanda vs Chrome, network/console capture, C4A-Script.
- `docs/`: features, engines, CLI, architecture and testing.

### Changed
- New README.
- Requires pushinbr/pam-crawl ^0.1.3 (tab sessions survive across crawls).

## [0.1.1] - 2026-12-02

### Changed
- CI can be started manually (`workflow_dispatch`); requires pushinbr/pam-crawl ^0.1.

## [0.1.0] - 2026-12-02

### Added
- crwl browser commands for the core CLI (`Manage\Cli`): `crawl browser status|start|stop|view|restart`
  (persistent builtin CDP Chrome with a state file; stop signals only the saved, verified PID),
  `crawl cdp`, `crawl profiles create|list|delete` (with `storage_state.json`) and `crawl shrink`
  (crawl4ai's keep lists per level).
- `wss://` / `https://` CDP endpoints over a verified TLS channel (SNI, optional `cdpCaFile`).
- Network response bodies (`extra['networkBodies' => true]`) with per-body and total caps,
  binary bodies only on request.
- Cross-origin iframe inlining with `processIframes` (`Target.setAutoAttach` + flatten for OOPIFs).
- `BrowserRenderer`, the `Pam\Crawl\Render\Renderer` for pushinbr/pam-crawl: found by the core
  automatically (`BrowserRenderer::fromOptions()`), or built explicitly with `chrome()`,
  `lightpanda()`, `connect(ws://...)` and `BrowserConfig`.
- Engines: headless Google Chrome/Chromium on the GPU (ANGLE + EGL, never SwiftShader),
  Lightpanda (`lightpanda serve`, one CDP connection per tab), and remote CDP endpoints;
  `auto` picks Lightpanda when nothing needs Chrome, with per-request fallback to Chrome.
- Parallel tabs in one PHP process: bounded tab pool per engine, cooperative scheduler,
  non-blocking CDP commands on top of pam-browser's Connection, tab recycling, sessions
  (`sessionId`, `killSession()`), responses yielded as they complete.
- crawl4ai browser parity: `wait_until`, `page_timeout`, smart `wait_for` (css:/js:/auto),
  `js_code` and `js_code_before_wait` with results, init scripts, `delay_before_return_html`,
  `wait_for_images`, full-page scan, virtual scroll merge, iframe inlining, shadow DOM
  flattening, overlay and consent-popup removal (crawl4ai scripts), user simulation, stealth,
  resource blocking, viewport/mobile/device scale, locale, timezone, geolocation, user agent,
  extra headers and cookies from the crawl, proxy with authentication, persistent profiles,
  screenshots (tall pages captured in chunks and stitched), PDF, MHTML, network and console
  capture, downloads, main-document status, headers and redirects.
- Settle step: waits until the network and the DOM are quiet, so SPAs render without a
  `wait_for` (`extra['settle' => false]` for crawl4ai's exact timing).
- Unit tests for the pure logic and integration tests against real Chrome and Lightpanda
  with a local fixture server; phpstan level 9; CI on PHP 8.5.
