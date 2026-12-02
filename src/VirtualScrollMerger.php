<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Dom\HTMLDocument;
use Pam\Crawl\Html\Dom;

/**
 * crawl4ai virtual scroll: classify each scroll step (no change / items
 * appended / items replaced), keep the chunks that were replaced, and merge
 * their children uniquely by normalized text.
 */
final class VirtualScrollMerger
{
    public const string SAME = 'same';
    public const string APPENDED = 'appended';
    public const string REPLACED = 'replaced';

    /** @var list<string> */
    private array $chunks = [];

    public static function classify(string $previous, string $current): string
    {
        if ($current === $previous) {
            return self::SAME;
        }
        return str_starts_with($current, $previous) ? self::APPENDED : self::REPLACED;
    }

    /** Record one step; returns the classification. */
    public function step(string $previous, string $current): string
    {
        $kind = self::classify($previous, $current);
        if ($kind === self::REPLACED) {
            $this->chunks[] = $previous;
        }
        return $kind;
    }

    /** Whether any recycling happened (so the container must be rewritten). */
    public function replaced(): bool
    {
        return $this->chunks !== [];
    }

    /**
     * Merge the recorded chunks plus the final container HTML.
     *
     * @return array{html: string, unique: int, chunks: int}
     */
    public function finish(string $finalHtml): array
    {
        if ($this->chunks === []) {
            return ['html' => $finalHtml, 'unique' => 0, 'chunks' => 0];
        }
        $chunks = [...$this->chunks, $finalHtml];
        $merged = self::merge($chunks);

        return ['html' => $merged['html'], 'unique' => $merged['unique'], 'chunks' => count($chunks)];
    }

    /**
     * Unique top-level elements across chunks, deduplicated by normalized text
     * (lower-cased, spaces and symbols removed), in first-seen order. Elements
     * without text or media (spacers) are dropped.
     *
     * @param list<string> $chunks
     * @return array{html: string, unique: int}
     */
    public static function merge(array $chunks): array
    {
        $seen = [];
        $out = [];
        foreach ($chunks as $chunk) {
            $doc = HTMLDocument::createFromString('<!doctype html><html><body><div id="pam-vs">'.$chunk.'</div></body></html>', LIBXML_NOERROR);
            $root = $doc->getElementById('pam-vs');
            if ($root === null) {
                continue;
            }
            // firstElementChild/nextElementSibling: Element::$children only exists on PHP >= 8.5
            for ($element = $root->firstElementChild; $element !== null; $element = $element->nextElementSibling) {
                $text = self::normalize($element->textContent ?? '');
                if ($text === '') {
                    if ($element->querySelector('img, video, picture, svg, canvas, iframe') === null && !in_array(strtolower($element->localName), ['img', 'video', 'picture', 'svg', 'canvas', 'iframe'], true)) {
                        continue;
                    }
                    $key = 'h:'.md5(Dom::outerHtml($element));
                } else {
                    $key = 't:'.$text;
                }
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = Dom::outerHtml($element);
            }
        }

        return ['html' => implode("\n", $out), 'unique' => count($out)];
    }

    public static function normalize(string $text): string
    {
        return (string) preg_replace('/[\s\W_]+/u', '', mb_strtolower($text));
    }
}
