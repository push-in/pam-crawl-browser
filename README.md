<div align="center">

# 🧭 PAM Crawl Browser

**JavaScript rendering for [PAM Crawl](https://github.com/push-in/pam-crawl) — only when a page needs it.**

Lightpanda or Chrome over CDP · screenshots · PDF · sessions · crawl4ai browser parity

[![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![PAM Runtime](https://img.shields.io/badge/runtime-PAM-20C997)](https://github.com/push-in/pam)
[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-crawl-browser?color=25c2a0&label=packagist)](https://packagist.org/packages/pushinbr/pam-crawl-browser)
[![CI](https://img.shields.io/github/actions/workflow/status/push-in/pam-crawl-browser/ci.yml?branch=main&label=CI)](https://github.com/push-in/pam-crawl-browser/actions)
[![PHPStan level 9](https://img.shields.io/badge/PHPStan-level%209-2a5ea7)](phpstan.neon)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue)](LICENSE)

[Documentation](https://pamphp.com/packages/crawl-browser/) · [Start here](#start-here) · [Examples](examples/README.md) · [Engines](docs/engines.md) · [Features](docs/features.md) · [CLI](docs/cli.md)

</div>

---

PAM Crawl reads most of the web without a browser — server-rendered pages, hydration data,
the JSON APIs behind apps. This plugin covers the rest: pages that only exist after
JavaScript runs, plus everything that needs a real browser (screenshots, PDF, clicks, logins).

- 🎯 **Only when needed.** `->render()` fetches over HTTP first and opens a browser only for
  app shells, bot walls and hosts it learned need JavaScript.
- 🪶 **Lightweight when you ask for it.** `engine('lightpanda')` renders SPAs with
  [Lightpanda](https://lightpanda.io) in **~42 MB for 8 tabs**; Chrome steps in for
  screenshots, PDF and MHTML.
- 🧰 **Everything crawl4ai's browser does.** `js_code`, `wait_for`, full-page and virtual scroll,
  iframes and shadow DOM, consent/overlay removal, stealth, sessions, profiles, network and
  console capture, downloads, C4A-Script.
- 🔁 **Same API.** No new concepts: the crawler you already use gains `render()`, `browser()`,
  `js()`, `waitFor()`, `screenshot()`…

## Start here

### 1. Install PAM

```bash
curl --proto '=https' --proto-redir '=https' --tlsv1.2 \
    --connect-timeout 15 --max-time 60 --max-filesize 1048576 -fsSL \
    https://pamphp.com/install | sh

pam doctor
```

### 2. Create your project

```bash
mkdir my-crawler && cd my-crawler
pam composer init --no-interaction
pam composer require pushinbr/pam-crawl pushinbr/pam-crawl-browser
```

You also need a browser: Google Chrome or Chromium (`/usr/bin/google-chrome`, or Playwright's
Chromium) and, optionally, the Lightpanda binary at `~/.local/share/pam-crawl/bin/lightpanda`
(see [Engines](docs/engines.md)).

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

More scenarios — infinite scroll, logins in one tab, network capture, C4A-Script — live in
[`examples/`](examples/README.md).

## Engines at a glance

| | Lightpanda | Chrome |
| --- | --- | --- |
| Memory, 8 tabs | **~42 MB**, 1 process | ~469 MB, 21 processes |
| SPA render (warm) | 0.84 s | 0.85 s |
| JS, waits, scrolling, shadow DOM, stealth, network/console | ✅ | ✅ |
| Screenshots, PDF, MHTML, geolocation | ↪ falls back to Chrome | ✅ (GPU accelerated) |
| Profiles, downloads | — | ✅ |

`engine('auto')` (default) picks Chrome, which it drives over its own pipe, and Lightpanda
only when Chrome is not installed. Lightpanda speaks CDP on a loopback port without
authentication, so another account on the same machine can drive it while it runs: choose
`engine('lightpanda')` on machines where you trust every local account. A page Lightpanda
fails is retried in Chrome. Remote browsers work too:
`->engine('ws://host:9222/devtools/browser/…')` (or `wss://`).

## A quick tour

```php
// Render only what needs it — the rest stays plain HTTP
Crawl::site('https://app.example.com')->render()->depth(2)->each(fn (Page $p) => ...);

// crawl4ai's default: a browser for every page
Crawl::urls($urls)->browser()->each(fn (Page $p) => ...);

// Interact, wait, capture
$page = Crawl::url($url)
    ->js('document.querySelector("#load-more").click()')
    ->waitFor('css:.item:nth-child(40)')
    ->scrollFullPage()
    ->captureNetwork()->captureConsole()
    ->screenshot()->capturePdf()
    ->get();

$page->screenshot;   // PNG bytes        $page->network;    // requests/responses
$page->pdfBytes;     // PDF bytes        $page->console;    // console messages
$page->jsResults;    // script results   $page->rendered;   // true

// Log in once, keep the tab, crawl as that user
Crawl::url('https://example.com/login')->tab('alice')->script(<<<C4A
    SET `#username` "alice"
    SET `#password` "secret"
    CLICK `input[type=submit]`
    WAIT `.dashboard` 10
    C4A)->get();
Crawl::url('https://example.com/account')->tab('alice')->get();
```

## Documentation

| Topic | |
| --- | --- |
| 📚 [Examples](examples/README.md) | runnable scripts |
| ✨ [Features](docs/features.md) | every option, mapped to crawl4ai |
| ⚙️ [Engines](docs/engines.md) | Chrome, Lightpanda, remote CDP, TLS, network bodies, iframes |
| ⌨️ [CLI](docs/cli.md) | builtin browser, `crawl cdp`, profiles, `shrink` |
| 🏗️ [Architecture and testing](docs/architecture.md) | how it works, running the tests |

## Chrome on Linux

Chrome runs inside its own sandbox, which on Linux needs either unprivileged user namespaces
or the SUID helper `chrome-sandbox` (owned by root, mode 4755). Ubuntu 23.10 and later restrict
user namespaces with AppArmor for binaries without a profile, and Chromium snapshots (Playwright,
`setup-chrome` in CI) ship no SUID helper. There Chrome aborts at once, and the engine reports:

```text
Chrome failed to start: Chrome/Chromium exited before exposing CDP: terminated by signal 6 (SIGABRT). Its stderr ended with:
[...:FATAL:sandbox/linux/suid/client/setuid_sandbox_host.cc:172] The SUID sandbox helper binary was found, but is not configured correctly. ...
Chrome's sandbox could not start: on Linux without root it needs unprivileged user namespaces ...
```

Fix it on the host, in this order:

1. **Use a Chrome with an AppArmor profile.** The `google-chrome-stable` package from Google's
   repository installs one; distribution packages of Chromium do too.
2. **Allow user namespaces** for unprivileged processes, on a host you control (a CI runner,
   a VM): `sudo sysctl -w kernel.apparmor_restrict_unprivileged_userns=0`. Add it to
   `/etc/sysctl.d/` to keep it after a reboot. This package's own CI does this.
3. **Last resort:** `--no-sandbox` in `chromeArgs` (or `extraArgs` for the managed browser).
   Without the sandbox, a page that exploits the renderer runs with your user's rights: keep it
   for trusted pages, or inside a container that is itself the boundary. As root, the package
   adds `--no-sandbox` itself, because Chrome refuses to run as root with the sandbox.

A Chrome that exits during startup for another reason shows the end of its stderr too.
Chrome starts with `--log-level=3` (fatal errors only), so a page cannot fill its error log;
pass your own `--log-level` to change that.

## Untrusted URLs

When the URL comes from someone else (an API, an MCP tool), set a URL guard: Chrome then
resolves and connects nothing by itself, and every request of the page goes through the
guard (see [URL guard](docs/engines.md#url-guard-untrusted-urls)). pam-crawl's server and MCP
tools do this for you.

## Responsible use

Rendering costs the sites you visit more than plain HTTP: prefer `->render()` (auto) over
`->browser()`, keep tab counts and per-host concurrency polite, respect robots.txt and each
site's terms of service, and never use stealth features to bypass access controls.

## License

Open source under the [Apache License 2.0](LICENSE). See [NOTICE](NOTICE). Lightpanda (AGPL-3.0)
is launched as an external program and is neither bundled nor linked.

This product includes software developed by UncleCode (https://x.com/unclecode) as part of the
Crawl4AI project (https://github.com/unclecode/crawl4ai).
