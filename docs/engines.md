# Engines

[← Back to README](../README.md)

| | Chrome | Lightpanda |
|---|---|---|
| What | Google Chrome / Chromium, headless | [Lightpanda](https://lightpanda.io), no rendering engine |
| Found at | `/usr/bin/google-chrome`, Playwright's Chromium, `PATH`, `PAM_CRAWL_CHROME` | `~/.local/share/pam-crawl/bin/lightpanda`, `PATH`, `PAM_CRAWL_LIGHTPANDA` (1.0.2 or newer) |
| SPA render (fixture, warm) | 0.85 s | 0.84 s |
| 16 SPAs, 8 tabs | 1.9 s | 1.7 s |
| Memory (PSS, 1 tab / 8 tabs) | 355 MB / 469 MB (21 processes) | 23 MB / 42 MB (1 process) |
| JS, wait_for, scroll, virtual scroll, shadow DOM, consent, stealth | yes | yes |
| Headers, cookies, UA, locale, timezone, viewport, blocking | yes | yes (images/CSS are never loaded) |
| Network and console capture, status, redirects | yes | yes |
| Screenshots, PDF, MHTML | yes | no: routed to Chrome* |
| Geolocation, iframe inlining | yes | no: routed to Chrome |
| Downloads, persistent profiles | yes | no |

`engine`: `auto` (default) uses Chrome, and Lightpanda only when Chrome is not
installed and the request needs nothing Lightpanda lacks; `chrome`; `lightpanda`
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

The Chrome we launch speaks CDP over its pipe (`--remote-debugging-pipe`), which only
the PHP process that started it holds: it opens no debugging port that other local
accounts could drive, and it quits when that process dies, even from `SIGKILL`.

Lightpanda's CDP has no authentication either, so the Lightpanda we launch never
listens on a TCP port: it runs `lightpanda serve --unix-socket`, with the socket in a
new directory under the system temporary directory (`pam-crawl-lightpanda-<random>`)
that is created with mode 0700. Other local accounts, and processes that share the
loopback such as a sidecar in the same pod, can neither connect to it nor put a socket
of their own in its place. `close()` removes the socket and the directory, also when
Lightpanda was killed. This needs Lightpanda 1.0.2 or newer, the first release with
`--unix-socket`; an older one exits at start-up and the engine says so.
`lightpandaArgs` must not set `--host` or `--port`: Lightpanda refuses them next to
`--unix-socket`. `auto` still prefers Chrome, which needs nothing Lightpanda lacks.

`chromeArgs` and `lightpandaArgs` come from `RenderOptions::$extra`, and go to the
browser's command line as they are. A service that lets its users pass `RenderOptions`
(or `extra`) lets them pass switches such as `--disable-web-security` or
`--load-extension`: build `extra` on the server side, never from user input.

## Remote browsers over TLS

`BrowserRenderer::connect('wss://cdp.example.com/devtools/browser/…')` or
`https://cdp.example.com` (discovery via `/json/version`). The TLS socket runs in its own
CDP channel; certificates and host names are always verified (SNI). Trust a private CA
with `extra['cdpCaFile' => '/path/ca.pem']`.

## Network response bodies

With `captureNetwork` and `extra['networkBodies' => true]`, each `response` entry gets
`body` (UTF-8 text, cut at `networkBodyMaxBytes`, default 1 MiB, flagged
`body_truncated`), `body_size` and `body_base64` (`Network.getResponseBody` after
`loadingFinished`, at most 16 in flight). The total is capped by `networkBodyTotalBytes`
(16 MiB) and responses over 32 MiB are never requested. Binary types are skipped
(`body_skipped: "binary"`) unless `networkBinaryBodies` is true (then base64).

## Cross-origin iframes

`processIframes` inlines same-origin iframes in page JavaScript and cross-origin ones
over CDP: out-of-process (cross-site) frames through `Target.setAutoAttach` sessions
(`flatten`), same-site cross-origin frames through an isolated world. Each becomes
`div.extracted-iframe-content-N[data-cross-origin]`; `artifacts['iframes']` reports
`inlined`, `skipped` and `crossOrigin`.

## URL guard (untrusted URLs)

pam-crawl's API server and MCP tools render URLs that someone else chose. Checking the URL
before navigation is not enough there: the page itself can name an internal address in a
redirect, an image, a `fetch()` or a WebSocket, and a public host name can resolve to
`127.0.0.1` or to a cloud metadata address. With `BrowserConfig::$urlGuard` (pam-crawl passes
its `UrlGuard` in `RenderOptions::$extra['urlGuard']` and `['guardCurlOptions']`):

- Chrome starts with `--host-resolver-rules="MAP * ~NOTFOUND"` and
  `--force-webrtc-ip-handling-policy=disable_non_proxied_udp`: it resolves nothing and
  connects nowhere by itself, IP literals and WebSockets included. Arguments in
  `chromeArgs` that would change the resolver, the proxy or the WebRTC policy are dropped.
- Every request a page makes is paused with `Fetch` and handed to `GuardedNetwork`: the URL
  goes through the guard, then curl fetches it with the guard's curl options (pam-crawl
  re-checks the connected peer address in `CURLOPT_PREREQFUNCTION`) and the response is
  fulfilled. A refused URL fails with `AccessDenied`. Redirects come back to Chrome, which
  requests the next URL through the guard again. A page gets at most 32 transfers at a
  time, 16 MiB per body and 64 MiB of bodies in memory; a request over a bound fails.
- Lightpanda and remote CDP browsers cannot be kept off the network this way, so they are
  unavailable while a guard is set (`auto` picks Chrome).

Cookies keep working: Chrome stores the `Set-Cookie` of fulfilled responses and puts its
cookies in the request headers curl sends. What changes for pages: WebSockets and WebRTC do
not connect, and a request that `Fetch` does not pause (for example a subresource of an
out-of-process iframe) fails instead of reaching the network, because Chrome resolves
nothing. Sites also get the headers the page's request carries, sent by curl, without the
ones Chrome's network stack adds (`Accept-Language`, `Sec-Fetch-*`), so a site that picks a
language from `Accept-Language` or a firewall that expects `Sec-Fetch-*` may answer
differently than to a plain Chrome. The guard is meant for URLs you do not trust; crawls of your own sites do not need it.

## Large CDP messages and a lost browser

The page decides how large Chrome's DevTools messages get: a `console.log()` of a long
string, a request body (Chrome copies it into `Fetch.requestPaused` twice), a full-page
screenshot or PDF. `BrowserConfig::$maxPayloadBytes` (64 MiB) caps one message, and
pam-browser lowers that cap while PHP's `memory_limit` has no room to decode a message that
large (under the PAM runtime's default 128M, a little under 40 MiB).

- A message over the cap is discarded as it arrives and the connection keeps working: an
  event is skipped, a dropped `Fetch.requestPaused` fails its request (the page sees a
  network error instead of waiting for the render timeout), and a PDF, MHTML snapshot or
  screenshot that does not fit is left out of the artifacts with a warning.
- Events are not kept after the listeners handled them (pam-browser's `waitForEvent()` queue
  is off for this client).
- When the browser dies or breaks its connection, the renderer drops that engine: its
  running renders are tried once more on a new browser, and later renders start one, instead
  of failing until the process restarts.

