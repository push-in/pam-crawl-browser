<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Crawl\Browser\TabPool;
use PHPUnit\Framework\TestCase;

final class TabPoolTest extends TestCase
{
    /** @return array{TabPool<\stdClass>, PoolLog} */
    private static function pool(int $max, int $recycle = 50): array
    {
        $log = new PoolLog();
        $n = 0;
        $pool = new TabPool(
            $max,
            static function () use ($log, &$n): \stdClass {
                $tab = new \stdClass();
                $tab->id = ++$n;
                $log->lines[] = 'open '.$n;
                return $tab;
            },
            static function (\stdClass $tab) use ($log): void {
                $log->lines[] = 'close '.(is_int($tab->id) ? $tab->id : 0);
            },
            $recycle,
        );
        return [$pool, $log];
    }

    public function testBoundedAndReused(): void
    {
        [$pool, $log] = self::pool(2);
        $a = $pool->acquire();
        $b = $pool->acquire();
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertNull($pool->acquire(), 'all tabs busy');
        self::assertSame(2, $pool->busy());
        $pool->release($a);
        self::assertSame(1, $pool->idle());
        self::assertSame($a, $pool->acquire(), 'idle tab reused');
        self::assertSame(['open 1', 'open 2'], $log->lines);
    }

    public function testRecycleAndUnhealthy(): void
    {
        [$pool, $log] = self::pool(1, 2);
        $a = $pool->acquire();
        self::assertNotNull($a);
        $pool->release($a);
        $pool->release($pool->acquire() ?? $a); // second use reaches recycleAfter
        self::assertSame(['open 1', 'close 1'], $log->lines);
        $b = $pool->acquire();
        self::assertNotNull($b);
        $pool->release($b, false);
        self::assertSame(['open 1', 'close 1', 'open 2', 'close 2'], $log->lines);
        self::assertSame(0, $pool->idle() + $pool->busy());
    }

    public function testDetachAndClose(): void
    {
        [$pool, $log] = self::pool(2);
        $a = $pool->acquire();
        $b = $pool->acquire();
        self::assertNotNull($a);
        self::assertNotNull($b);
        $pool->detach($a);
        self::assertNotNull($pool->acquire(), 'a detached tab frees a slot');
        $pool->release($a); // not owned any more: ignored
        $pool->close();
        self::assertSame(['open 1', 'open 2', 'open 3', 'close 2', 'close 3'], $log->lines);
    }
}

final class PoolLog
{
    /** @var list<string> */
    public array $lines = [];
}
