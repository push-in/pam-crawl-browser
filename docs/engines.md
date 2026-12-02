# Engines

[← Back to README](../README.md)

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
