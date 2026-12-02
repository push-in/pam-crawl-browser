<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Crawl\Browser\VirtualScrollMerger;
use PHPUnit\Framework\TestCase;

final class VirtualScrollMergerTest extends TestCase
{
    public function testClassify(): void
    {
        self::assertSame('same', VirtualScrollMerger::classify('<p>a</p>', '<p>a</p>'));
        self::assertSame('appended', VirtualScrollMerger::classify('<p>a</p>', '<p>a</p><p>b</p>'));
        self::assertSame('replaced', VirtualScrollMerger::classify('<p>a</p><p>b</p>', '<p>b</p><p>c</p>'));
    }

    public function testMergeKeepsUniqueItemsInOrderAndDropsSpacers(): void
    {
        $merged = VirtualScrollMerger::merge([
            '<div style="height:0"></div><div class="row">Row 1</div><div class="row">Row 2</div>',
            '<div style="height:80px"></div><div class="row">Row 2</div><div class="row">ROW  3!</div>',
            '<div class="row">Row 3</div><div class="row"><img src="a.png"></div><div class="row"><img src="a.png"></div>',
        ]);
        self::assertSame(4, $merged['unique']);
        self::assertStringContainsString('Row 1', $merged['html']);
        self::assertStringContainsString('ROW  3!', $merged['html']);
        self::assertStringNotContainsString('height', $merged['html']);
        self::assertLessThan(strpos($merged['html'], 'Row 2'), strpos($merged['html'], 'Row 1'));
        self::assertSame(1, substr_count($merged['html'], 'a.png'));
    }

    public function testNormalizeIgnoresCaseSpacesAndSymbols(): void
    {
        self::assertSame('caféno1', VirtualScrollMerger::normalize("  Café — No. 1 \n"));
    }

    public function testStepsAndFinish(): void
    {
        $m = new VirtualScrollMerger();
        self::assertSame('appended', $m->step('<p>1</p>', '<p>1</p><p>2</p>'));
        self::assertFalse($m->replaced());
        self::assertSame(['html' => '<p>1</p><p>2</p>', 'unique' => 0, 'chunks' => 0], $m->finish('<p>1</p><p>2</p>'));

        $m = new VirtualScrollMerger();
        $m->step('<p>1</p><p>2</p>', '<p>3</p><p>4</p>');
        $m->step('<p>3</p><p>4</p>', '<p>5</p>');
        self::assertTrue($m->replaced());
        $out = $m->finish('<p>5</p>');
        self::assertSame(5, $out['unique']);
        self::assertSame(3, $out['chunks']);
        self::assertSame("<p>1</p>\n<p>2</p>\n<p>3</p>\n<p>4</p>\n<p>5</p>", $out['html']);
    }
}
