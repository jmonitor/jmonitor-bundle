<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Flush;

use Jmonitor\JmonitorBundle\Aggregation\Aggregate;
use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\HotKeys;
use Jmonitor\JmonitorBundle\Buffer\BufferInterface;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Recording\Recorder;
use Jmonitor\JmonitorBundle\Storage\StorageInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class Flusher
{
    public const EXIT_FLOOR_SECONDS = 1;

    private ?\Throwable $lastFailure = null;
    private bool $bookkeepingFailureLogged = false;
    private bool $measureFailureLogged = false;
    private bool $stored = false;

    public function __construct(
        private readonly BufferInterface $buffer,
        private readonly Aggregator $aggregator,
        private readonly StorageInterface $storage,
        private readonly FlushLock $lock,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
        private readonly int $purgeIntervalSeconds = 300,
        private readonly ?HotKeys $hotKeys = null,
        private readonly ?Recorder $recorder = null,
        private readonly ?LabelSync $labels = null,
        private readonly ?FlushFailures $failures = null,
        private readonly ?ServerMeasure $server = null,
    ) {}

    public function flushIfDue(): bool
    {
        if (!$this->lock->isDue()) {
            return false;
        }

        return $this->run();
    }

    public function flush(): bool
    {
        return $this->run();
    }

    public function flushOnExit(): bool
    {
        if ($this->recorder !== null && !$this->recorder->hasWritten()) {
            return false;
        }

        try {
            $due = $this->lock->isDue(self::EXIT_FLOOR_SECONDS);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }

        return $due && $this->run(includeCurrent: true);
    }

    public function lastFailure(): ?\Throwable
    {
        return $this->lastFailure;
    }

    private function run(bool $includeCurrent = false): bool
    {
        $this->lastFailure = null;
        $this->stored = false;
        $acquired = false;
        $this->recorder?->pause();

        try {
            try {
                $acquired = $this->lock->acquire();
                if (!$acquired) {
                    return false;
                }

                $measures = $this->measures();
                // The buffer hands a backlog in several batches: the measures of the server go with the first one only.
                $this->buffer->drain(function (iterable $entries, ?callable $read = null) use (&$measures): void {
                    $batch = $measures ?? [];
                    $measures = null;
                    $this->store($entries, $batch, $read);
                }, $includeCurrent);
                if ($measures !== null && $measures !== []) {
                    $this->store([], $measures);
                }
                $this->purgeIfDue();
            } finally {
                if ($acquired) {
                    $this->pruneLabels();
                }
                $this->hotKeys?->reset();
                $this->lock->release();
            }

            if ($this->stored) {
                $this->logRecovery();
            }

            return true;
        } catch (\Throwable $e) {
            return $this->fail($e);
        } finally {
            $this->recorder?->resume();
        }
    }

    private function fail(\Throwable $e): bool
    {
        $this->lastFailure = $e;
        $line = $this->failures === null ? FlushFailures::first($e) : $this->failures->failed($e);
        if ($line !== null) {
            $this->logger?->error($line, ['exception' => $e]);
        }

        return false;
    }

    private function logRecovery(): void
    {
        $line = $this->failures?->recovered();
        if ($line === null) {
            return;
        }

        try {
            $this->logger?->notice($line);
        } catch (\Throwable) {
        }
    }

    /**
     * @return list<Aggregate>
     */
    private function measures(): array
    {
        if ($this->server === null) {
            return [];
        }

        try {
            return $this->aggregator->measures($this->server->take(), $this->server->key(), $this->clock->now()->getTimestamp());
        } catch (\Throwable $e) {
            if (!$this->measureFailureLogged) {
                $this->measureFailureLogged = true;
                $this->logger?->error('JMonitor could not measure the server: ' . $e->getMessage(), ['exception' => $e]);
            }

            return [];
        }
    }

    /**
     * @param iterable<Entry>        $entries
     * @param list<Aggregate>        $measures
     * @param (callable(): void)|null $read     tells the buffer the entries are read through, before the database is written to
     */
    private function store(iterable $entries, array $measures, ?callable $read = null): void
    {
        if ($this->storage->prepare()) {
            $this->forgetStoredLabels();
        }
        $aggregates = [...$this->aggregator->aggregate($entries), ...$measures];
        if ($read !== null) {
            $read();
        }
        $now = $this->clock->now()->getTimestamp();
        $labels = $this->labels?->labelsFor($aggregates, $now) ?? [];
        $this->storage->store($aggregates, $now, $labels);
        $this->stored = $this->stored || $aggregates !== [];

        $this->confirmLabels($labels, $now);

        try {
            $this->hotKeys?->commit();
        } catch (\Throwable $e) {
            $this->logBookkeepingFailure($e);
        }
    }

    /**
     * @param array<string, ?string> $labels
     */
    private function confirmLabels(array $labels, int $now): void
    {
        try {
            $this->labels?->confirm($labels, $now);
        } catch (\Throwable $e) {
            $this->logBookkeepingFailure($e);
        }
    }

    private function pruneLabels(): void
    {
        try {
            $this->labels?->prune($this->clock->now()->getTimestamp());
        } catch (\Throwable $e) {
            $this->logBookkeepingFailure($e);
        }
    }

    private function forgetStoredLabels(): void
    {
        try {
            $this->labels?->forgetStored();
        } catch (\Throwable $e) {
            $this->logBookkeepingFailure($e);
        }
    }

    private function logBookkeepingFailure(\Throwable $e): void
    {
        if ($this->bookkeepingFailureLogged) {
            return;
        }

        $this->bookkeepingFailureLogged = true;
        $this->logger?->error('JMonitor could not update its bookkeeping after a flush: ' . $e->getMessage(), ['exception' => $e]);
    }

    private function purgeIfDue(): void
    {
        if (!$this->lock->isPurgeDue($this->purgeIntervalSeconds)) {
            return;
        }

        $this->storage->purge($this->clock->now()->getTimestamp());
        $this->lock->markPurged();
    }
}
