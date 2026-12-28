<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimelines;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/** The reader of one display: a report, totals, averages or a timeline asked twice are read once, and a read that threw is remembered. */
final class DisplayReader implements ReaderInterface
{
    /** @var array<string, Report> */
    private array $reports = [];

    /** @var array<string, Totals> */
    private array $totals = [];

    /** @var array<string, array<string, Series>> */
    private array $averages = [];

    /** @var array<string, Timeline> */
    private array $timelines = [];

    private bool $failed = false;

    public function __construct(private readonly ReaderInterface $reader) {}

    public function read(ReportQuery $query): Report
    {
        return $this->reports[serialize($query)] ??= $this->guarded(fn(): Report => $this->reader->read($query));
    }

    public function labels(array $keys): array
    {
        return $this->guarded(fn(): array => $this->reader->labels($keys));
    }

    public function totals(Period $period, int $now, array $metricTypes, array $keyed = []): Totals
    {
        return $this->totals[serialize([$period, $now, $metricTypes, $keyed])] ??= $this->guarded(fn(): Totals => $this->reader->totals($period, $now, $metricTypes, $keyed));
    }

    public function averages(Period $period, int $now, array $metricTypes, string $key, int $others = 0): array
    {
        return $this->averages[serialize([$period, $now, $metricTypes, $key, $others])] ??= $this->guarded(fn(): array => $this->reader->averages($period, $now, $metricTypes, $key, $others));
    }

    public function timeline(Period $period, int $now, array $metricTypes): Timeline
    {
        return $this->timelines[serialize([$period, $now, $metricTypes])] ??= $this->guarded(fn(): Timeline => $this->reader->timeline($period, $now, $metricTypes));
    }

    public function keyTimelines(Period $period, int $now, array $metricTypes, array $hashes = []): KeyTimelines
    {
        return $this->guarded(fn(): KeyTimelines => $this->reader->keyTimelines($period, $now, $metricTypes, $hashes));
    }

    public function keyCounts(Period $period, int $now, string $metricType): Series
    {
        return $this->guarded(fn(): Series => $this->reader->keyCounts($period, $now, $metricType));
    }

    public function before(Period $period, int $now, array $metricTypes): ?Totals
    {
        return $this->guarded(fn(): ?Totals => $this->reader->before($period, $now, $metricTypes));
    }

    public function seenBefore(Period $period, int $now, string $metricType, array $hashes): ?array
    {
        return $this->guarded(fn(): ?array => $this->reader->seenBefore($period, $now, $metricType, $hashes));
    }

    public function failed(): bool
    {
        return $this->failed;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    private function guarded(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            $this->failed = true;

            throw $e;
        }
    }
}
