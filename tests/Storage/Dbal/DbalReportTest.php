<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Storage\Dbal;

use Doctrine\DBAL\Connection;
use Jmonitor\JmonitorBundle\Aggregation\Aggregate;
use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Dbal\AggregatesTable;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalReader;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalStorage;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DbalReportTest extends TestCase
{
    private const NOW = 1700003600;

    /** @return array<string, array{Connection}> */
    public static function connections(): array
    {
        return ConnectionProvider::all();
    }

    /** @return iterable<string, array{Connection, string, bool, string}> */
    public static function sorts(): iterable
    {
        foreach (ConnectionProvider::all() as $name => [$connection]) {
            yield $name . ' sum desc' => [$connection, 'sum', true, 'c'];
            yield $name . ' count desc' => [$connection, 'count', true, 'a'];
            yield $name . ' max desc' => [$connection, 'max', true, 'b'];
            yield $name . ' avg desc' => [$connection, 'avg', true, 'e'];
            yield $name . ' sum asc' => [$connection, 'sum', false, 'd'];
            yield $name . ' count asc' => [$connection, 'count', false, 'e'];
        }
    }

    #[DataProvider('connections')]
    public function testAClosedFamilyComesWholeWithAllItsMetrics(Connection $connection): void
    {
        $aggregates = [];
        foreach (['GET app_home', 'POST app_cart_add', 'GET (unmatched)'] as $key) {
            $aggregates[] = $this->aggregate(Metric::REQUEST_DURATION, $key, 3, 400.0, 300.0);
            $aggregates[] = $this->aggregate(Metric::REQUEST_STATUS_PREFIX . '5xx', $key, 1, 0.0, 0.0);
            $aggregates[] = $this->aggregate(Metric::REQUEST_DURATION_LE_PREFIX . '50', $key, 2, 0.0, 0.0);
            $aggregates[] = $this->aggregate(Metric::REQUEST_DURATION_LE_PREFIX . '500', $key, 1, 0.0, 0.0);
        }
        $aggregates[] = $this->aggregate(Metric::QUERY_DURATION, 'q1', 1, 1.0, 1.0);
        $this->seed($connection, $aggregates);

        $report = (new DbalReader($connection))->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request, Metric::REQUEST_DURATION, 'sum', true, 1));

        $rows = $this->indexByKey($report->rows);
        static::assertSame(['GET (unmatched)', 'GET app_home', 'POST app_cart_add'], array_keys($rows));
        static::assertSame(3, $report->keyCount);
        static::assertNull($report->other);
        foreach ($rows as $key => $row) {
            static::assertSame($key, $row->label);
            static::assertSame(AggregatesTable::keyHash($key), $row->hash);
            static::assertSame(3, $row->count(Metric::REQUEST_DURATION));
            static::assertSame(400.0, $row->sum(Metric::REQUEST_DURATION));
            static::assertSame(300.0, $row->max(Metric::REQUEST_DURATION));
            static::assertSame(1, $row->count(Metric::REQUEST_STATUS_PREFIX . '5xx'));
            static::assertSame(0, $row->count(Metric::REQUEST_SLOW));
            static::assertSame(['50' => 2, '500' => 1], $row->countsByPrefix(Metric::REQUEST_DURATION_LE_PREFIX));
        }
    }

    #[DataProvider('connections')]
    public function testTheOtherRowOfAClosedFamilyIsSetApart(Connection $connection): void
    {
        $this->seed($connection, [
            $this->aggregate(Metric::REQUEST_DURATION, 'GET app_home', 1, 10.0, 10.0),
            $this->aggregate(Metric::REQUEST_DURATION, Aggregator::OTHER, 5, 50.0, 20.0),
        ]);

        $report = (new DbalReader($connection))->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request));

        static::assertSame(['GET app_home'], array_keys($this->indexByKey($report->rows)));
        static::assertSame(1, $report->keyCount);
        static::assertSame(Aggregator::OTHER, $report->other?->key);
        static::assertSame(AggregatesTable::keyHash(Aggregator::OTHER), $report->other->hash);
        static::assertSame(5, $report->other->count(Metric::REQUEST_DURATION));
    }

    #[DataProvider('connections')]
    public function testAnOpenFamilyIsCutByTheDatabase(Connection $connection): void
    {
        $aggregates = [];
        for ($i = 1; $i <= 150; ++$i) {
            $aggregates[] = $this->aggregate(Metric::QUERY_DURATION, 'q' . $i, 1, (float) $i, (float) $i);
            if ($i % 2 === 0) {
                $aggregates[] = $this->aggregate(Metric::QUERY_SLOW, 'q' . $i, 1, 0.0, 0.0);
            }
        }
        $aggregates[] = $this->aggregate(Metric::QUERY_DURATION, Aggregator::OTHER, 1000, 1_000_000.0, 5000.0);
        $this->seed($connection, $aggregates);

        $report = (new DbalReader($connection))->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION));

        static::assertCount(100, $report->rows);
        static::assertSame('q150', $report->rows[0]->key);
        static::assertSame('q51', $report->rows[99]->key);
        static::assertSame(150, $report->keyCount);
        static::assertSame(1_000_000.0, $report->other?->sum(Metric::QUERY_DURATION));
        static::assertSame(AggregatesTable::keyHash(Aggregator::OTHER), $report->other->hash);
        foreach ($report->rows as $row) {
            $i = (int) substr($row->key, 1);
            static::assertSame($row->key, $row->label);
            static::assertSame(AggregatesTable::keyHash($row->key), $row->hash);
            static::assertSame((float) $i, $row->sum(Metric::QUERY_DURATION));
            static::assertSame($i % 2 === 0 ? 1 : 0, $row->count(Metric::QUERY_SLOW));
        }
    }

    #[DataProvider('connections')]
    public function testTheTotalsOfAnOpenFamilyCoverEveryKeyAndTheOtherRow(Connection $connection): void
    {
        $aggregates = [];
        for ($i = 1; $i <= 150; ++$i) {
            $aggregates[] = $this->aggregate(Metric::QUERY_DURATION, 'q' . $i, 2, (float) $i, (float) $i);
            if ($i % 2 === 0) {
                $aggregates[] = $this->aggregate(Metric::QUERY_SLOW, 'q' . $i, 1, 0.0, 0.0);
            }
        }
        $aggregates[] = $this->aggregate(Metric::QUERY_DURATION, 'q1', 1, 3.0, 3.0, 600);
        $aggregates[] = $this->aggregate(Metric::QUERY_DURATION, Aggregator::OTHER, 1000, 1_000_000.0, 5000.0);
        $aggregates[] = $this->aggregate(Metric::REQUEST_DURATION, 'GET app_home', 7, 70.0, 10.0);
        $this->seed($connection, $aggregates);

        $reader = new DbalReader($connection);
        foreach ([[Metric::QUERY_DURATION, 'sum', true], [Metric::QUERY_SLOW, 'count', true], [Metric::QUERY_DURATION, 'max', false]] as [$metric, $field, $descending]) {
            $report = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, $metric, $field, $descending, 10));

            static::assertCount(10, $report->rows);
            static::assertEqualsCanonicalizing([Metric::QUERY_DURATION, Metric::QUERY_SLOW], array_keys($report->totals), $metric . ' ' . $field);
            static::assertEquals(new MetricValue(1301, 1_011_328.0, 5000.0), $report->totals[Metric::QUERY_DURATION]);
            static::assertSame(75, $report->totals[Metric::QUERY_SLOW]->count);
        }
    }

    #[DataProvider('connections')]
    public function testTheTotalsOfAClosedFamilyComeFromItsRows(Connection $connection): void
    {
        $this->seed($connection, [
            $this->aggregate(Metric::REQUEST_DURATION, 'GET app_home', 3, 30.0, 20.0),
            $this->aggregate(Metric::REQUEST_DURATION, 'GET app_home', 1, 5.0, 5.0, 600),
            $this->aggregate(Metric::REQUEST_DURATION, 'POST app_cart', 2, 400.0, 300.0),
            $this->aggregate(Metric::REQUEST_STATUS_PREFIX . '5xx', 'POST app_cart', 1, 0.0, 0.0),
            $this->aggregate(Metric::REQUEST_DURATION, Aggregator::OTHER, 5, 50.0, 40.0),
            $this->aggregate(Metric::QUERY_DURATION, 'q1', 9, 9.0, 9.0),
        ]);

        $report = (new DbalReader($connection))->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request));

        static::assertEqualsCanonicalizing([Metric::REQUEST_DURATION, Metric::REQUEST_STATUS_PREFIX . '5xx'], array_keys($report->totals));
        static::assertEquals(new MetricValue(11, 485.0, 300.0), $report->totals[Metric::REQUEST_DURATION]);
        static::assertEquals(new MetricValue(1, 0.0, 0.0), $report->totals[Metric::REQUEST_STATUS_PREFIX . '5xx']);
    }

    #[DataProvider('connections')]
    public function testAFamilyIsReadWithoutTheTypesAroundIt(Connection $connection): void
    {
        $aggregates = [];
        foreach (['exception', 'query'] as $family) {
            $aggregates[] = $this->aggregate($family . '.~', 'inside', 1, 1.0, 1.0);
            foreach (['-count', '/count', '_where.count', 's.count'] as $suffix) {
                $aggregates[] = $this->aggregate($family . $suffix, 'outside', 1, 1.0, 1.0);
            }
            $aggregates[] = $this->aggregate(ucfirst($family) . '.count', 'outside', 1, 1.0, 1.0);
        }
        $aggregates[] = $this->aggregate(Metric::EXCEPTION_COUNT, 'inside', 2, 0.0, 0.0);
        $aggregates[] = $this->aggregate(Metric::QUERY_DURATION, 'inside', 2, 8.0, 5.0);
        $this->seed($connection, $aggregates);
        $reader = new DbalReader($connection);

        $closed = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Exception));
        $open = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION));

        static::assertEqualsCanonicalizing([Metric::EXCEPTION_COUNT, 'exception.~'], array_keys($closed->totals));
        static::assertSame(['inside'], array_map(static fn(ReportRow $row): string => $row->key, $closed->rows));
        static::assertEqualsCanonicalizing([Metric::QUERY_DURATION, 'query.~'], array_keys($open->totals));
        static::assertEqualsCanonicalizing([Metric::QUERY_DURATION, 'query.~'], array_keys($open->rows[0]->metrics));
    }

    #[DataProvider('sorts')]
    public function testAnOpenFamilySortsByCountMaxAverageAndAscending(Connection $connection, string $field, bool $descending, string $firstKey): void
    {
        $this->seed($connection, [
            $this->aggregate(Metric::QUERY_DURATION, 'a', 10, 100.0, 15.0),
            $this->aggregate(Metric::QUERY_DURATION, 'b', 4, 80.0, 75.0),
            $this->aggregate(Metric::QUERY_DURATION, 'c', 2, 60.0, 40.0),
            $this->aggregate(Metric::QUERY_DURATION, 'c', 3, 90.0, 30.0, 600),
            $this->aggregate(Metric::QUERY_DURATION, 'd', 2, 4.0, 3.0),
            $this->aggregate(Metric::QUERY_DURATION, 'e', 1, 60.0, 60.0),
            $this->aggregate(Metric::QUERY_SLOW, 'd', 50, 0.0, 0.0),
            $this->aggregate(Metric::QUERY_DURATION, Aggregator::OTHER, 1000, 1_000_000.0, 5000.0),
        ]);

        $report = (new DbalReader($connection))->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION, $field, $descending, 3));

        static::assertCount(3, $report->rows);
        static::assertSame($firstKey, $report->rows[0]->key);
        static::assertSame(5, $report->keyCount);
        static::assertNotNull($report->other);
    }

    /** @return iterable<string, array{Connection, string, bool, list<string>}> */
    public static function sparseSorts(): iterable
    {
        foreach (ConnectionProvider::all() as $name => [$connection]) {
            yield $name . ' count desc' => [$connection, 'count', true, ['q2', 'q6', 'q4', '*', '*', '*']];
            yield $name . ' count asc' => [$connection, 'count', false, ['*', '*', '*', 'q4', 'q6', 'q2']];
            yield $name . ' max desc' => [$connection, 'max', true, ['q6', 'q2', 'q4', '*', '*', '*']];
            yield $name . ' avg asc' => [$connection, 'avg', false, ['*', '*', '*', 'q4', 'q2', 'q6']];
        }
    }

    /**
     * @param list<string> $order the expected keys, * for a key without the sort metric
     */
    #[DataProvider('sparseSorts')]
    public function testASortMetricSomeKeysLackOnlyOrdersTheKeysOfTheWeightMetric(Connection $connection, string $field, bool $descending, array $order): void
    {
        $this->seed($connection, [
            $this->aggregate(Metric::QUERY_DURATION, 'q1', 1, 1.0, 1.0),
            $this->aggregate(Metric::QUERY_DURATION, 'q2', 5, 2000.0, 400.0),
            $this->aggregate(Metric::QUERY_DURATION, 'q3', 3, 3.0, 1.0),
            $this->aggregate(Metric::QUERY_DURATION, 'q4', 1, 150.0, 150.0),
            $this->aggregate(Metric::QUERY_DURATION, 'q5', 2, 5.0, 3.0),
            $this->aggregate(Metric::QUERY_DURATION, 'q6', 4, 1300.0, 500.0),
            $this->aggregate(Metric::QUERY_SLOW, 'q2', 5, 1000.0, 300.0),
            $this->aggregate(Metric::QUERY_SLOW, 'q4', 1, 150.0, 150.0),
            $this->aggregate(Metric::QUERY_SLOW, 'q6', 3, 1200.0, 500.0),
            $this->aggregate(Metric::QUERY_SLOW, 'orphan', 9, 900.0, 900.0),
            $this->aggregate(Metric::QUERY_DURATION, Aggregator::OTHER, 1000, 1_000_000.0, 5000.0),
            $this->aggregate(Metric::QUERY_SLOW, Aggregator::OTHER, 1000, 1_000_000.0, 5000.0),
        ]);

        $report = (new DbalReader($connection))->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_SLOW, $field, $descending, 10));

        $keys = array_map(static fn(ReportRow $row): string => $row->key, $report->rows);
        static::assertSame(6, $report->keyCount);
        static::assertCount(6, $keys);
        foreach ($order as $i => $expected) {
            if ($expected === '*') {
                static::assertContains($keys[$i], ['q1', 'q3', 'q5'], implode(', ', $keys));
            } else {
                static::assertSame($expected, $keys[$i], implode(', ', $keys));
            }
        }
        static::assertNotNull($report->other);
    }

    #[DataProvider('connections')]
    public function testKeysEqualOnTheSortMetricFollowTheNextOnesThenTheMarkedOnesThenTheTie(Connection $connection): void
    {
        $this->seed($connection, [
            $this->aggregate(Metric::HTTP_DURATION, 'slow', 2, 900.0, 500.0),
            $this->aggregate(Metric::HTTP_DURATION, 'fast', 90, 90.0, 5.0),
            $this->aggregate(Metric::HTTP_DURATION, 'marked', 1, 1.0, 1.0),
            $this->aggregate(Metric::HTTP_DURATION, '2024', 1, 2.0, 2.0),
            $this->aggregate(Metric::HTTP_DURATION, 'refused', 5, 50.0, 10.0),
            $this->aggregate(Metric::HTTP_DURATION, 'broken', 5, 50.0, 10.0),
            $this->aggregate(Metric::HTTP_DURATION, 'down', 5, 50.0, 10.0),
            $this->aggregate(Metric::HTTP_DURATION, 'down-broken', 5, 50.0, 10.0),
            $this->aggregate(Metric::HTTP_FAILED, 'down', 1, 0.0, 0.0),
            $this->aggregate(Metric::HTTP_FAILED, 'down-broken', 1, 0.0, 0.0),
            $this->aggregate(Metric::HTTP_STATUS_PREFIX . '5xx', 'down-broken', 1, 0.0, 0.0),
            $this->aggregate(Metric::HTTP_STATUS_PREFIX . '5xx', 'broken', 2, 0.0, 0.0),
            $this->aggregate(Metric::HTTP_STATUS_PREFIX . '4xx', 'refused', 9, 0.0, 0.0),
            $this->aggregate(Metric::HTTP_STATUS_PREFIX . '5xx', 'orphan', 9, 0.0, 0.0),
        ]);
        $keys = static fn(bool $descending, int $limit): array => array_map(
            static fn(ReportRow $row): string => $row->key,
            (new DbalReader($connection))->read(new ReportQuery(
                Period::OneHour,
                self::NOW,
                Family::Http,
                Metric::HTTP_FAILED,
                'count',
                $descending,
                $limit,
                then: [[Metric::HTTP_STATUS_PREFIX . '5xx', 'count'], [Metric::HTTP_STATUS_PREFIX . '4xx', 'count']],
                marked: ['2024', 'marked'],
                tie: [Metric::HTTP_DURATION, 'avg'],
            ))->rows,
        );

        static::assertSame(['down-broken', 'down', 'broken', 'refused', '2024', 'marked', 'slow', 'fast'], $keys(true, 10));
        static::assertSame(['down-broken', 'down', 'broken'], $keys(true, 3), 'the database cuts in that order');
        static::assertSame(['slow', 'fast', '2024', 'marked', 'refused', 'broken', 'down', 'down-broken'], $keys(false, 10), 'the largest still comes first among equal keys');
    }

    #[DataProvider('connections')]
    public function testRowsOutsideThePeriodAreNotRead(Connection $connection): void
    {
        $current = Period::OneHour->bucketFor(self::NOW);
        $this->seed($connection, [
            $this->aggregate(Metric::QUERY_DURATION, 'old', 1, 1.0, 1.0, self::NOW - $current + 3600),
            $this->aggregate(Metric::QUERY_DURATION, 'oldest', 1, 1.0, 1.0, 7200),
            $this->aggregate(Metric::QUERY_DURATION, 'edge', 1, 1.0, 1.0, self::NOW - $current + 3540),
            $this->aggregate(Metric::REQUEST_DURATION, 'GET old', 1, 1.0, 1.0, self::NOW - $current + 3600),
            $this->aggregate(Metric::REQUEST_DURATION, 'GET edge', 1, 1.0, 1.0, self::NOW - $current + 3540),
        ]);
        $reader = new DbalReader($connection);

        $open = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION, seriesMetric: Metric::QUERY_DURATION));
        $closed = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request));

        static::assertSame(['edge'], array_keys($this->indexByKey($open->rows)));
        static::assertSame(1, $open->keyCount);
        static::assertSame(1, array_sum($open->series->values ?? []));
        static::assertSame(['GET edge'], array_keys($this->indexByKey($closed->rows)));
        static::assertEquals([Metric::QUERY_DURATION => new MetricValue(1, 1.0, 1.0)], $open->totals);
        static::assertEquals([Metric::REQUEST_DURATION => new MetricValue(1, 1.0, 1.0)], $closed->totals);
    }

    #[DataProvider('connections')]
    public function testTheSeriesCountsTheSeriesMetricPerBucket(Connection $connection): void
    {
        $this->seed($connection, [
            $this->aggregate(Metric::QUERY_DURATION, 'a', 2, 10.0, 5.0),
            $this->aggregate(Metric::QUERY_DURATION, 'b', 1, 10.0, 5.0),
            $this->aggregate(Metric::QUERY_DURATION, 'a', 4, 10.0, 5.0, 600),
            $this->aggregate(Metric::QUERY_DURATION, Aggregator::OTHER, 5, 10.0, 5.0, 600),
            $this->aggregate(Metric::QUERY_SLOW, 'a', 7, 0.0, 0.0),
        ]);
        $reader = new DbalReader($connection);

        $series = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION, seriesMetric: Metric::QUERY_DURATION))->series;

        static::assertNotNull($series);
        static::assertCount(60, $series->values);
        static::assertSame(3, $series->values[59]);
        static::assertSame(9, $series->values[49]);
        static::assertSame(12, array_sum($series->values));
        static::assertNull($reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION))->series);
    }

    #[DataProvider('connections')]
    public function testAKeyWithoutALabelHasNone(Connection $connection): void
    {
        $this->seed($connection, [$this->aggregate(Metric::QUERY_DURATION, 'abc', 1, 1.0, 1.0)], ['abc' => null]);
        $reader = new DbalReader($connection);

        $report = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION));

        static::assertCount(1, $report->rows);
        static::assertNull($report->rows[0]->label);
        static::assertSame(AggregatesTable::keyHash('abc'), $report->rows[0]->key);
        static::assertSame(AggregatesTable::keyHash('abc'), $report->rows[0]->hash);
        static::assertSame(1, $report->rows[0]->count(Metric::QUERY_DURATION));
        static::assertSame([], $reader->labels(['abc']));
    }

    #[DataProvider('connections')]
    public function testLabelsAreReadByKey(Connection $connection): void
    {
        $this->seed($connection, [$this->aggregate(Metric::QUERY_DURATION, 'abc', 1, 1.0, 1.0)], ['abc' => 'SELECT 1']);
        $reader = new DbalReader($connection);

        static::assertSame(['abc' => 'SELECT 1'], $reader->labels(['abc', 'nope']));
        static::assertSame([], $reader->labels([]));
        $row = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION))->rows[0];
        static::assertSame('SELECT 1', $row->label);
        static::assertSame('SELECT 1', $row->key);
        static::assertSame(AggregatesTable::keyHash('abc'), $row->hash);
    }

    #[DataProvider('connections')]
    public function testNothingIsReadWithoutTheTables(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);
        $reader = new DbalReader($connection);

        static::assertEquals(new Report(), $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION, seriesMetric: Metric::QUERY_DURATION)));
        static::assertEquals(new Report(), $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request)));
        static::assertSame([], $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION))->totals);
        static::assertSame([], $reader->labels(['abc']));
    }

    #[DataProvider('connections')]
    public function testCommandMessageAndTaskFamiliesAreReadBack(Connection $connection): void
    {
        $task = new TaskKey('default', 'ab12', 'app:work', 'every 10 seconds');
        $at = self::NOW - 10.5;
        $this->seed($connection, (new Aggregator(1000))->aggregate([
            new Entry(Entry::TYPE_COMMAND, 'app:import', $at, 2500.0, ['exit' => 3, 'memory' => 8_388_608]),
            new Entry(Entry::TYPE_MESSAGE, 'App\Message\Ping', $at, 30.0, ['failed' => 1], [
                new Entry(Entry::TYPE_SENT, 'App\Message\Pong', $at, 0.0, ['n' => 4]),
            ]),
            new Entry(Entry::TYPE_TASK, $task->toString(), $at, 12.0, ['failed' => 1]),
        ]));
        $reader = new DbalReader($connection);

        $commands = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Command));
        $messages = $this->indexByKey($reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Message))->rows);
        $tasks = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Task));

        static::assertCount(1, $commands->rows);
        static::assertSame('app:import', $commands->rows[0]->label);
        static::assertSame(2500.0, $commands->rows[0]->max(Metric::COMMAND_DURATION));
        static::assertSame(1, $commands->rows[0]->count(Metric::COMMAND_FAILED));
        static::assertSame(8_388_608.0, $commands->rows[0]->max(Metric::COMMAND_MEMORY));
        static::assertSame($at, $commands->rows[0]->max(Metric::COMMAND_LAST_RUN));

        static::assertSame(['App\Message\Ping', 'App\Message\Pong'], array_keys($messages));
        static::assertSame(1, $messages['App\Message\Ping']->count(Metric::MESSAGE_FAILED));
        static::assertSame(['50' => 1], $messages['App\Message\Ping']->countsByPrefix(Metric::MESSAGE_DURATION_LE_PREFIX));
        static::assertSame(4, $messages['App\Message\Pong']->count(Metric::MESSAGE_SENT));
        static::assertSame(0, $messages['App\Message\Pong']->count(Metric::MESSAGE_DURATION));

        static::assertCount(1, $tasks->rows);
        static::assertSame($task->toString(), $tasks->rows[0]->label);
        static::assertEquals($task, TaskKey::parse((string) $tasks->rows[0]->label));
        static::assertSame([1, $at], [$tasks->rows[0]->count(Metric::TASK_FAILED), $tasks->rows[0]->max(Metric::TASK_FAILED)]);
        static::assertSame($at, $tasks->rows[0]->max(Metric::TASK_LAST_RUN));
    }

    #[DataProvider('connections')]
    public function testARestrictedReadOnlyGivesTheAskedTypesAndTheKeysThatHaveThem(Connection $connection): void
    {
        $this->seed($connection, [
            $this->aggregate(Metric::REQUEST_DURATION, 'GET app_error', 3, 30.0, 20.0),
            $this->aggregate(Metric::REQUEST_STATUS_PREFIX . '5xx', 'GET app_error', 2, 0.0, 0.0),
            $this->aggregate(Metric::REQUEST_STATUS_PREFIX . '5xx', 'GET app_error', 1, 0.0, 0.0, 600),
            $this->aggregate(Metric::REQUEST_DURATION_LE_PREFIX . '50', 'GET app_error', 3, 0.0, 0.0),
            $this->aggregate(Metric::REQUEST_DURATION, 'GET app_slow', 1, 900.0, 900.0),
            $this->aggregate(Metric::REQUEST_SLOW, 'GET app_slow', 1, 0.0, 0.0),
            $this->aggregate(Metric::REQUEST_DURATION, 'GET app_calm', 5, 50.0, 10.0),
            $this->aggregate(Metric::REQUEST_STATUS_PREFIX . '2xx', 'GET app_calm', 5, 0.0, 0.0),
            $this->aggregate(Metric::REQUEST_DURATION, Aggregator::OTHER, 7, 70.0, 10.0),
            $this->aggregate(Metric::QUERY_SLOW, 'q1', 4, 0.0, 0.0),
        ]);
        $reader = new DbalReader($connection);

        $report = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request, metrics: [Metric::REQUEST_STATUS_PREFIX . '5xx', Metric::REQUEST_SLOW]));

        $rows = $this->indexByKey($report->rows);
        static::assertSame(['GET app_error', 'GET app_slow'], array_keys($rows));
        static::assertSame(2, $report->keyCount);
        static::assertNull($report->other);
        static::assertSame([Metric::REQUEST_STATUS_PREFIX . '5xx'], array_keys($rows['GET app_error']->metrics));
        static::assertEquals(new MetricValue(3, 0.0, 0.0), $rows['GET app_error']->metrics[Metric::REQUEST_STATUS_PREFIX . '5xx']);
        static::assertSame([Metric::REQUEST_SLOW], array_keys($rows['GET app_slow']->metrics));
        static::assertSame('GET app_error', $rows['GET app_error']->label);
        static::assertEqualsCanonicalizing([Metric::REQUEST_STATUS_PREFIX . '5xx', Metric::REQUEST_SLOW], array_keys($report->totals));
        static::assertEquals(new MetricValue(3, 0.0, 0.0), $report->totals[Metric::REQUEST_STATUS_PREFIX . '5xx']);
        static::assertEquals(new MetricValue(1, 0.0, 0.0), $report->totals[Metric::REQUEST_SLOW]);

        $withDuration = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request, metrics: [Metric::REQUEST_STATUS_PREFIX . '5xx', Metric::REQUEST_SLOW, Metric::REQUEST_DURATION]));

        static::assertSame(['GET app_calm', 'GET app_error', 'GET app_slow'], array_keys($this->indexByKey($withDuration->rows)));
        static::assertSame(3, $withDuration->keyCount);
        static::assertSame([Metric::REQUEST_DURATION], array_keys((array) $withDuration->other?->metrics));
        static::assertEquals(new MetricValue(16, 1050.0, 900.0), $withDuration->totals[Metric::REQUEST_DURATION]);
        static::assertEqualsCanonicalizing([Metric::REQUEST_DURATION, Metric::REQUEST_STATUS_PREFIX . '5xx'], array_keys($this->indexByKey($withDuration->rows)['GET app_error']->metrics));
    }

    #[DataProvider('connections')]
    public function testTheOtherRowOfARestrictedReadExistsWhenItHasAnAskedType(Connection $connection): void
    {
        $this->seed($connection, [
            $this->aggregate(Metric::COMMAND_DURATION, 'app:work', 2, 20.0, 10.0),
            $this->aggregate(Metric::COMMAND_DURATION, Aggregator::OTHER, 4, 40.0, 10.0),
            $this->aggregate(Metric::COMMAND_FAILED, Aggregator::OTHER, 3, 0.0, 0.0),
        ]);

        $report = (new DbalReader($connection))->read(new ReportQuery(Period::OneHour, self::NOW, Family::Command, metrics: [Metric::COMMAND_FAILED]));

        static::assertSame([], $report->rows);
        static::assertSame(0, $report->keyCount);
        static::assertSame(Aggregator::OTHER, $report->other?->key);
        static::assertSame([Metric::COMMAND_FAILED => 3], array_map(static fn(MetricValue $value): int => $value->count, $report->other->metrics));
        static::assertEquals([Metric::COMMAND_FAILED => new MetricValue(3, 0.0, 0.0)], $report->totals);
    }

    #[DataProvider('connections')]
    public function testARestrictedReadKeepsTheWindowOfThePeriod(Connection $connection): void
    {
        $current = Period::OneHour->bucketFor(self::NOW);
        $this->seed($connection, [
            $this->aggregate(Metric::TASK_FAILED, 'old', 1, 0.0, 0.0, self::NOW - $current + 3600),
            $this->aggregate(Metric::TASK_FAILED, 'edge', 2, 0.0, 0.0, self::NOW - $current + 3540),
        ]);

        $report = (new DbalReader($connection))->read(new ReportQuery(Period::OneHour, self::NOW, Family::Task, metrics: [Metric::TASK_FAILED]));

        static::assertSame(['edge'], array_keys($this->indexByKey($report->rows)));
        static::assertSame(1, $report->keyCount);
        static::assertEquals([Metric::TASK_FAILED => new MetricValue(2, 0.0, 0.0)], $report->totals);
    }

    public function testAnOpenFamilyIsNotReadRestricted(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION, metrics: [Metric::QUERY_SLOW]);
    }

    /**
     * @return iterable<string, array{Family, string}>
     */
    public static function foreignTypes(): iterable
    {
        yield 'a type of another family' => [Family::Request, Metric::QUERY_SLOW];
        yield 'a type of a family that starts the same' => [Family::Exception, Metric::EXCEPTION_WHERE_COUNT];
        yield 'a type of no family' => [Family::Request, 'requests.slow'];
    }

    #[DataProvider('foreignTypes')]
    public function testARestrictedReadOnlyTakesTypesOfItsFamily(Family $family, string $type): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReportQuery(Period::OneHour, self::NOW, $family, metrics: [$type]);
    }

    public function testAnOpenFamilyNeedsASortMetric(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReportQuery(Period::OneHour, self::NOW, Family::Query);
    }

    public function testTheSortFieldIsOneOfTheKnownFields(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION, 'value_sum) --');
    }

    public function testTheFieldsThatOrderEqualKeysAreKnownOnesToo(): void
    {
        $refused = 0;

        foreach ([['then' => [[Metric::QUERY_SLOW, 'value_sum) --']]], ['tie' => [Metric::QUERY_SLOW, 'value_sum) --']]] as $order) {
            try {
                new ReportQuery(Period::OneHour, self::NOW, Family::Query, Metric::QUERY_DURATION, ...$order);
            } catch (\InvalidArgumentException) {
                ++$refused;
            }
        }

        static::assertSame(2, $refused);
    }

    /**
     * @param list<Aggregate>        $aggregates
     * @param array<string, ?string> $labels
     */
    private function seed(Connection $connection, array $aggregates, array $labels = []): void
    {
        ConnectionProvider::dropTables($connection);
        (new DbalStorage($connection, 604800))->store($aggregates, self::NOW, $labels);
    }

    private function aggregate(string $type, string $key, int $count, float $sum, float $max, int $age = 10): Aggregate
    {
        return new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW - $age), $type, $key, $count, $sum, $max);
    }

    /**
     * @param list<ReportRow> $rows
     *
     * @return array<string, ReportRow>
     */
    private function indexByKey(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[$row->key] = $row;
        }
        ksort($indexed, \SORT_STRING);

        return $indexed;
    }
}
