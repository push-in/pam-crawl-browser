<?php

/**
 * 03 - Run JavaScript in the page and wait for content: ->waitFor() polls a CSS (or JS)
 *      condition, ->js() runs after it and its return values land in $page->jsResults.
 *      quotes.toscrape.com/js-delayed/ inserts its quotes only after a 10 s timer.
 *
 * Run:      pam examples/03-js-and-wait-for.php
 * Expected: the wait time (about 10 s), the values returned by three scripts (quote
 *           count, authors, page title) and the first quotes from the rendered HTML.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Crawl;

$renderer = BrowserRenderer::lightpanda();
try {
    $started = microtime(true);
    $page = Crawl::url('https://quotes.toscrape.com/js-delayed/')
        ->browser($renderer)
        ->waitFor('css:div.quote', timeout: 20)          // or 'js:() => document.querySelectorAll(".quote").length >= 10'
        ->js(
            'return document.querySelectorAll("div.quote").length',
            'return [...new Set([...document.querySelectorAll(".author")].map(a => a.textContent))].slice(0, 5)',
            'document.title = "Rendered: " + document.title; return document.title',
        )
        ->get();

    printf("%d %s, ready after %.1f s (%s)\n\n", $page->status, $page->url, microtime(true) - $started, $page->response->artifacts['renderer'] ?? '?');
    foreach ($page->jsResults as $i => $result) {
        printf("js #%d -> %s\n", $i + 1, json_encode($result, JSON_UNESCAPED_UNICODE));
    }

    echo "\n";
    foreach (array_slice($page->select('div.quote span.text'), 0, 3) as $quote) {
        echo '  ', mb_strimwidth(trim($quote->textContent ?? ''), 0, 100, '...'), "\n";
    }
} finally {
    $renderer->close();
}
