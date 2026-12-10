# Features

[← Back to README](../README.md)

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
`networkBodyTotalBytes`, `networkBinaryBodies`, `cdpCaFile`. `chromeArgs` and
`lightpandaArgs` reach the browser's command line as they are, `--disable-web-security`
and `--load-extension` included: never fill `extra` from a user's input (see
[Engines](engines.md)).

Artifacts land in `$page->response->artifacts`: `renderer`, `js`, `jsBeforeWait`,
`screenshot`, `screenshots` (chunks when ext-gd is missing), `pdf`, `mhtml`,
`network`, `console`, `redirects`, `downloads`, `virtualScroll`, `iframes`,
`sessionId`, `warnings`, `timing`.

## Using the renderer directly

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
