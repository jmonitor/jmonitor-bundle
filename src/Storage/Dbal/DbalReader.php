<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimelines;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\OtherSeries;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;

final class DbalReader implements ReaderInterface
{
    private const SERIES_BUCKETS = 60;
    private const LABELS_PER_QUERY = 500;
    private const SORT_EXPRESSIONS = [
        'count' => 'SUM(CASE WHEN metric_type = ? THEN entry_count ELSE 0 END)',
        'sum' => 'SUM(CASE WHEN metric_type = ? THEN value_sum ELSE 0 END)',
        'max' => 'MAX(CASE WHEN metric_type = ? THEN value_max ELSE 0 END)',
        'avg' => 'COALESCE(SUM(CASE WHEN metric_type = ? THEN value_sum ELSE 0 END)'
            . ' / NULLIF(SUM(CASE WHEN metric_type = ? THEN entry_count ELSE 0 END), 0), 0)',
    ];

    public function __construct(private readonly Connection $connection) {}

    public function read(ReportQuery $query): Report
    {
        $otherHash = AggregatesTable::keyHash(Aggregator::OTHER);

        try {
            if ($query->family->isOpen()) {
                $hashes = $this->topKeys($query);
                $metrics = $this->metrics($query, [...$hashes, $otherHash]);
                [$totals, $keyCount] = $this->familyTotals($query);
            } else {
                $metrics = $this->metrics($query);
                $hashes = array_values(array_diff(array_map('strval', array_keys($metrics)), [$otherHash]));
                $keyCount = \count($hashes);
                $totals = self::sumKeys($metrics);
            }

            $series = $query->seriesMetric === null ? null : $this->series($query->period, $query->now, $query->seriesMetric);
        } catch (TableNotFoundException) {
            return new Report();
        }

        $labels = $this->labelsByHash(array_map('strval', array_keys($metrics)));
        $rows = [];
        foreach ($hashes as $hash) {
            $rows[] = new ReportRow($hash, $labels[$hash] ?? $hash, $labels[$hash] ?? null, $metrics[$hash] ?? []);
        }
        $other = isset($metrics[$otherHash]) ? new ReportRow($otherHash, Aggregator::OTHER, $labels[$otherHash] ?? null, $metrics[$otherHash]) : null;

        return new Report($rows, $other, $keyCount, $series, $totals);
    }

    public function labels(array $keys): array
    {
        $hashes = [];
        foreach ($keys as $key) {
            $hashes[AggregatesTable::keyHash($key)] = $key;
        }

        $labels = [];
        foreach ($this->labelsByHash(array_map('strval', array_keys($hashes))) as $hash => $label) {
            $labels[$hashes[$hash]] = $label;
        }

        return $labels;
    }

    public function totals(Period $period, int $now, array $metricTypes, array $keyed = []): Totals
    {
        // @phpstan-ignore identical.alwaysFalse (the type is only documented)
        if ($metricTypes === []) {
            throw new \InvalidArgumentException('The totals need at least one metric type.');
        }

        $metricTypes = array_values(array_unique($metricTypes));
        $keyed = array_values(array_unique($keyed));

        if (array_diff($keyed, $metricTypes) !== []) {
            throw new \InvalidArgumentException('Only an asked metric type can be read key by key.');
        }

        [$resolution, $since] = self::window($period, $now);
        $ordinary = array_values(array_diff($metricTypes, $keyed));

        if ($keyed === []) {
            $sql = self::totalsSelect('metric_type', \count($ordinary), 'metric_type');
            $params = [$resolution, $since, ...$ordinary];
        } else {
            $sql = self::totalsSelect('metric_type, key_hash', \count($keyed), 'metric_type, key_hash');
            $params = [$resolution, $since, ...$keyed];

            if ($ordinary !== []) {
                $sql = self::totalsSelect("metric_type, '' AS key_hash", \count($ordinary), 'metric_type') . ' UNION ALL ' . $sql;
                $params = [$resolution, $since, ...$ordinary, ...$params];
            }
        }

        try {
            $rows = $this->connection->fetchAllAssociative($sql, $params);
        } catch (TableNotFoundException) {
            return new Totals();
        }

        $byKey = array_flip($keyed);
        $otherHash = AggregatesTable::keyHash(Aggregator::OTHER);
        $types = [];
        $keys = [];

        foreach ($rows as $row) {
            $type = (string) $row['metric_type'];
            $value = new MetricValue((int) $row['entry_count'], (float) $row['value_sum'], (float) $row['value_max']);

            if (!isset($byKey[$type])) {
                $types[$type] = $value;

                continue;
            }

            $types[$type] = self::add($types[$type] ?? null, $value);

            if ((string) $row['key_hash'] !== $otherHash) {
                $keys[$type][(string) $row['key_hash']] = $value;
            }
        }

        return new Totals($types, $keys);
    }

