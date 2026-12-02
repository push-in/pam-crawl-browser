<?php

/**
 * 04 - Infinite scroll: quotes.toscrape.com/scroll loads 10 more quotes from an API each
 *      time the page is scrolled to the bottom. ->scrollFullPage() keeps scrolling until
 *      the page stops growing (or a step limit), then the HTML is read.
 *      This loader compares scroll offsets with layout heights, so it needs Chrome:
 *      Lightpanda has no layout engine (heights are 0) and would stop at the first 10.
 *
 * Run:      pam examples/04-infinite-scroll.php
 * Expected: quotes found without scrolling (10) vs with scrolling (up to 100), the
 *           number of distinct authors and the time taken.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Crawl;

$url = 'https://quotes.toscrape.com/scroll';
$renderer = BrowserRenderer::chrome();   // headless; layout needed for scroll offsets
try {
    $started = microtime(true);
    $plain = Crawl::url($url)->browser($renderer)->waitFor('css:div.quote', 10)->get();
    printf("without scrolling: %3d quotes (%.1f s)\n", count($plain->select('div.quote')), microtime(true) - $started);

    $started = microtime(true);
    $page = Crawl::url($url)
        ->browser($renderer)
        ->waitFor('css:div.quote', 10)
        ->scrollFullPage(delay: 0.4, maxSteps: 15)   // wait 0.4 s after each step for the next batch
        ->get();

    $authors = array_unique(array_map(static fn ($el): string => trim($el->textContent ?? ''), $page->select('div.quote .author')));
    printf("with scrolling:    %3d quotes, %d distinct authors (%.1f s, %s)\n", count($page->select('div.quote')), count($authors),
        microtime(true) - $started, $page->response->artifacts['renderer'] ?? '?');
    echo "last quote: ", mb_strimwidth(trim($page->select('div.quote span.text')[count($page->select('div.quote')) - 1]->textContent ?? ''), 0, 90, '...'), "\n";
} finally {
    $renderer->close();
}
