# PAM Crawl Browser examples

Numbered, self-contained scripts for the JavaScript renderer. Every browser runs
headless, each script closes its renderer in a `finally` block (which stops exactly the
browser processes it started), and output files go to `sys_get_temp_dir()`.

## Requirements

- `pushinbr/pam-crawl` and this package (`pam composer require pushinbr/pam-crawl pushinbr/pam-crawl-browser`)
- Google Chrome or Chromium (`/usr/bin/google-chrome`, Playwright's Chromium, `PATH`, or `PAM_CRAWL_CHROME`)
- Optional: Lightpanda at `~/.local/share/pam-crawl/bin/lightpanda` (or `PATH`, `PAM_CRAWL_LIGHTPANDA`)
  for examples 01, 03 and 06
- Network access to quotes.toscrape.com and books.toscrape.com

## Run

```bash
# from a clone of this repository
pam composer install
pam examples/01-auto-render.php

# from your own project
pam vendor/pushinbr/pam-crawl-browser/examples/01-auto-render.php
```

On machines without a GPU set `PAM_CRAWL_SOFTWARE_GL=1` before running the Chrome examples.

## Examples

| File | What it shows | Engine | Output |
| --- | --- | --- | --- |
| [01-auto-render.php](01-auto-render.php) | `->render()` (auto): HTTP first, browser only for the app shell (`/js/`) | Lightpanda | which page was rendered, 10 quotes each |
| [02-screenshot-pdf.php](02-screenshot-pdf.php) | `->browser()->screenshot()->capturePdf()`, files written to the temp dir | Chrome | PNG and PDF paths, sizes, page count |
| [03-js-and-wait-for.php](03-js-and-wait-for.php) | `->waitFor('css:...')` on a page that renders after 10 s, `->js()` return values | Lightpanda | `jsResults`, first quotes (about 11 s) |
| [04-infinite-scroll.php](04-infinite-scroll.php) | `->scrollFullPage()` on an infinite feed | Chrome | 10 quotes without scrolling, 100 with |
| [05-login-session.php](05-login-session.php) | Log in with C4A-Script in a named tab (`->tab()`), crawl authenticated in the same tab | Chrome | logged out, then logged in |
| [06-lightpanda-vs-chrome.php](06-lightpanda-vs-chrome.php) | Same 4 SPA pages on both engines: time and browser memory (PSS) | both | e.g. 1.4 s / 40 MB vs 3.1 s / 420 MB |
| [07-network-console.php](07-network-console.php) | `->captureNetwork()` with response bodies, `->captureConsole()` | Chrome | requests by type, the JSON API body, console messages |
| [08-c4a-script.php](08-c4a-script.php) | C4A-Script with PROC, REPEAT, IF/EXISTS, WAIT, EVAL on a live page | Chrome | 50 quotes after the script, EVAL marker |

Lightpanda has no layout engine and does not submit HTML forms, so scroll-position
loaders (04, 08) and form logins (05) use Chrome. Screenshots, PDF and MHTML always
render on Chrome.

## Cleaning up

Each script calls `$renderer->close()` in a `finally` block, which stops exactly the
browser processes that renderer started (by their own process handles). Captured files
stay in `<temp dir>/pam-crawl-browser-examples/`.
