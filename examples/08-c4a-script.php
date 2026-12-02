<?php

/**
 * 08 - C4A-Script driving a real page: procedures, REPEAT, IF/EXISTS, WAIT and EVAL,
 *      compiled to JavaScript by the core and executed in the headless browser.
 *      The script scrolls an infinite feed four times, then marks the page if enough
 *      quotes arrived.
 *
 * Run:      pam examples/08-c4a-script.php
 * Expected: the script is valid, the page ends with about 50 quotes instead of 10, and
 *           the marker set by EVAL is visible in the final HTML.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Crawl;
use Pam\Crawl\Script\C4a;

$script = <<<'C4A'
    # wait for the first batch, load four more, then mark the page
    WAIT `.quote` 10
    PROC load_more
      SCROLL DOWN 5000
      WAIT 1
    ENDPROC
    REPEAT (load_more, 4)
    IF (EXISTS `.quote:nth-of-type(30)`) THEN EVAL `document.body.dataset.feed = 'loaded'`
    C4A;

$check = C4a::validate($script);
echo "script valid: ", $check->valid ? 'yes' : 'no', "\n";

// Scrolling a feed needs real layout, so Chrome; plain DOM scripts also run on Lightpanda.
$renderer = BrowserRenderer::chrome();
try {
    $started = microtime(true);
    $page = Crawl::url('https://quotes.toscrape.com/scroll')
        ->browser($renderer)
        ->script($script)                 // throws Script\CompileError with line/column details on mistakes
        ->get();

    printf("%d quotes after the script (%.1f s, %s)\n", count($page->select('div.quote')), microtime(true) - $started, $page->response->artifacts['renderer'] ?? '?');
    printf("marker from EVAL: data-feed=\"%s\"\n", $page->first('body')?->getAttribute('data-feed') ?? '(not set)');
    foreach ($page->response->artifacts['warnings'] ?? [] as $warning) {
        echo "warning: ", is_string($warning) ? $warning : json_encode($warning), "\n";
    }
} finally {
    $renderer->close();
}
