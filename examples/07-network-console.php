<?php

/**
 * 07 - Capture what the page did: network requests/responses (optionally with bodies)
 *      and console messages, like crawl4ai capture_network_requests / capture_console_messages.
 *      quotes.toscrape.com/scroll loads its quotes from a JSON API, which shows up here.
 *
 * Run:      pam examples/07-network-console.php
 * Expected: the captured requests grouped by type, the JSON API call with a snippet of its
 *           response body, and the console messages (one is logged by an injected script).
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Crawl;

$renderer = BrowserRenderer::chrome();
try {
    $page = Crawl::url('https://quotes.toscrape.com/scroll')
        ->browser($renderer)
        ->captureNetwork()
        ->captureConsole()
        ->renderOptions(fn ($o) => $o->with(['extra' => $o->extra + ['networkBodies' => true, 'networkBodyMaxBytes' => 4096]]))
        ->waitFor('css:div.quote', 10)
        ->js('console.warn("quotes on the page:", document.querySelectorAll(".quote").length); return true')
        ->get();

    $byEvent = [];
    foreach ($page->network as $entry) {
        $event = is_array($entry) ? (string) ($entry['event_type'] ?? $entry['type'] ?? '?') : '?';
        $byEvent[$event] = ($byEvent[$event] ?? 0) + 1;
    }
    printf("%d network events: %s\n\n", count($page->network), json_encode($byEvent));

    foreach ($page->network as $entry) {
        if (is_array($entry) && ($entry['event_type'] ?? '') === 'response') {
            printf("  %3s  %-24s %s\n", $entry['status'] ?? '?', mb_strimwidth((string) ($entry['mime_type'] ?? $entry['headers']['content-type'] ?? ''), 0, 24, '...'),
                mb_strimwidth((string) ($entry['url'] ?? ''), 0, 80, '...'));
            if (str_contains((string) ($entry['url'] ?? ''), '/api/')) {
                echo "       body: ", mb_strimwidth(preg_replace('/\s+/', ' ', (string) ($entry['body'] ?? '(none)')) ?? '', 0, 100, '...'), "\n";
            }
        }
    }

    echo "\n", count($page->console), " console messages:\n";
    foreach ($page->console as $message) {
        printf("  [%s] %s\n", is_array($message) ? ($message['type'] ?? '?') : '?', mb_strimwidth(is_array($message) ? (string) ($message['text'] ?? '') : (string) json_encode($message), 0, 90, '...'));
    }
} finally {
    $renderer->close();
}
