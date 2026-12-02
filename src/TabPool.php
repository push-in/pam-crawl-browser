<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

/**
 * Bounded pool of tabs for one engine: reuse idle tabs, open new ones up to
 * $max, recycle a tab after $recycleAfter pages or when it misbehaved.
 *
 * @template T of object
 */
final class TabPool
{
    /** @var list<T> */
    private array $idle = [];
    /** @var array<int, T> */
    private array $busy = [];
    /** @var array<int, int> pages served, by spl id */
    private array $uses = [];

    /**
     * @param \Closure(): T $open
     * @param \Closure(T): void $close
     */
    public function __construct(
        public readonly int $max,
        private readonly \Closure $open,
        private readonly \Closure $close,
        public readonly int $recycleAfter = 50,
    ) {
    }

    /** @return T|null an idle or new tab, null when all $max tabs are busy */
    public function acquire(): ?object
    {
        $tab = array_pop($this->idle);
        if ($tab === null) {
            if (count($this->busy) >= max(1, $this->max)) {
                return null;
            }
            $tab = ($this->open)();
            $this->uses[spl_object_id($tab)] = 0;
        }
        $this->busy[spl_object_id($tab)] = $tab;
        return $tab;
    }

    /** @param T $tab */
    public function release(object $tab, bool $healthy = true): void
    {
        $id = spl_object_id($tab);
        if (!isset($this->busy[$id])) {
            return;
        }
        unset($this->busy[$id]);
        $uses = ($this->uses[$id] ?? 0) + 1;
        if (!$healthy || $uses >= $this->recycleAfter) {
            unset($this->uses[$id]);
            ($this->close)($tab);
            return;
        }
        $this->uses[$id] = $uses;
        $this->idle[] = $tab;
    }

    /**
     * Take a busy tab out of the pool (it becomes a session tab).
     *
     * @param T $tab
     */
    public function detach(object $tab): void
    {
        $id = spl_object_id($tab);
        unset($this->busy[$id], $this->uses[$id]);
    }

    public function busy(): int
    {
        return count($this->busy);
    }

    public function idle(): int
    {
        return count($this->idle);
    }

    public function close(): void
    {
        foreach ([...$this->idle, ...array_values($this->busy)] as $tab) {
            try {
                ($this->close)($tab);
            } catch (\Throwable) {
                // keep closing the others
            }
        }
        $this->idle = $this->busy = $this->uses = [];
    }
}
