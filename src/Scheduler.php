<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

use Pam\Crawl\Browser\Exception\RenderTimeout;
use Pam\Crawl\Fetch\Response;

/**
 * Cooperative scheduler for RenderJob generators: each job runs until it
 * waits (yield), so many tabs progress on one PHP thread.
 *
 * @phpstan-type Item array{request: \Pam\Crawl\Fetch\Request, engine: string, attempt: int}
 */
final class Scheduler
{
    /** @var array<int, array{job: RenderJob, gen: \Generator<int, float, mixed, Response>, item: Item, wake: float, started: bool, deadline: float}> */
    private array $jobs = [];
    private int $next = 0;

    /** @param Item $item */
    public function start(RenderJob $job, array $item): void
    {
        $this->jobs[$this->next++] = ['job' => $job, 'gen' => $job->run(), 'item' => $item, 'wake' => 0.0, 'started' => false, 'deadline' => $job->deadline()];
    }

    public function active(): int
    {
        return count($this->jobs);
    }

    public function uses(Tab $tab): bool
    {
        foreach ($this->jobs as $entry) {
            if ($entry['job']->tab === $tab) {
                return true;
            }
        }
        return false;
    }

    /** Earliest time a job wants to resume. */
    public function nextWake(): float
    {
        $wake = INF;
        foreach ($this->jobs as $entry) {
            $wake = min($wake, $entry['wake']);
        }
        return $wake === INF ? microtime(true) : $wake;
    }

    /**
     * Resume every job that is due; returns finished ones.
     *
     * @return list<array{RenderJob, Item, ?Response, ?\Throwable}>
     */
    public function tick(): array
    {
        $done = [];
        $now = microtime(true);
        foreach ($this->jobs as $id => $entry) {
            if ($entry['wake'] > $now) {
                continue;
            }
            $gen = $entry['gen'];
            try {
                if ($now > $entry['deadline']) {
                    throw new RenderTimeout(sprintf('Render timed out for %s', $entry['item']['request']->url));
                }
                if ($entry['started']) {
                    $gen->send(null);
                } else {
                    $gen->current();
                    $this->jobs[$id]['started'] = true;
                }
                if ($gen->valid()) {
                    $delay = $gen->current();
                    $this->jobs[$id]['wake'] = microtime(true) + max(0.0, $delay);
                    continue;
                }
                $done[] = [$entry['job'], $entry['item'], $gen->getReturn(), null];
            } catch (\Throwable $e) {
                $done[] = [$entry['job'], $entry['item'], null, $e];
            }
            unset($this->jobs[$id]);
        }
        return $done;
    }

    /** @return list<RenderJob> jobs still running (their generators are dropped) */
    public function abandon(): array
    {
        $jobs = array_column($this->jobs, 'job');
        $this->jobs = [];
        return $jobs;
    }
}
