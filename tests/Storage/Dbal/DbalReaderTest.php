<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Storage\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Jmonitor\JmonitorBundle\Aggregation\Aggregate;
use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\EntryPointKey;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Screen\RequestsScreen;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Dbal\AggregatesTable;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalReader;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalStorage;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\OtherSeries;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DbalReaderTest extends TestCase
{
    private const NOW = 1700003600;

    /** @return array<string, array{Connection}> */
    public static function connections(): array
    {
        return ConnectionProvider::all();
    }

    #[DataProvider('connections')]
    public function testRoutesAreAssembledFromAggregates(Connection $connection): void
    {
        $this->seed($connection, $this->currentEntries());

        $routes = $this->indexByKey($this->read($connection)->rows);

        static::assertSame(['GET app_home', 'POST app_cart_add'], array_keys($routes));
        $home = $routes['GET app_home'];
        static::assertSame(3, $home->count(Metric::REQUEST_DURATION));
        static::assertSame(120.0, $home->sum(Metric::REQUEST_DURATION));
        static::assertSame(60.0, $home->max(Metric::REQUEST_DURATION));
        static::assertSame(1, $home->count(Metric::REQUEST_STATUS_PREFIX . '5xx'));
        static::assertSame(0, $home->count(Metric::REQUEST_SLOW));
        static::assertSame(3000.0, $home->max(Metric::REQUEST_MEMORY));
        static::assertSame(3, array_sum($home->countsByPrefix(Metric::REQUEST_DURATION_LE_PREFIX)));
        static::assertSame(1, $routes['POST app_cart_add']->count(Metric::REQUEST_SLOW));
    }

    #[DataProvider('connections')]
    public function testTheRequestsScreenDerivesItsValuesFromTheReport(Connection $connection): void
    {
        $this->seed($connection, $this->currentEntries());

        $checks = new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck(), new SlowQueriesCheck(), new RepeatedQueriesCheck()]);
        $view = (new RequestsScreen($checks, 1000))->build(new DbalReader($connection), Period::OneHour, self::NOW, 'total', 'desc');

        static::assertSame(['4', '405 ms', '1.5 s', '1', '1'], array_map(static fn(Tile $tile): string => $tile->value, $view->tiles));
        $home = $view->tables[0]->rows[1];
        static::assertSame('GET app_home', $home->attributes['data-jm-route']);
        static::assertSame(
            ['route' => 'app_home', 'requests' => '3', 'status' => '', 'total' => '120 ms', 'avg' => '40 ms', 'p95' => '60 ms', 'split' => '', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $home->cells),
        );
        static::assertSame(['2xx' => 2.0, '3xx' => 0.0, '4xx' => 0.0, '5xx' => 1.0], $home->cells['status']->parts);
    }

    #[DataProvider('connections')]
    public function testEntriesOutsideTheWindowAreExcluded(Connection $connection): void
    {
        $this->seed($connection, [$this->request('GET app_old', self::NOW - 7200, 30.0, 200, 1000)]);

        static::assertSame([], $this->read($connection)->rows);
        static::assertCount(1, $this->read($connection, Period::SixHours)->rows);
    }

    #[DataProvider('connections')]
    public function testRequestSeriesHasSixtyBuckets(Connection $connection): void
    {
        $this->seed($connection, $this->currentEntries());

        $series = $this->read($connection)->series;

        static::assertNotNull($series);
        static::assertCount(60, $series->values);
        static::assertSame(4, array_sum($series->values));
        static::assertSame(4, $series->values[59]);
        static::assertSame([Period::OneHour->bucketFor(self::NOW), 60], [$series->lastBucket, $series->bucketSeconds], 'the series tells the time of its buckets');
    }

    #[DataProvider('connections')]
    public function testATimelineGivesEachMetricTypeBucketByBucketOverEveryKey(Connection $connection): void
    {
        $this->seed($connection, [
            ...$this->currentEntries(),
            $this->request('GET app_home', self::NOW - 125, 30.0, 404, 1000),
            $this->request('GET app_home', self::NOW - 3700, 30.0, 500, 1000),
        ]);
        $types = [Metric::REQUEST_DURATION, Metric::REQUEST_STATUS_PREFIX . '5xx', Metric::REQUEST_DURATION_LE_PREFIX . '50', Metric::REQUEST_DURATION_LE_PREFIX . '2500', Metric::REQUEST_SLOW];

        $timeline = (new DbalReader($connection))->timeline(Period::OneHour, self::NOW, $types);

        static::assertSame([Period::OneHour->bucketFor(self::NOW), 60, 60], [$timeline->lastBucket, $timeline->bucketSeconds, $timeline->length]);
        $last = $timeline->at(Metric::REQUEST_DURATION, 59);
        static::assertNotNull($last);
        static::assertSame(4, $last->count);
        static::assertEqualsWithDelta(1620.0, $last->sum, 0.0001);
        static::assertEqualsWithDelta(1500.0, $last->max, 0.0001);
        static::assertSame([57 => 1, 59 => 4], array_filter($timeline->counts(Metric::REQUEST_DURATION)), 'a request older than the period is left out');
        static::assertSame([59 => 1], array_filter($timeline->counts(Metric::REQUEST_STATUS_PREFIX . '5xx')));
        $bounds = $timeline->countsByPrefix(Metric::REQUEST_DURATION_LE_PREFIX, 59);
        ksort($bounds);
        static::assertSame(['50' => 1, '2500' => 1], $bounds, 'only the types asked for are read');
        static::assertSame(['50' => 1], $timeline->countsByPrefix(Metric::REQUEST_DURATION_LE_PREFIX, 57));
        static::assertSame([59 => 1], array_filter($timeline->counts(Metric::REQUEST_SLOW)));
    }

    #[DataProvider('connections')]
    public function testATimelineIsEmptyWithoutTheTables(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);

        $timeline = (new DbalReader($connection))->timeline(Period::OneHour, self::NOW, [Metric::REQUEST_DURATION]);

        static::assertSame([], $timeline->values);
        static::assertSame(60, $timeline->length);
    }

    #[DataProvider('connections')]
    public function testLongKeysSharingATruncatedPrefixStaySeparate(Connection $connection): void
    {
        $long = 'GET ' . str_repeat('a', 400);
        $this->seed($connection, [
            $this->request($long . 'x', self::NOW - 10, 5.0, 200, 100),
            $this->request($long . 'y', self::NOW - 10, 5.0, 200, 100),
        ]);

        static::assertSame([$long . 'x', $long . 'y'], array_keys($this->indexByKey($this->read($connection)->rows)));
    }

    public function testTheRequestFamilyIsReadInOneGroupedQuery(): void
    {
        [$connection, $recorder] = StatementRecorder::connect(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->seed($connection, $this->currentEntries());
        $grouped = static fn(): int => \count($recorder->paramsOf('SELECT key_hash, metric_type'));

        static::assertCount(2, $this->read($connection)->rows);
        static::assertSame(1, $grouped());

        static::assertCount(2, $this->read($connection)->rows);
        static::assertSame(2, $grouped());
    }

    #[DataProvider('connections')]
    public function testTotalsSumEveryKeyOfEachAskedType(Connection $connection): void
    {
        $bucket = Period::OneHour->bucketFor(self::NOW);
        $this->store($connection, [
            new Aggregate(Period::OneHour, $bucket, Metric::REQUEST_DURATION, 'GET app_home', 3, 120.0, 60.0),
            new Aggregate(Period::OneHour, $bucket - 60, Metric::REQUEST_DURATION, 'GET app_home', 1, 15.0, 15.0),
            new Aggregate(Period::OneHour, $bucket, Metric::REQUEST_DURATION, 'POST app_cart_add', 1, 1500.0, 1500.0),
            new Aggregate(Period::OneHour, $bucket, Metric::REQUEST_DURATION, Aggregator::OTHER, 2, 30.0, 20.0),
            new Aggregate(Period::OneHour, $bucket, Metric::REQUEST_SLOW, 'POST app_cart_add', 1, 1500.0, 1500.0),
            new Aggregate(Period::OneHour, $bucket, Metric::REQUEST_SLOW, Aggregator::OTHER, 1, 900.0, 900.0),
            new Aggregate(Period::OneHour, $bucket, Metric::REQUEST_MEMORY, 'GET app_home', 3, 6000.0, 3000.0),
        ]);

        $totals = $this->totals($connection, [Metric::REQUEST_DURATION, Metric::REQUEST_SLOW])->types;

        ksort($totals, \SORT_STRING);
        static::assertSame(
            [Metric::REQUEST_DURATION => [7, 1665.0, 1500.0], Metric::REQUEST_SLOW => [2, 2400.0, 1500.0]],
            array_map(static fn(MetricValue $value): array => [$value->count, $value->sum, $value->max], $totals),
        );
    }

    #[DataProvider('connections')]
    public function testTotalsLeaveOutATypeWithoutData(Connection $connection): void
    {
        $this->store($connection, [new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::REQUEST_DURATION, 'GET app_home', 1, 20.0, 20.0)]);

        static::assertSame([Metric::REQUEST_DURATION], array_keys($this->totals($connection, [Metric::QUERY_SLOW, Metric::REQUEST_DURATION, 'unknown.type'])->types));
    }

    #[DataProvider('connections')]
    public function testTotalsOnlyCountTheWindowOfThePeriod(Connection $connection): void
    {
        $period = Period::SevenDays;
        $lastBucketBefore = $period->bucketFor(self::NOW) - $period->value;
        $this->store($connection, [
            new Aggregate($period, $lastBucketBefore, Metric::REQUEST_DURATION, 'GET app_home', 1, 1.0, 1.0),
            new Aggregate($period, $lastBucketBefore + $period->bucketSeconds(), Metric::REQUEST_DURATION, 'GET app_home', 2, 20.0, 10.0),
            new Aggregate(Period::OneDay, Period::OneDay->bucketFor(self::NOW), Metric::REQUEST_DURATION, 'GET app_home', 4, 400.0, 100.0),
        ]);

        $total = $this->totals($connection, [Metric::REQUEST_DURATION], period: $period)->types[Metric::REQUEST_DURATION] ?? null;

        static::assertNotNull($total);
        static::assertSame([2, 20.0, 10.0], [$total->count, $total->sum, $total->max]);
    }

    #[DataProvider('connections')]
    public function testTotalsIgnoreATypeAskedTwice(Connection $connection): void
    {
        $this->store($connection, [new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::REQUEST_SLOW, 'GET app_home', 1, 600.0, 600.0)]);

        $total = $this->totals($connection, [Metric::REQUEST_SLOW, Metric::REQUEST_SLOW])->types[Metric::REQUEST_SLOW] ?? null;

        static::assertNotNull($total);
        static::assertSame([1, 600.0, 600.0], [$total->count, $total->sum, $total->max]);
    }

    #[DataProvider('connections')]
    public function testTotalsGiveTheKeysOfTheKeyedTypes(Connection $connection): void
    {
        $bucket = Period::OneHour->bucketFor(self::NOW);
        $this->store($connection, [
            new Aggregate(Period::OneHour, $bucket, Metric::CACHE_HIT, 'cache.app', 8, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket - 60, Metric::CACHE_HIT, 'cache.app', 2, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket - 3540, Metric::CACHE_HIT, 'cache.app', 4, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket - 3600, Metric::CACHE_HIT, 'cache.app', 50, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket, Metric::CACHE_HIT, 'cache.users', 3, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket, Metric::CACHE_MISS, 'cache.users', 9, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket, Metric::REQUEST_SLOW, 'GET app_home', 1, 900.0, 900.0),
            new Aggregate(Period::OneHour, $bucket, Metric::REQUEST_SLOW, 'GET app_list', 2, 1300.0, 700.0),
            new Aggregate(Period::OneHour, $bucket - 3600, Metric::REQUEST_SLOW, 'GET app_list', 7, 9100.0, 1500.0),
        ]);
        $app = AggregatesTable::keyHash('cache.app');
        $users = AggregatesTable::keyHash('cache.users');

        $mixed = $this->totals($connection, [Metric::REQUEST_SLOW, Metric::CACHE_HIT, Metric::CACHE_MISS], [Metric::CACHE_HIT, Metric::CACHE_MISS]);

        static::assertSame(
            [Metric::CACHE_HIT => [17, 0.0, 0.0], Metric::CACHE_MISS => [9, 0.0, 0.0], Metric::REQUEST_SLOW => [3, 2200.0, 900.0]],
            self::flat($mixed->types),
        );
        static::assertSame(
            [Metric::CACHE_HIT => self::byKey([$app => [14, 0.0, 0.0], $users => [3, 0.0, 0.0]]), Metric::CACHE_MISS => [$users => [9, 0.0, 0.0]]],
            self::flatKeys($mixed->keys),
        );

        $keyedOnly = $this->totals($connection, [Metric::CACHE_HIT, Metric::CACHE_MISS], [Metric::CACHE_MISS, Metric::CACHE_HIT]);

        static::assertSame([Metric::CACHE_HIT => [17, 0.0, 0.0], Metric::CACHE_MISS => [9, 0.0, 0.0]], self::flat($keyedOnly->types));
        static::assertSame(self::flatKeys($mixed->keys), self::flatKeys($keyedOnly->keys));
    }

    #[DataProvider('connections')]
    public function testTheKeyedTotalsLeaveTheOtherKeyOutButCountItInTheType(Connection $connection): void
    {
        $bucket = Period::OneHour->bucketFor(self::NOW);
        $this->store($connection, [
            new Aggregate(Period::OneHour, $bucket, Metric::HTTP_DURATION, 'api.example.com', 4, 400.0, 150.0),
            new Aggregate(Period::OneHour, $bucket - 60, Metric::HTTP_DURATION, 'api.example.com', 1, 50.0, 50.0),
            new Aggregate(Period::OneHour, $bucket, Metric::HTTP_DURATION, Aggregator::OTHER, 2, 900.0, 800.0),
            new Aggregate(Period::OneHour, $bucket, Metric::HTTP_FAILED, Aggregator::OTHER, 1, 0.0, 0.0),
        ]);

        $totals = $this->totals($connection, [Metric::HTTP_DURATION, Metric::HTTP_FAILED], [Metric::HTTP_DURATION, Metric::HTTP_FAILED]);

        static::assertSame([Metric::HTTP_DURATION => [7, 1350.0, 800.0], Metric::HTTP_FAILED => [1, 0.0, 0.0]], self::flat($totals->types));
        static::assertSame([Metric::HTTP_DURATION => [AggregatesTable::keyHash('api.example.com') => [5, 450.0, 150.0]]], self::flatKeys($totals->keys));
    }

    #[DataProvider('connections')]
    public function testAKeyedTypeWithoutDataIsLeftOut(Connection $connection): void
    {
        $bucket = Period::OneHour->bucketFor(self::NOW);
        $this->store($connection, [
            new Aggregate(Period::OneHour, $bucket, Metric::CACHE_HIT, 'cache.app', 5, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket, Metric::REQUEST_SLOW, 'GET app_home', 1, 900.0, 900.0),
            new Aggregate(Period::OneDay, Period::OneDay->bucketFor(self::NOW), Metric::CACHE_MISS, 'cache.app', 5, 0.0, 0.0),
        ]);

        $totals = $this->totals($connection, [Metric::REQUEST_SLOW, Metric::QUERY_SLOW, Metric::CACHE_HIT, Metric::CACHE_MISS], [Metric::CACHE_HIT, Metric::CACHE_MISS]);

        static::assertSame([Metric::CACHE_HIT, Metric::REQUEST_SLOW], self::sortedKeys($totals->types));
        static::assertSame([Metric::CACHE_HIT], array_keys($totals->keys));

        $nothing = $this->totals($connection, [Metric::REQUEST_SLOW, Metric::CACHE_MISS], [Metric::CACHE_MISS]);

        static::assertSame([Metric::REQUEST_SLOW], array_keys($nothing->types));
        static::assertSame([], $nothing->keys);
    }

    #[DataProvider('connections')]
    public function testTotalsIgnoreAKeyedTypeAskedTwice(Connection $connection): void
    {
        $this->store($connection, [new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::CACHE_HIT, 'cache.app', 5, 0.0, 0.0)]);

        $totals = $this->totals($connection, [Metric::CACHE_HIT, Metric::REQUEST_SLOW, Metric::CACHE_HIT], [Metric::CACHE_HIT, Metric::CACHE_HIT]);

        static::assertSame([Metric::CACHE_HIT => [5, 0.0, 0.0]], self::flat($totals->types));
        static::assertSame([Metric::CACHE_HIT => [AggregatesTable::keyHash('cache.app') => [5, 0.0, 0.0]]], self::flatKeys($totals->keys));
    }

    public function testAKeyedTypeThatIsNotAskedIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DbalReader(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])))->totals(Period::OneHour, self::NOW, [Metric::CACHE_HIT], [Metric::CACHE_MISS]);
    }

    /** @return array<string, array{Connection, StatementRecorder}> */
    public static function recordedConnections(): array
    {
        return ConnectionProvider::recorded();
    }

    #[DataProvider('recordedConnections')]
    public function testTotalsReadInOneStatementWhateverTheNumberOfTypes(Connection $connection, StatementRecorder $recorder): void
    {
        $this->store($connection, [new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::REQUEST_DURATION, 'GET app_home', 1, 20.0, 20.0)]);
        $recorder->statements = [];

        $this->totals($connection, [Metric::REQUEST_DURATION]);
        static::assertCount(1, $recorder->statements);

        $this->totals($connection, [Metric::REQUEST_STATUS_PREFIX . '5xx', Metric::REQUEST_SLOW, Metric::QUERY_SLOW, Metric::NPLUS1_CALLS]);
        static::assertCount(2, $recorder->statements);
    }

    #[DataProvider('recordedConnections')]
    public function testTotalsReadInOneStatementWithKeyedTypes(Connection $connection, StatementRecorder $recorder): void
    {
        $this->store($connection, [new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::CACHE_HIT, 'cache.app', 5, 0.0, 0.0)]);
        $recorder->statements = [];

        $this->totals($connection, [Metric::REQUEST_SLOW, Metric::QUERY_SLOW, Metric::CACHE_HIT, Metric::CACHE_MISS], [Metric::CACHE_HIT, Metric::CACHE_MISS]);
        static::assertCount(1, $recorder->statements);
        static::assertStringContainsString(' UNION ALL ', $recorder->statements[0]['sql']);

        $this->totals($connection, [Metric::CACHE_HIT, Metric::CACHE_MISS], [Metric::CACHE_HIT, Metric::CACHE_MISS]);
        static::assertCount(2, $recorder->statements);
        static::assertStringNotContainsString('UNION', $recorder->statements[1]['sql']);
    }

    #[DataProvider('recordedConnections')]
    public function testTotalsWithoutKeyedTypeRunTheSameStatementAsBefore(Connection $connection, StatementRecorder $recorder): void
    {
        $this->store($connection, [new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::REQUEST_SLOW, 'GET app_home', 1, 900.0, 900.0)]);
        $recorder->statements = [];

        $this->totals($connection, [Metric::REQUEST_SLOW, Metric::QUERY_SLOW]);
        $this->totals($connection, [Metric::REQUEST_SLOW, Metric::QUERY_SLOW], []);

        $expected = 'SELECT metric_type, SUM(entry_count) AS entry_count, SUM(value_sum) AS value_sum, MAX(value_max) AS value_max'
            . ' FROM jmonitor_aggregates WHERE resolution = ? AND bucket > ? AND metric_type IN (?, ?) GROUP BY metric_type';
        static::assertSame([$expected, $expected], array_column($recorder->statements, 'sql'));
        static::assertSame(
            [60, Period::OneHour->bucketFor(self::NOW) - 3600, Metric::REQUEST_SLOW, Metric::QUERY_SLOW],
            array_values($recorder->statements[0]['params']),
        );
    }

    #[DataProvider('recordedConnections')]
    public function testARestrictedReadRunsAsManyStatementsAsAWholeRead(Connection $connection, StatementRecorder $recorder): void
    {
        $this->store($connection, [
            new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::REQUEST_DURATION, 'GET app_home', 1, 20.0, 20.0),
            new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::REQUEST_SLOW, 'GET app_home', 1, 0.0, 0.0),
        ]);
        $reader = new DbalReader($connection);
        $counts = [];

        foreach (['whole' => [], 'restricted' => [Metric::REQUEST_SLOW]] as $case => $metrics) {
            foreach ([null, Metric::REQUEST_DURATION] as $series) {
                $recorder->statements = [];
                $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request, seriesMetric: $series, metrics: $metrics));
                $counts[$case][] = \count($recorder->statements);
            }
        }

        static::assertSame($counts['whole'], $counts['restricted']);
        static::assertSame([2, 3], $counts['restricted']);
    }

    #[DataProvider('recordedConnections')]
    public function testAWholeReadRunsTheSameStatementAsBeforeAndARestrictedOneNamesItsTypes(Connection $connection, StatementRecorder $recorder): void
    {
        $this->store($connection, [new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::REQUEST_SLOW, 'GET app_home', 1, 0.0, 0.0)]);
        $reader = new DbalReader($connection);
        $recorder->statements = [];

        $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request));
        $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request, metrics: [Metric::REQUEST_STATUS_PREFIX . '5xx', Metric::REQUEST_SLOW]));

        $select = 'SELECT key_hash, metric_type, SUM(entry_count) AS entry_count, SUM(value_sum) AS value_sum, MAX(value_max) AS value_max FROM jmonitor_aggregates WHERE resolution = ? AND bucket > ? AND ';
        $statements = array_values(array_filter($recorder->statements, static fn(array $statement): bool => str_starts_with($statement['sql'], 'SELECT key_hash, metric_type')));
        $since = Period::OneHour->bucketFor(self::NOW) - 3600;

        static::assertSame([$select . 'metric_type >= ? AND metric_type < ? GROUP BY key_hash, metric_type', $select . 'metric_type IN (?, ?) GROUP BY key_hash, metric_type'], array_column($statements, 'sql'));
        static::assertSame([60, $since, 'request.', 'request/'], array_values($statements[0]['params']));
        static::assertSame([60, $since, Metric::REQUEST_STATUS_PREFIX . '5xx', Metric::REQUEST_SLOW], array_values($statements[1]['params']));
    }

    #[DataProvider('connections')]
    public function testTotalsWithoutTheTableAreEmpty(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);

        static::assertEquals(new Totals(), $this->totals($connection, [Metric::REQUEST_DURATION]));
        static::assertEquals(new Totals(), $this->totals($connection, [Metric::REQUEST_DURATION, Metric::CACHE_HIT], [Metric::CACHE_HIT]));
    }

    #[DataProvider('connections')]
    public function testAveragesGiveTheMeanOfEachBucketOfOneKey(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);
        $aggregator = new Aggregator(1000);
        $storage = new DbalStorage($connection, 604800);
        foreach ([
            ['web1', self::NOW - 10, [Metric::SYSTEM_CPU => 20.0, Metric::SYSTEM_MEMORY => 40.0]],
            ['web1', self::NOW - 5, [Metric::SYSTEM_CPU => 30.0]],
            ['web1', self::NOW - 125, [Metric::SYSTEM_CPU => 50.0]],
            ['web2', self::NOW - 10, [Metric::SYSTEM_CPU => 90.0]],
            ['web1', self::NOW - 3600, [Metric::SYSTEM_CPU => 70.0]],
        ] as [$key, $at, $values]) {
            $storage->store($aggregator->measures($values, $key, $at), $at);
        }

        $averages = (new DbalReader($connection))->averages(Period::OneHour, self::NOW, [Metric::SYSTEM_CPU, Metric::SYSTEM_MEMORY], 'web1');

        static::assertSame([Metric::SYSTEM_CPU, Metric::SYSTEM_MEMORY], array_keys($averages));
        static::assertCount(60, $averages[Metric::SYSTEM_CPU]->values);
        static::assertEqualsWithDelta(25.0, $averages[Metric::SYSTEM_CPU]->values[59], 0.0001);
        static::assertEqualsWithDelta(50.0, $averages[Metric::SYSTEM_CPU]->values[57], 0.0001);
        static::assertSame(2, \count(array_filter($averages[Metric::SYSTEM_CPU]->values, static fn(int|float|null $value): bool => $value !== null)));
        static::assertEqualsWithDelta(40.0, $averages[Metric::SYSTEM_MEMORY]->values[59], 0.0001);
        static::assertNull($averages[Metric::SYSTEM_MEMORY]->values[58]);
        static::assertSame([Period::OneHour->bucketFor(self::NOW), 60], [$averages[Metric::SYSTEM_CPU]->lastBucket, $averages[Metric::SYSTEM_CPU]->bucketSeconds]);
    }

    #[DataProvider('connections')]
    public function testAveragesBringTheOtherKeysMeasuredLastUpToTheirLimit(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);
        $aggregator = new Aggregator(1000);
        $storage = new DbalStorage($connection, 604800);
        foreach ([
            ['web1', self::NOW - 10, 20.0],
            ['old', self::NOW - 1200, 80.0],
            ['old', self::NOW - 1260, 60.0],
            ['previous', self::NOW - 600, 40.0],
            ['previous', self::NOW - 660, 50.0],
            ['task', self::NOW - 10, 90.0],
            ['gone', self::NOW - 7200, 90.0],
        ] as [$key, $at, $cpu]) {
            $storage->store($aggregator->measures([Metric::SYSTEM_CPU => $cpu], $key, $at), $at);
        }
        $storage->store($aggregator->measures([Metric::SYSTEM_MEMORY => 30.0], 'old', self::NOW - 1200), self::NOW - 1200);
        $labels = static fn(Series $series): array => array_map(static fn(OtherSeries $other): ?string => $other->label, $series->others);
        $read = static fn(int $others): array => (new DbalReader($connection))->averages(Period::OneHour, self::NOW, [Metric::SYSTEM_CPU, Metric::SYSTEM_MEMORY], 'web1', $others);

        $averages = $read(7);

        static::assertSame(['previous', 'old', 'task'], $labels($averages[Metric::SYSTEM_CPU]), 'a key measured once comes last, one out of the period is left out');
        static::assertSame(['old'], $labels($averages[Metric::SYSTEM_MEMORY]));
        static::assertSame([null], array_values(array_unique($averages[Metric::SYSTEM_MEMORY]->values)));
        static::assertCount(60, $averages[Metric::SYSTEM_CPU]->others[0]->values);
        static::assertEqualsWithDelta(40.0, $averages[Metric::SYSTEM_CPU]->others[0]->values[49], 0.0001);
        static::assertEqualsWithDelta(20.0, $averages[Metric::SYSTEM_CPU]->values[59], 0.0001);
        static::assertSame(['previous'], $labels($read(1)[Metric::SYSTEM_CPU]));
        static::assertSame([], $read(0)[Metric::SYSTEM_CPU]->others);
    }

    #[DataProvider('connections')]
    public function testTheOtherKeysChosenAreTheSameWhileEachWritesInTheCurrentBucketInTurn(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);
        $aggregator = new Aggregator(1000);
        $storage = new DbalStorage($connection, 604800);
        $write = static fn(string $key, int $at) => $storage->store($aggregator->measures([Metric::SYSTEM_CPU => 20.0], $key, $at), $at);
        $chosen = static fn(): array => array_map(
            static fn(OtherSeries $other): ?string => $other->label,
            (new DbalReader($connection))->averages(Period::OneHour, self::NOW, [Metric::SYSTEM_CPU], 'web1', 2)[Metric::SYSTEM_CPU]->others,
        );
        foreach (['web2', 'web3', 'web4', 'web5'] as $key) {
            $write($key, self::NOW - 60);
            $write($key, self::NOW - 120);
        }

        $before = $chosen();

        static::assertCount(2, $before);
        foreach (['web2', 'web3', 'web4', 'web5'] as $key) {
            $write($key, self::NOW);
            static::assertSame($before, $chosen());
        }
    }

    #[DataProvider('connections')]
    public function testAveragesWithoutTheTableAreEmpty(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);

        static::assertEquals([Metric::SYSTEM_CPU => new Series(array_fill(0, 60, null), Period::SixHours->bucketFor(self::NOW), 360)], (new DbalReader($connection))->averages(Period::SixHours, self::NOW, [Metric::SYSTEM_CPU], 'web1'));
    }

    #[DataProvider('connections')]
    public function testKeyTimelinesCountEachKeyBucketByBucket(Connection $connection): void
    {
        $this->seed($connection, [
            $this->failing('GET app_boom', self::NOW - 20, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 15, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 125, \RuntimeException::class),
            $this->failing('POST app_save', self::NOW - 125, \LogicException::class),
            $this->failing('GET app_boom', self::NOW - 3700, \RuntimeException::class),
            $this->request('GET app_home', self::NOW - 20, 20.0, 200, 1000),
        ]);

        $timelines = (new DbalReader($connection))->keyTimelines(Period::OneHour, self::NOW, [Metric::EXCEPTION_COUNT, Metric::EXCEPTION_WHERE_COUNT]);

        static::assertSame([Period::OneHour->bucketFor(self::NOW), 60, 60], [$timelines->lastBucket, $timelines->bucketSeconds, $timelines->length]);
        $classes = self::keyed($timelines->keys[Metric::EXCEPTION_COUNT]);
        static::assertSame([\LogicException::class, \RuntimeException::class], array_keys($classes));
        static::assertSame([57 => 1, 59 => 2], self::ranked($classes[\RuntimeException::class]->counts), 'an exception older than the period is left out');
        static::assertSame([57 => 1], self::ranked($classes[\LogicException::class]->counts));
        static::assertSame(3, $classes[\RuntimeException::class]->count());
        static::assertSame((float) (self::NOW - 15), $classes[\RuntimeException::class]->max);
        static::assertSame(AggregatesTable::keyHash(\RuntimeException::class), $classes[\RuntimeException::class]->hash);

        $places = self::keyed($timelines->keys[Metric::EXCEPTION_WHERE_COUNT]);
        $boom = (new EntryPointKey(Entry::TYPE_REQUEST, 'GET app_boom', \RuntimeException::class))->toString();
        static::assertCount(2, $places);
        static::assertSame([57 => 1, 59 => 2], self::ranked($places[$boom]->counts));
    }

    #[DataProvider('connections')]
    public function testKeyTimelinesNameTheKeyThatHoldsTheRest(Connection $connection): void
    {
        $this->store($connection, [
            new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::EXCEPTION_COUNT, Aggregator::OTHER, 4, 0.0, (float) self::NOW),
        ]);

        $keys = (new DbalReader($connection))->keyTimelines(Period::OneHour, self::NOW, [Metric::EXCEPTION_COUNT])->keys[Metric::EXCEPTION_COUNT];

        static::assertSame([[Aggregator::OTHER, [59 => 4]]], array_map(static fn(KeyTimeline $key): array => [$key->key, $key->counts], $keys));
    }

    #[DataProvider('connections')]
    public function testKeyTimelinesSumEachBucketAndReadTheKeysAskedAlone(Connection $connection): void
    {
        $bucket = Period::OneHour->bucketFor(self::NOW);
        $this->store($connection, [
            new Aggregate(Period::OneHour, $bucket, Metric::HTTP_DURATION, 'api.example.com', 4, 800.0, 400.0),
            new Aggregate(Period::OneHour, $bucket - 120, Metric::HTTP_DURATION, 'api.example.com', 2, 100.5, 60.0),
            new Aggregate(Period::OneHour, $bucket, Metric::HTTP_FAILED, 'api.example.com', 1, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket, Metric::HTTP_DURATION, 'cdn.example.com', 1, 5.0, 5.0),
        ]);
        $reader = new DbalReader($connection);
        $told = static fn(KeyTimeline $key): array => [$key->key, self::ranked($key->counts), self::ranked($key->sums), $key->max];

        $asked = $reader->keyTimelines(Period::OneHour, self::NOW, [Metric::HTTP_DURATION, Metric::HTTP_FAILED], [AggregatesTable::keyHash('api.example.com'), AggregatesTable::keyHash('unknown.example.com')])->keys;

        static::assertSame([['api.example.com', [57 => 2, 59 => 4], [57 => 100.5, 59 => 800.0], 400.0]], array_map($told, $asked[Metric::HTTP_DURATION]));
        static::assertSame([['api.example.com', [59 => 1], [59 => 0.0], 0.0]], array_map($told, $asked[Metric::HTTP_FAILED]));
        static::assertSame(['api.example.com', 'cdn.example.com'], array_keys(self::keyed($reader->keyTimelines(Period::OneHour, self::NOW, [Metric::HTTP_DURATION])->keys[Metric::HTTP_DURATION])));
    }

    #[DataProvider('connections')]
    public function testKeyTimelinesAreEmptyWithoutTheTables(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);

        $timelines = (new DbalReader($connection))->keyTimelines(Period::OneHour, self::NOW, [Metric::EXCEPTION_COUNT]);

        static::assertSame([], $timelines->keys);
        static::assertSame([Period::OneHour->bucketFor(self::NOW), 60, 60], [$timelines->lastBucket, $timelines->bucketSeconds, $timelines->length]);
    }

    #[DataProvider('connections')]
    public function testKeyCountsCountTheKeysOfEachBucketWithoutTheOneThatHoldsTheRest(Connection $connection): void
    {
        $bucket = Period::OneHour->bucketFor(self::NOW);
        $this->store($connection, [
            new Aggregate(Period::OneHour, $bucket, Metric::USER_DURATION, 'alice', 4, 800.0, 400.0),
            new Aggregate(Period::OneHour, $bucket, Metric::USER_DURATION, 'bob', 1, 20.0, 20.0),
            new Aggregate(Period::OneHour, $bucket, Metric::USER_DURATION, Aggregator::OTHER, 9, 90.0, 20.0),
            new Aggregate(Period::OneHour, $bucket, Metric::USER_SLOW, 'carol', 1, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket - 120, Metric::USER_DURATION, 'alice', 2, 100.0, 60.0),
            new Aggregate(Period::OneHour, $bucket - 3600, Metric::USER_DURATION, 'alice', 2, 100.0, 60.0),
            new Aggregate(Period::SixHours, Period::SixHours->bucketFor(self::NOW), Metric::USER_DURATION, 'dave', 2, 100.0, 60.0),
        ]);

        $counts = (new DbalReader($connection))->keyCounts(Period::OneHour, self::NOW, Metric::USER_DURATION);

        static::assertSame([57 => 1, 59 => 2], array_filter($counts->values));
        static::assertCount(60, $counts->values);
        static::assertSame([$bucket, 60], [$counts->lastBucket, $counts->bucketSeconds]);
    }

    #[DataProvider('connections')]
    public function testKeyCountsAreAtZeroWithoutTheTables(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);

        $counts = (new DbalReader($connection))->keyCounts(Period::OneHour, self::NOW, Metric::USER_DURATION);

        static::assertSame(array_fill(0, 60, 0), $counts->values);
        static::assertSame([Period::OneHour->bucketFor(self::NOW), 60], [$counts->lastBucket, $counts->bucketSeconds]);
    }

    #[DataProvider('connections')]
    public function testTheStretchBeforeAPeriodIsReadInTheBucketsOfTheNextOne(Connection $connection): void
    {
        $this->seed($connection, [
            $this->failing('GET app_boom', self::NOW - 20, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 3700, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 5000, \LogicException::class),
            $this->failing('GET app_boom', self::NOW - 7400, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 30000, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 50000, \RuntimeException::class),
        ]);
        $reader = new DbalReader($connection);

        static::assertSame(2, $reader->before(Period::OneHour, self::NOW, [Metric::EXCEPTION_COUNT])?->types[Metric::EXCEPTION_COUNT]->count);
        static::assertSame(1, $reader->before(Period::SixHours, self::NOW, [Metric::EXCEPTION_COUNT])?->types[Metric::EXCEPTION_COUNT]->count);
        static::assertNull($reader->before(Period::OneDay, self::NOW, [Metric::EXCEPTION_COUNT]), 'the buckets of 7 days do not cut 24 hours');
        static::assertNull($reader->before(Period::SevenDays, self::NOW, [Metric::EXCEPTION_COUNT]));
    }

    #[DataProvider('connections')]
    public function testTheStretchBeforeAPeriodCountsNothingOfATypeThatDidNotHappen(Connection $connection): void
    {
        $this->seed($connection, [$this->request('GET app_home', self::NOW - 7400, 20.0, 200, 1000)]);

        static::assertEquals(new Totals(), (new DbalReader($connection))->before(Period::OneHour, self::NOW, [Metric::EXCEPTION_COUNT]));
    }

    #[DataProvider('connections')]
    public function testTheStretchBeforeAPeriodIsUnknownWhenNothingWasStoredBeforeIt(Connection $connection): void
    {
        $this->seed($connection, [
            $this->failing('GET app_boom', self::NOW - 20, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 3700, \RuntimeException::class),
        ]);
        static::assertNull((new DbalReader($connection))->before(Period::OneHour, self::NOW, [Metric::EXCEPTION_COUNT]));

        ConnectionProvider::dropTables($connection);
        static::assertNull((new DbalReader($connection))->before(Period::OneHour, self::NOW, [Metric::EXCEPTION_COUNT]));
    }

    #[DataProvider('connections')]
    public function testTheKeysSeenBeforeAPeriodAreThoseOfTheLongerOnes(Connection $connection): void
    {
        $this->seed($connection, [
            $this->failing('GET app_boom', self::NOW - 20, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 5000, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 20, \LogicException::class),
            $this->failing('GET app_boom', self::NOW - 20, \DomainException::class),
            $this->failing('GET app_boom', self::NOW - 100000, \DomainException::class),
            $this->failing('GET app_boom', self::NOW - 5000, \LengthException::class),
        ]);
        $reader = new DbalReader($connection);
        $hashes = array_map(AggregatesTable::keyHash(...), [\RuntimeException::class, \LogicException::class, \DomainException::class]);

        $seen = $reader->seenBefore(Period::OneHour, self::NOW, Metric::EXCEPTION_COUNT, $hashes);

        static::assertNotNull($seen);
        sort($seen);
        $expected = [$hashes[0], $hashes[2]];
        sort($expected);
        static::assertSame($expected, $seen, 'only the keys asked about, in the buckets of 6 hours as in those of 7 days');
        static::assertSame([], $reader->seenBefore(Period::OneHour, self::NOW, Metric::EXCEPTION_COUNT, []));
        static::assertSame([$hashes[2]], $reader->seenBefore(Period::OneDay, self::NOW, Metric::EXCEPTION_COUNT, $hashes));
        static::assertNull($reader->seenBefore(Period::SevenDays, self::NOW, Metric::EXCEPTION_COUNT, $hashes), 'no longer period');
    }

    #[DataProvider('connections')]
    public function testAKeySeenInTheBucketThatStraddlesTheStartOfThePeriodCountsBeforeIt(Connection $connection): void
    {
        $this->seed($connection, [
            $this->request('GET app_home', self::NOW - 9000, 20.0, 200, 1000),
            $this->failing('GET app_boom', self::NOW - 3600, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 20, \RuntimeException::class),
            $this->failing('GET app_boom', self::NOW - 3500, \LogicException::class),
            $this->failing('GET app_boom', self::NOW - 20, \LogicException::class),
            $this->failing('GET app_boom', self::NOW - 3600, \DomainException::class),
            $this->failing('GET app_boom', self::NOW - 3500, \DomainException::class),
        ]);
        $hashes = array_map(AggregatesTable::keyHash(...), [\RuntimeException::class, \LogicException::class, \DomainException::class]);

        $seen = (new DbalReader($connection))->seenBefore(Period::OneHour, self::NOW, Metric::EXCEPTION_COUNT, $hashes);

        static::assertNotNull($seen);
        sort($seen);
        $expected = [$hashes[0], $hashes[2]];
        sort($expected);
        static::assertSame($expected, $seen, 'the second was only thrown in the part of that bucket the period covers');
    }

    #[DataProvider('connections')]
    public function testTheKeysSeenBeforeAPeriodAreUnknownAfterTheKeyThatHoldsTheRest(Connection $connection): void
    {
        $this->store($connection, [
            new Aggregate(Period::SixHours, Period::SixHours->bucketFor(self::NOW - 9000), Metric::EXCEPTION_COUNT, \RuntimeException::class, 1, 0.0, (float) (self::NOW - 9000)),
            new Aggregate(Period::OneHour, Period::OneHour->bucketFor(self::NOW), Metric::EXCEPTION_COUNT, Aggregator::OTHER, 2, 0.0, (float) self::NOW),
            new Aggregate(Period::SixHours, Period::SixHours->bucketFor(self::NOW), Metric::EXCEPTION_COUNT, Aggregator::OTHER, 2, 0.0, (float) self::NOW),
        ]);
        $reader = new DbalReader($connection);
        $hashes = [AggregatesTable::keyHash(\RuntimeException::class)];

        static::assertSame($hashes, $reader->seenBefore(Period::OneHour, self::NOW, Metric::EXCEPTION_COUNT, $hashes), 'the rest of the period itself hides nothing');

        $this->store($connection, [
            new Aggregate(Period::SixHours, Period::SixHours->bucketFor(self::NOW - 9000), Metric::EXCEPTION_COUNT, Aggregator::OTHER, 4, 0.0, (float) (self::NOW - 9000)),
            new Aggregate(Period::SixHours, Period::SixHours->bucketFor(self::NOW - 9000), Metric::EXCEPTION_COUNT, \RuntimeException::class, 1, 0.0, (float) (self::NOW - 9000)),
        ]);

        static::assertNull($reader->seenBefore(Period::OneHour, self::NOW, Metric::EXCEPTION_COUNT, $hashes), 'nothing tells which classes the rest held');
    }

    #[DataProvider('connections')]
    public function testTheKeysSeenBeforeAPeriodAreUnknownWhenNothingWasStoredBeforeIt(Connection $connection): void
    {
        $this->seed($connection, [$this->failing('GET app_boom', self::NOW - 20, \RuntimeException::class)]);
        $hashes = [AggregatesTable::keyHash(\RuntimeException::class)];

        static::assertNull((new DbalReader($connection))->seenBefore(Period::OneHour, self::NOW, Metric::EXCEPTION_COUNT, $hashes));

        ConnectionProvider::dropTables($connection);
        static::assertNull((new DbalReader($connection))->seenBefore(Period::OneHour, self::NOW, Metric::EXCEPTION_COUNT, $hashes));
    }

    public function testTotalsOfNoTypeAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DbalReader(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])))->totals(Period::OneHour, self::NOW, []);
    }

    /**
     * @param non-empty-list<string> $metricTypes
     * @param list<string>           $keyed
     */
    private function totals(Connection $connection, array $metricTypes, array $keyed = [], Period $period = Period::OneHour): Totals
    {
        return (new DbalReader($connection))->totals($period, self::NOW, $metricTypes, $keyed);
    }

    /**
     * @param array<string, MetricValue> $values
     *
     * @return array<string, array{int, float, float}> sorted by metric type
     */
    private static function flat(array $values): array
    {
        ksort($values, \SORT_STRING);

        return array_map(static fn(MetricValue $value): array => [$value->count, $value->sum, $value->max], $values);
    }

    /**
     * @param array<string, array<string, MetricValue>> $keys
     *
     * @return array<string, array<string, array{int, float, float}>> sorted by metric type and key hash
     */
    private static function flatKeys(array $keys): array
    {
        ksort($keys, \SORT_STRING);

        return array_map(self::flat(...), $keys);
    }

    /**
     * @template T
     *
     * @param array<string, T> $values
     *
     * @return array<string, T>
     */
    private static function byKey(array $values): array
    {
        ksort($values, \SORT_STRING);

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return list<string>
     */
    private static function sortedKeys(array $values): array
    {
        $keys = array_map('strval', array_keys($values));
        sort($keys, \SORT_STRING);

        return $keys;
    }

    /** @param list<Aggregate> $aggregates */
    private function store(Connection $connection, array $aggregates): void
    {
        ConnectionProvider::dropTables($connection);
        (new DbalStorage($connection, 604800))->store($aggregates, self::NOW);
    }

    private function read(Connection $connection, Period $period = Period::OneHour): Report
    {
        return (new DbalReader($connection))->read(new ReportQuery($period, self::NOW, Family::Request, seriesMetric: Metric::REQUEST_DURATION));
    }

    /** @param list<Entry> $entries */
    private function seed(Connection $connection, array $entries): void
    {
        ConnectionProvider::dropTables($connection);
        (new DbalStorage($connection, 604800))->store((new Aggregator(1000))->aggregate($entries), self::NOW);
    }

    /** @return list<Entry> */
    private function currentEntries(): array
    {
        return [
            $this->request('GET app_home', self::NOW - 20, 20.0, 200, 1000),
            $this->request('GET app_home', self::NOW - 15, 40.0, 200, 3000),
            $this->request('GET app_home', self::NOW - 10, 60.0, 500, 2000),
            $this->request('POST app_cart_add', self::NOW - 5, 1500.0, 200, 500),
        ];
    }

    private function failing(string $key, int $startedAt, string $class): Entry
    {
        return new Entry(Entry::TYPE_REQUEST, $key, (float) $startedAt, 10.0, ['status' => 500, 'memory' => 1000], [new Entry(Entry::TYPE_EXCEPTION, $class, (float) $startedAt, 0.0, ['n' => 1])]);
    }

    /**
     * @param list<KeyTimeline> $keys
     *
     * @return array<string, KeyTimeline> by key, in the order of the keys
     */
    private static function keyed(array $keys): array
    {
        $keyed = [];
        foreach ($keys as $key) {
            $keyed[$key->key] = $key;
        }
        ksort($keyed, \SORT_STRING);

        return $keyed;
    }

    /**
     * @template T of int|float
     *
     * @param array<int, T> $counts
     *
     * @return array<int, T> the oldest bucket first
     */
    private static function ranked(array $counts): array
    {
        ksort($counts);

        return $counts;
    }

    private function request(string $key, int $startedAt, float $durationMs, int $status, int $memory): Entry
    {
        return new Entry(Entry::TYPE_REQUEST, $key, (float) $startedAt, $durationMs, ['status' => $status, 'memory' => $memory]);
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
