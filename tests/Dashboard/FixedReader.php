<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimelines;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\OtherSeries;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;

final class FixedReader implements ReaderInterface
{
    /** @var list<ReportQuery> */
    public array $queries = [];

    /** @var list<list<string>> */
    public array $labelRequests = [];

    /** @var list<array{Period, int, list<string>}> */
    public array $totalRequests = [];

    /** @var list<list<string>> */
    public array $keyedRequests = [];

    /** @var list<array{Period, int, list<string>, string, int}> */
    public array $averageRequests = [];

    /** @var array<string, list<OtherSeries>> metric type => the series of the other keys */
    public array $otherAverages = [];

    /** @var array<string, list<?float>> metric type => the averages of its buckets */
    public array $averages = [];

    /** @var list<array{Period, int, list<string>}> */
    public array $timelineRequests = [];

    /** @var array<string, array<int, MetricValue>> metric type => rank of the bucket => its value */
    public array $timeline = [];

    /** @var list<array{Period, int, list<string>, list<string>}> */
    public array $keyTimelineRequests = [];

    /** @var array<string, list<KeyTimeline>> metric type => its keys */
    public array $keyTimelines = [];

    /** @var list<array{Period, int, string}> */
    public array $keyCountRequests = [];

    /** @var array<string, list<int>> metric type => how many keys each bucket holds */
    public array $keyCounts = [];

    /** @var list<array{Period, int, list<string>}> */
    public array $beforeRequests = [];

    /** @var ?array<string, MetricValue> metric type => its total over the stretch before the period, null when it is not known */
    public ?array $before = null;

    /** @var list<array{Period, int, string, list<string>}> */
    public array $seenRequests = [];

    /** @var ?list<string> the hashes seen before the period, null when it is not known */
    public ?array $seen = null;

    /**
     * @param Report|\Closure(ReportQuery): Report       $report
     * @param array<string, string>                     $labels    key => label
     * @param array<string, MetricValue>                $totals    metric type => total
     * @param array<string, array<string, MetricValue>> $keyTotals metric type => key hash => total
     */
    public function __construct(
        private readonly Report|\Closure $report = new Report(),
        private readonly array $labels = [],
        private readonly array $totals = [],
        private readonly array $keyTotals = [],
    ) {}

    public function read(ReportQuery $query): Report
    {
        $this->queries[] = $query;

        return $this->report instanceof \Closure ? ($this->report)($query) : $this->report;
    }

    public function labels(array $keys): array
    {
        $this->labelRequests[] = $keys;

        return array_intersect_key($this->labels, array_flip($keys));
    }

    public function totals(Period $period, int $now, array $metricTypes, array $keyed = []): Totals
    {
        $this->totalRequests[] = [$period, $now, $metricTypes];
        $this->keyedRequests[] = $keyed;

        return new Totals(array_intersect_key($this->totals, array_flip($metricTypes)), array_intersect_key($this->keyTotals, array_flip($keyed)));
    }

    public function averages(Period $period, int $now, array $metricTypes, string $key, int $others = 0): array
    {
        $this->averageRequests[] = [$period, $now, $metricTypes, $key, $others];

        return array_map(fn(string $type): Series => new Series($this->averages[$type] ?? array_fill(0, 60, null), $period->bucketFor($now), $period->bucketSeconds(), \array_slice($this->otherAverages[$type] ?? [], 0, $others)), array_combine($metricTypes, $metricTypes));
    }

    public function timeline(Period $period, int $now, array $metricTypes): Timeline
    {
        $this->timelineRequests[] = [$period, $now, $metricTypes];

        return new Timeline(array_intersect_key($this->timeline, array_flip($metricTypes)), $period->bucketFor($now), $period->bucketSeconds(), 60);
    }

    public function keyTimelines(Period $period, int $now, array $metricTypes, array $hashes = []): KeyTimelines
    {
        $this->keyTimelineRequests[] = [$period, $now, $metricTypes, $hashes];
        $keys = array_intersect_key($this->keyTimelines, array_flip($metricTypes));

        if ($hashes !== []) {
            $keys = array_map(static fn(array $timelines): array => array_values(array_filter($timelines, static fn(KeyTimeline $timeline): bool => \in_array($timeline->hash, $hashes, true))), $keys);
        }

        return new KeyTimelines($keys, $period->bucketFor($now), $period->bucketSeconds(), 60);
    }

    public function keyCounts(Period $period, int $now, string $metricType): Series
    {
        $this->keyCountRequests[] = [$period, $now, $metricType];

        return new Series($this->keyCounts[$metricType] ?? array_fill(0, 60, 0), $period->bucketFor($now), $period->bucketSeconds());
    }

    public function before(Period $period, int $now, array $metricTypes): ?Totals
    {
        $this->beforeRequests[] = [$period, $now, $metricTypes];

        return $this->before === null ? null : new Totals(array_intersect_key($this->before, array_flip($metricTypes)));
    }

    public function seenBefore(Period $period, int $now, string $metricType, array $hashes): ?array
    {
        $this->seenRequests[] = [$period, $now, $metricType, $hashes];

        return $this->seen === null ? null : array_values(array_intersect($this->seen, $hashes));
    }
}
