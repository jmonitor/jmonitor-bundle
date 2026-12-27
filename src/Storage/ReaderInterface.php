<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimelines;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;

interface ReaderInterface
{
    public function read(ReportQuery $query): Report;

    /**
     * @param list<string> $keys
     *
     * @return array<string, string> key => label, without the keys that have none
     */
    public function labels(array $keys): array;

    /**
     * A type without data in the period is in neither list of the totals.
     *
     * @param non-empty-list<string> $metricTypes
     * @param list<string>           $keyed       those of $metricTypes also wanted key by key
     *
     * @throws \InvalidArgumentException when a type of $keyed is not in $metricTypes
     */
    public function totals(Period $period, int $now, array $metricTypes, array $keyed = []): Totals;

    /**
     * The average of each bucket of the period for one key, null where the bucket has no entry.
     *
     * @param non-empty-list<string> $metricTypes
     * @param int                    $others      how many other keys come along at most, those measured last
     *
     * @return array<string, Series> metric type => its averages
     */
    public function averages(Period $period, int $now, array $metricTypes, string $key, int $others = 0): array;

    /**
     * What each bucket of the period holds of metric types, over every key.
     *
     * @param non-empty-list<string> $metricTypes
     */
    public function timeline(Period $period, int $now, array $metricTypes): Timeline;

    /**
     * What each bucket of the period counts of metric types, key by key.
     *
     * @param non-empty-list<string> $metricTypes
     * @param list<string>           $hashes      the only keys read, every key when empty
     */
    public function keyTimelines(Period $period, int $now, array $metricTypes, array $hashes = []): KeyTimelines;

    /**
     * How many keys each bucket of the period holds of a metric type, the key that holds the rest left out.
     */
    public function keyCounts(Period $period, int $now, string $metricType): Series;

    /**
     * The totals of metric types over the stretch as long as the period that ended before it started, read in the
     * buckets of the next period: it ends up to one of those buckets before the period starts.
     *
     * @param non-empty-list<string> $metricTypes
     *
     * @return ?Totals null when those buckets do not cut such a stretch, or when nothing was stored before it started
     */
    public function before(Period $period, int $now, array $metricTypes): ?Totals;

    /**
     * Which keys of a metric type were stored before the period started, as far back as the longer periods go.
     *
     * @param list<string> $hashes the keys asked about
     *
     * @return ?list<string> those that were, null when it cannot be told: no longer period was stored before it started, or the key that holds the rest was
     */
    public function seenBefore(Period $period, int $now, string $metricType, array $hashes): ?array;
}
