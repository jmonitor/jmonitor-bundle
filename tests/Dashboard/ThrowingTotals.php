<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimelines;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;

/** A storage that fails whatever it is asked. */
final class ThrowingTotals implements ReaderInterface
{
    public int $calls = 0;

    public function __construct(private readonly \Throwable $failure) {}

    public function read(ReportQuery $query): Report
    {
        throw $this->failure;
    }

    public function labels(array $keys): array
    {
        throw $this->failure;
    }

    public function totals(Period $period, int $now, array $metricTypes, array $keyed = []): Totals
    {
        ++$this->calls;

        throw $this->failure;
    }

    public function averages(Period $period, int $now, array $metricTypes, string $key, int $others = 0): array
    {
        throw $this->failure;
    }

    public function timeline(Period $period, int $now, array $metricTypes): Timeline
    {
        throw $this->failure;
    }

    public function keyTimelines(Period $period, int $now, array $metricTypes, array $hashes = []): KeyTimelines
    {
        throw $this->failure;
    }

    public function keyCounts(Period $period, int $now, string $metricType): Series
    {
        throw $this->failure;
    }

    public function before(Period $period, int $now, array $metricTypes): ?Totals
    {
        throw $this->failure;
    }

    public function seenBefore(Period $period, int $now, string $metricType, array $hashes): ?array
    {
        throw $this->failure;
    }
}
