<?php

/**
 * 06 - Lightpanda vs Chrome: render the same client-side pages with each engine and
 *      compare wall time and the memory (PSS) of the browser processes this script started.
 *
 * Run:      pam examples/06-lightpanda-vs-chrome.php
 * Expected: one line per engine: pages rendered, quotes found, launch + render time and
 *           browser memory (Linux /proc; "n/a" elsewhere). Lightpanda is usually several
 *           times lighter. Lightpanda is looked up at ~/.local/share/pam-crawl/bin/lightpanda,
 *           on PATH or in PAM_CRAWL_LIGHTPANDA; Chrome at the usual locations or PAM_CRAWL_CHROME.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Browser\BrowserConfig;
use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Crawl;

$urls = array_map(static fn (int $n): string => "https://quotes.toscrape.com/js/page/{$n}/", range(1, 4));

foreach (['lightpanda', 'chrome'] as $engine) {
    $config = new BrowserConfig(tabs: 4);
    $renderer = $engine === 'chrome' ? BrowserRenderer::chrome($config) : BrowserRenderer::lightpanda($config);
    try {
        $started = microtime(true);
        $quotes = $pages = 0;
        $peak = 0;
        foreach (Crawl::urls($urls)->browser($renderer)->concurrency(4)->stream() as $page) {
            $pages += $page->ok ? 1 : 0;
            $quotes += count($page->select('div.quote'));
            $peak = max($peak, browserPss());   // sampled while the browser is up
        }
        printf("%-10s %d/%d pages, %2d quotes, %.2f s (launch included), browser memory %s\n",
            $engine, $pages, count($urls), $quotes, microtime(true) - $started, $peak > 0 ? sprintf('%.0f MB PSS', $peak / 1024) : 'n/a');
    } catch (\Throwable $e) {
        printf("%-10s unavailable: %s\n", $engine, $e->getMessage());
    } finally {
        $renderer->close();
    }
}

/** Total PSS (KB) of all descendants of this PHP process, i.e. the browsers it launched (Linux only). */
function browserPss(): int
{
    if (!is_dir('/proc/self')) {
        return 0;
    }
    $children = [];
    foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
        $line = @file_get_contents($stat);
        if ($line !== false && preg_match('/^(\d+) \(.*\) \S (\d+)/s', $line, $m)) {
            $children[(int) $m[2]][] = (int) $m[1];
        }
    }
    $total = 0;
    $queue = $children[getmypid()] ?? [];
    while ($queue !== []) {
        $pid = array_pop($queue);
        array_push($queue, ...($children[$pid] ?? []));
        $rollup = @file_get_contents("/proc/{$pid}/smaps_rollup");
        if ($rollup !== false && preg_match('/^Pss:\s+(\d+)/m', $rollup, $m)) {
            $total += (int) $m[1];
        }
    }
    return $total;
}
