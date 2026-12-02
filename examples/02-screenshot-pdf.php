<?php

/**
 * 02 - Always render in a browser and capture a full-page screenshot (PNG) and a PDF.
 *      Pixels need Chrome; the renderer routes these requests to headless Chrome.
 *
 * Run:      pam examples/02-screenshot-pdf.php
 * Expected: the PNG and PDF paths (in the system temp directory) with their sizes,
 *           the PNG dimensions, and the PDF page count read back with the core's parser.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Browser\BrowserRenderer;
use Pam\Crawl\Crawl;
use Pam\Crawl\Pdf\PdfDocument;

$out = sys_get_temp_dir().'/pam-crawl-browser-examples';
is_dir($out) || mkdir($out, 0o775, true);

$renderer = BrowserRenderer::chrome();   // headless, GPU-accelerated when available
try {
    $started = microtime(true);
    $page = Crawl::url('https://books.toscrape.com/')
        ->browser($renderer)                // RenderMode::Always
        ->viewport(1280, 800)
        ->screenshot(fullPage: true)
        ->capturePdf()
        ->get();

    if ($page->screenshot === null || $page->pdfBytes === null) {
        exit("capture failed: {$page->status} ".($page->error ?? 'no artifacts')."\n");
    }
    file_put_contents($png = "$out/books.png", $page->screenshot);
    file_put_contents($pdf = "$out/books.pdf", $page->pdfBytes);

    [$width, $height] = getimagesizefromstring($page->screenshot) ?: [0, 0];
    printf("%d %s rendered by %s in %.1f s\n", $page->status, $page->meta->title, $page->response->artifacts['renderer'], microtime(true) - $started);
    printf("screenshot  %s  %4d KB  %dx%d px\n", $png, filesize($png) / 1024, $width, $height);
    printf("pdf         %s  %4d KB  %s pages\n", $pdf, filesize($pdf) / 1024, PdfDocument::fromString($page->pdfBytes)->info()['pages'] ?? '?');
} finally {
    $renderer->close();
}