    private static function totalsSelect(string $columns, int $typeCount, string $groupBy): string
    {
        return 'SELECT ' . $columns . ', SUM(entry_count) AS entry_count, SUM(value_sum) AS value_sum, MAX(value_max) AS value_max'
            . ' FROM ' . AggregatesTable::NAME . ' WHERE resolution = ? AND bucket > ? AND metric_type IN ('
            . implode(', ', array_fill(0, $typeCount, '?')) . ') GROUP BY ' . $groupBy;
    }

    /**
     * @return list<string> the hashes of the first keys of the weight metric, in the requested order on the sort
     *                      metrics, a key without one sorting as zero
     */
    private function topKeys(ReportQuery $query): array
    {
        [$resolution, $since] = self::window($query->period, $query->now);
        $weightMetric = $query->family->weightMetric();
        $direction = $query->descending ? ' DESC' : ' ASC';
        $metrics = [$weightMetric];
        $order = [];
        $orderParams = [];

        foreach ([[$query->sortMetric, $query->sortField], ...$query->then] as [$metric, $field]) {
            $order[] = self::SORT_EXPRESSIONS[$field] . $direction;
            array_push($orderParams, ...array_fill(0, substr_count(self::SORT_EXPRESSIONS[$field], '?'), $metric));
            $metrics[] = $metric;
        }

        if ($query->marked !== []) {
            $order[] = 'CASE WHEN key_hash IN (' . implode(', ', array_fill(0, \count($query->marked), '?')) . ') THEN 1 ELSE 0 END' . $direction;
            array_push($orderParams, ...array_map(AggregatesTable::keyHash(...), $query->marked));
        }

        if ($query->tie !== null) {
            [$metric, $field] = $query->tie;
            $order[] = self::SORT_EXPRESSIONS[$field] . ' DESC';
            array_push($orderParams, ...array_fill(0, substr_count(self::SORT_EXPRESSIONS[$field], '?'), $metric));
            $metrics[] = $metric;
        }

        $metrics = array_values(array_unique($metrics));
        $params = [$resolution, $since, ...$metrics, AggregatesTable::keyHash(Aggregator::OTHER), $weightMetric, ...$orderParams, $query->limit];

        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT key_hash FROM ' . AggregatesTable::NAME
            . ' WHERE resolution = ? AND bucket > ? AND metric_type IN (' . implode(', ', array_fill(0, \count($metrics), '?')) . ') AND key_hash <> ? GROUP BY key_hash'
            . ' HAVING SUM(CASE WHEN metric_type = ? THEN 1 ELSE 0 END) > 0'
            . ' ORDER BY ' . implode(', ', $order) . ', key_hash LIMIT ?',
            $params,
            [\count($params) - 1 => ParameterType::INTEGER],
        ));
    }

    /**
     * @param list<string>|null $hashes null for every key of the family
     *
     * @return array<string, array<string, MetricValue>> hash => metric type => value
     */
    private function metrics(ReportQuery $query, ?array $hashes = null): array
    {
        [$resolution, $since] = self::window($query->period, $query->now);
        $sql = 'SELECT key_hash, metric_type, SUM(entry_count) AS entry_count, SUM(value_sum) AS value_sum,'
            . ' MAX(value_max) AS value_max FROM ' . AggregatesTable::NAME
            . ' WHERE resolution = ? AND bucket > ? AND '
            . ($query->metrics === [] ? 'metric_type >= ? AND metric_type < ?' : 'metric_type IN (' . implode(', ', array_fill(0, \count($query->metrics), '?')) . ')');
        $params = [$resolution, $since, ...($query->metrics === [] ? AggregatesTable::familyBounds($query->family) : $query->metrics)];

        if ($hashes !== null) {
            $sql .= ' AND key_hash IN (' . implode(', ', array_fill(0, \count($hashes), '?')) . ')';
            array_push($params, ...$hashes);
        }

        $metrics = [];
        foreach ($this->connection->fetchAllAssociative($sql . ' GROUP BY key_hash, metric_type', $params) as $row) {
            $metrics[(string) $row['key_hash']][(string) $row['metric_type']] = new MetricValue(
                (int) $row['entry_count'],
                (float) $row['value_sum'],
                (float) $row['value_max'],
            );
        }

        return $metrics;
    }

    /**
     * @return array{array<string, MetricValue>, int} metric type => total over every key, and the number of keys
     *                                                of the weight metric
     */
    private function familyTotals(ReportQuery $query): array
    {
        [$resolution, $since] = self::window($query->period, $query->now);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT metric_type, SUM(entry_count) AS entry_count, SUM(value_sum) AS value_sum, MAX(value_max) AS value_max,'
            . ' (SELECT COUNT(DISTINCT key_hash) FROM ' . AggregatesTable::NAME
            . ' WHERE resolution = ? AND bucket > ? AND metric_type = ? AND key_hash <> ?) AS key_count FROM ' . AggregatesTable::NAME
            . ' WHERE resolution = ? AND bucket > ? AND metric_type >= ? AND metric_type < ? GROUP BY metric_type',
            [$resolution, $since, $query->family->weightMetric(), AggregatesTable::keyHash(Aggregator::OTHER), $resolution, $since, ...AggregatesTable::familyBounds($query->family)],
        );

        $totals = [];
        foreach ($rows as $row) {
            $totals[(string) $row['metric_type']] = new MetricValue((int) $row['entry_count'], (float) $row['value_sum'], (float) $row['value_max']);
        }

        return [$totals, (int) ($rows[0]['key_count'] ?? 0)];
    }

    /**
     * @param array<string, array<string, MetricValue>> $metrics hash => metric type => value
     *
     * @return array<string, MetricValue> metric type => total over every key
     */
    private static function sumKeys(array $metrics): array
    {
        $totals = [];
        foreach ($metrics as $values) {
            foreach ($values as $type => $value) {
                $totals[(string) $type] = self::add($totals[(string) $type] ?? null, $value);
            }
        }

        return $totals;
    }

    private static function add(?MetricValue $total, MetricValue $value): MetricValue
    {
        return $total === null ? $value : new MetricValue($total->count + $value->count, $total->sum + $value->sum, max($total->max, $value->max));
    }

    private function series(Period $period, int $now, string $metricType): Series
    {
        $size = $period->bucketSeconds();
        $current = $period->bucketFor($now);
        $series = array_fill(0, self::SERIES_BUCKETS, 0);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT bucket, SUM(entry_count) AS entry_count FROM ' . AggregatesTable::NAME
            . ' WHERE resolution = ? AND metric_type = ? AND bucket > ? GROUP BY bucket',
            [$size, $metricType, $current - $period->value],
        );

        foreach ($rows as $row) {
            $index = self::SERIES_BUCKETS - 1 - intdiv($current - (int) $row['bucket'], $size);
            if (isset($series[$index])) {
                $series[$index] += (int) $row['entry_count'];
            }
        }

        return new Series($series, $current, $size);
    }

    public function averages(Period $period, int $now, array $metricTypes, string $key, int $others = 0): array
    {
        [$size, $since] = self::window($period, $now);
        $current = $period->bucketFor($now);
        $hash = AggregatesTable::keyHash($key);

        try {
            $hashes = $others > 0 ? $this->latestKeys($size, $since, $current - $size, $metricTypes, $hash, $others) : [];
            $rows = $this->connection->fetchAllAssociative(
                'SELECT key_hash, metric_type, bucket, SUM(value_sum) AS value_sum, SUM(entry_count) AS entry_count FROM ' . AggregatesTable::NAME
                . ' WHERE resolution = ? AND metric_type IN (' . implode(', ', array_fill(0, \count($metricTypes), '?')) . ')'
                . ' AND bucket > ? AND key_hash IN (' . implode(', ', array_fill(0, \count($hashes) + 1, '?')) . ') GROUP BY key_hash, metric_type, bucket',
                [$size, ...$metricTypes, $since, $hash, ...$hashes],
            );
        } catch (TableNotFoundException) {
            $hashes = [];
            $rows = [];
        }

        $averages = array_fill_keys($metricTypes, []);

        foreach ($rows as $row) {
            $index = self::SERIES_BUCKETS - 1 - intdiv($current - (int) $row['bucket'], $size);
            $count = (int) $row['entry_count'];
            if ($index >= 0 && $index < self::SERIES_BUCKETS && $count > 0) {
                $averages[$row['metric_type']][$row['key_hash']][$index] = (float) $row['value_sum'] / $count;
            }
        }

        $labels = $hashes === [] ? [] : $this->labelsByHash($hashes);
        $values = static fn(array $found): array => array_values(array_replace(array_fill(0, self::SERIES_BUCKETS, null), $found));

        return array_map(static fn(array $keys): Series => new Series(
            $values($keys[$hash] ?? []),
            $current,
            $size,
            array_map(
                static fn(string $other): OtherSeries => new OtherSeries($labels[$other] ?? null, $values($keys[$other])),
                array_values(array_filter($hashes, static fn(string $other): bool => isset($keys[$other]))),
            ),
        ), $averages);
    }

    public function timeline(Period $period, int $now, array $metricTypes): Timeline
    {
        [$size, $since] = self::window($period, $now);
        $current = $period->bucketFor($now);

        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT metric_type, bucket, SUM(entry_count) AS entry_count, SUM(value_sum) AS value_sum, MAX(value_max) AS value_max FROM ' . AggregatesTable::NAME
                . ' WHERE resolution = ? AND metric_type IN (' . implode(', ', array_fill(0, \count($metricTypes), '?')) . ') AND bucket > ? GROUP BY metric_type, bucket',
                [$size, ...$metricTypes, $since],
            );
        } catch (TableNotFoundException) {
            $rows = [];
        }

        $values = [];

        foreach ($rows as $row) {
            $rank = self::SERIES_BUCKETS - 1 - intdiv($current - (int) $row['bucket'], $size);

            if ($rank >= 0 && $rank < self::SERIES_BUCKETS) {
                $values[(string) $row['metric_type']][$rank] = new MetricValue((int) $row['entry_count'], (float) $row['value_sum'], (float) $row['value_max']);
            }
        }

        return new Timeline($values, $current, $size, self::SERIES_BUCKETS);
    }

    public function keyTimelines(Period $period, int $now, array $metricTypes, array $hashes = []): KeyTimelines
    {
        [$size, $since] = self::window($period, $now);
        $current = $period->bucketFor($now);

        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT metric_type, key_hash, bucket, SUM(entry_count) AS entry_count, SUM(value_sum) AS value_sum, MAX(value_max) AS value_max FROM ' . AggregatesTable::NAME
                . ' WHERE resolution = ? AND metric_type IN (' . implode(', ', array_fill(0, \count($metricTypes), '?')) . ') AND bucket > ?'
                . ($hashes === [] ? '' : ' AND key_hash IN (' . implode(', ', array_fill(0, \count($hashes), '?')) . ')')
                . ' GROUP BY metric_type, key_hash, bucket',
                [$size, ...$metricTypes, $since, ...$hashes],
            );
        } catch (TableNotFoundException) {
            $rows = [];
        }

        $counts = [];
        $sums = [];
        $maxima = [];

        foreach ($rows as $row) {
            $rank = self::SERIES_BUCKETS - 1 - intdiv($current - (int) $row['bucket'], $size);

            if ($rank >= 0 && $rank < self::SERIES_BUCKETS) {
                $type = (string) $row['metric_type'];
                $hash = (string) $row['key_hash'];
                $counts[$type][$hash][$rank] = (int) $row['entry_count'];
                $sums[$type][$hash][$rank] = (float) $row['value_sum'];
                $maxima[$type][$hash] = max($maxima[$type][$hash] ?? 0.0, (float) $row['value_max']);
            }
        }

        $otherHash = AggregatesTable::keyHash(Aggregator::OTHER);
        $labels = $this->labelsByHash(array_map('strval', array_keys(array_replace(...array_values($counts), ...[[]]))));
        $keys = [];

        foreach ($counts as $type => $hashes) {
            foreach ($hashes as $hash => $buckets) {
                $hash = (string) $hash;
                $keys[(string) $type][] = new KeyTimeline($hash, $hash === $otherHash ? Aggregator::OTHER : $labels[$hash] ?? $hash, $buckets, $maxima[$type][$hash], $sums[$type][$hash]);
            }
        }

        return new KeyTimelines($keys, $current, $size, self::SERIES_BUCKETS);
    }

    public function keyCounts(Period $period, int $now, string $metricType): Series
    {
        [$size, $since] = self::window($period, $now);
        $current = $period->bucketFor($now);
        $counts = array_fill(0, self::SERIES_BUCKETS, 0);

        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT bucket, COUNT(*) AS key_count FROM ' . AggregatesTable::NAME
                . ' WHERE resolution = ? AND metric_type = ? AND bucket > ? AND key_hash <> ? GROUP BY bucket',
                [$size, $metricType, $since, AggregatesTable::keyHash(Aggregator::OTHER)],
            );
        } catch (TableNotFoundException) {
            $rows = [];
        }

        foreach ($rows as $row) {
            $rank = self::SERIES_BUCKETS - 1 - intdiv($current - (int) $row['bucket'], $size);

            if (isset($counts[$rank])) {
                $counts[$rank] = (int) $row['key_count'];
            }
        }

        return new Series($counts, $current, $size);
    }

    public function before(Period $period, int $now, array $metricTypes): ?Totals
    {
        $next = $period->next();

        if ($next === null || $period->value % $next->bucketSeconds() !== 0) {
            return null;
        }

        $size = $next->bucketSeconds();
        $end = intdiv(self::start($period, $now), $size) * $size;
        $from = $end - $period->value;

        try {
            if ($this->connection->fetchOne('SELECT 1 FROM ' . AggregatesTable::NAME . ' WHERE resolution = ? AND bucket < ? LIMIT 1', [$size, $from]) === false) {
                return null;
            }

            $rows = $this->connection->fetchAllAssociative(
                'SELECT metric_type, SUM(entry_count) AS entry_count, SUM(value_sum) AS value_sum, MAX(value_max) AS value_max FROM ' . AggregatesTable::NAME
                . ' WHERE resolution = ? AND metric_type IN (' . implode(', ', array_fill(0, \count($metricTypes), '?')) . ') AND bucket >= ? AND bucket < ? GROUP BY metric_type',
                [$size, ...$metricTypes, $from, $end],
            );
        } catch (TableNotFoundException) {
            return null;
        }

        $types = [];

        foreach ($rows as $row) {
            $types[(string) $row['metric_type']] = new MetricValue((int) $row['entry_count'], (float) $row['value_sum'], (float) $row['value_max']);
        }

        return new Totals($types);
    }

    public function seenBefore(Period $period, int $now, string $metricType, array $hashes): ?array
    {
        $next = $period->next();

        if ($next === null) {
            return null;
        }

        $start = self::start($period, $now);
        $stretches = [];
        $bounds = [];

        for ($longer = $next; $longer !== null; $longer = $longer->next()) {
            $stretches[] = '(resolution = ? AND bucket <= ?)';
            array_push($bounds, $longer->bucketSeconds(), $start - $longer->bucketSeconds());
        }

        $before = '(' . implode(' OR ', $stretches) . ')';
        $coarse = $next->bucketSeconds();
        $straddling = intdiv($start, $coarse) * $coarse;
        $other = AggregatesTable::keyHash(Aggregator::OTHER);

        try {
            if ($this->connection->fetchOne('SELECT 1 FROM ' . AggregatesTable::NAME . ' WHERE ' . $before . ' LIMIT 1', $bounds) === false) {
                return null;
            }

            if ($hashes === []) {
                return [];
            }

            // The bucket of the next period that straddles the start counts a key before it when it counts more than the buckets of the period it covers.
            $seen = array_map('strval', $this->connection->fetchFirstColumn(
                'SELECT key_hash FROM ' . AggregatesTable::NAME . ' WHERE metric_type = ? AND key_hash IN (' . implode(', ', array_fill(0, \count($hashes) + 1, '?')) . ')'
                . ' AND (' . $before . ' OR (resolution = ? AND bucket = ?) OR (resolution = ? AND bucket >= ? AND bucket < ?))'
                . ' GROUP BY key_hash HAVING SUM(CASE WHEN bucket < ? THEN 1 ELSE 0 END) > 0'
                . ' OR SUM(CASE WHEN resolution = ? AND bucket = ? THEN entry_count ELSE 0 END) > SUM(CASE WHEN resolution = ? THEN entry_count ELSE 0 END)',
                [$metricType, ...$hashes, $other, ...$bounds, $coarse, $straddling, $period->bucketSeconds(), $start, $straddling + $coarse, $straddling, $coarse, $straddling, $period->bucketSeconds()],
            ));
        } catch (TableNotFoundException) {
            return null;
        }

        return \in_array($other, $seen, true) ? null : $seen;
    }

    /**
     * A key with a single bucket comes last: a task run once from a machine of its own never takes the place of a server.
     *
     * @param int                    $recent      the bucket from which keys are equally recent, so that the choice holds while each writes in turn
     * @param non-empty-list<string> $metricTypes
     *
     * @return list<string> the hashes of the other keys, the one measured last first
     */
    private function latestKeys(int $resolution, int $since, int $recent, array $metricTypes, string $hash, int $limit): array
    {
        $params = [$resolution, ...$metricTypes, $since, $hash, $recent, $recent, $limit];
        $last = \count($params) - 1;

        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT key_hash FROM ' . AggregatesTable::NAME
            . ' WHERE resolution = ? AND metric_type IN (' . implode(', ', array_fill(0, \count($metricTypes), '?')) . ') AND bucket > ? AND key_hash <> ?'
            . ' GROUP BY key_hash'
            . ' ORDER BY CASE WHEN COUNT(DISTINCT bucket) > 1 THEN 0 ELSE 1 END, CASE WHEN MAX(bucket) >= ? THEN ? ELSE MAX(bucket) END DESC, key_hash LIMIT ?',
            $params,
            [$last - 2 => ParameterType::INTEGER, $last - 1 => ParameterType::INTEGER, $last => ParameterType::INTEGER],
        ));
    }

    /** @return array{int, int} the resolution of the period and the last bucket before its window */
    private static function window(Period $period, int $now): array
    {
        return [$period->bucketSeconds(), $period->bucketFor($now) - $period->value];
    }

    /** The first second of the period. */
    private static function start(Period $period, int $now): int
    {
        return $period->bucketFor($now) - $period->value + $period->bucketSeconds();
    }

    /**
     * @param list<string> $hashes
     *
     * @return array<string, string> hash => label, a key stored without its text yet being left out
     */
    private function labelsByHash(array $hashes): array
    {
        $labels = [];

        try {
            foreach (array_chunk($hashes, self::LABELS_PER_QUERY) as $chunk) {
                $rows = $this->connection->fetchAllAssociative(
                    'SELECT key_hash, metric_key FROM ' . KeysTable::NAME
                    . ' WHERE key_hash IN (' . implode(', ', array_fill(0, \count($chunk), '?')) . ')',
                    $chunk,
                );
                foreach ($rows as $row) {
                    if ((string) $row['metric_key'] !== '') {
                        $labels[(string) $row['key_hash']] = (string) $row['metric_key'];
                    }
                }
            }
        } catch (TableNotFoundException) {
        }

        return $labels;
    }
}
