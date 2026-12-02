<?php

/**
 * 01 - Auto mode: plain HTTP first, a headless browser only for pages that need
 *      JavaScript. A client-rendered page (quotes.toscrape.com/js/) is detected as an
 *      app shell and rendered; the static version of the same site is not.
 *
 * Run:      pam examples/01-auto-render.php
 * Expected: for each URL: whether it is a shell over HTTP, whether it was rendered (and by
 *           which engine), and how many quotes the final HTML contains (10 for both).
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Crawl;

$renderer = BrowserRenderer::lightpanda();   // or BrowserRenderer::chrome(); omit to let the core pick (auto)

try {
    foreach (['https://quotes.toscrape.com/', 'https://quotes.toscrape.com/js/'] as $url) {
        $http = Crawl::url($url)->get();                       // no browser at all
        $started = microtime(true);
        $page = Crawl::url($url)->render($renderer)->get();    // RenderMode::Auto
        printf("%-34s shell over HTTP: %-3s  rendered: %-3s %-11s quotes: %2d  (%.2f s)\n",
            $url, $http->isShell ? 'yes' : 'no', $page->rendered ? 'yes' : 'no',
            $page->rendered ? '('.$page->response->artifacts['renderer'].')' : '',
            count($page->select('div.quote')), microtime(true) - $started);
    }

    $page = Crawl::url('https://quotes.toscrape.com/js/')->render($renderer)->get();
    echo "\nfirst quote after rendering: ", $page->first('div.quote span.text')?->textContent ?? '-', "\n";
} finally {
    $renderer->close();   // stops exactly the browser process this renderer started
}
