<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Screen\QueriesDetail;
use Jmonitor\JmonitorBundle\Dashboard\Screen\QueriesScreen;
use Jmonitor\JmonitorBundle\Dashboard\ScreenBuilder;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Donut;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Heading;
use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareList;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class QueriesScreenTest extends TestCase
{
    private const NOW = 1800000000;
    private const SQL = 'SELECT * FROM demo_items WHERE id = ?';
    private const QUERY_ID = '0123456789abcdef';

    public function testTheScreenDeclaresItself(): void
    {
        $screen = $this->screen();

        static::assertSame('queries', $screen->id());
        static::assertSame('Queries', $screen->label());
        static::assertSame('SQL queries run through Doctrine DBAL', $screen->heading());
        static::assertTrue($screen->isAvailable());
        static::assertSame(['problems' => 'desc', 'total' => 'desc', 'count' => 'desc', 'avg' => 'desc', 'max' => 'desc'], $screen->sorts());
    }

    public function testTheScreenIsUnavailableWithoutSqlRecording(): void
    {
        static::assertFalse((new QueriesScreen(false, self::checks(), 100, 10))->isAvailable());
    }

    public function testEverySortReadsTheQueryFamilyInTheDatabase(): void
    {
        $sorts = [
            'problems' => [Metric::QUERY_SLOW, 'count'],
            'total' => [Metric::QUERY_DURATION, 'sum'],
            'count' => [Metric::QUERY_DURATION, 'count'],
            'avg' => [Metric::QUERY_DURATION, 'avg'],
            'max' => [Metric::QUERY_DURATION, 'max'],
        ];

        static::assertSame(array_keys($this->screen()->sorts()), array_keys($sorts));

        foreach ($sorts as $sort => [$metric, $field]) {
            foreach (['desc' => true, 'asc' => false] as $direction => $descending) {
                $reader = $this->reader([$this->query('h1', self::SQL)]);
                $this->screen()->build($reader, Period::SixHours, self::NOW, $sort, $direction);

                static::assertSame([Family::Query, Family::Request, Family::Command, Family::Message], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries), $sort . ' ' . $direction);
                $query = $reader->queries[0];
                static::assertSame(Family::Query, $query->family, $sort);
                static::assertSame(Period::SixHours, $query->period);
                static::assertSame(self::NOW, $query->now);
                static::assertSame($metric, $query->sortMetric, $sort);
                static::assertSame($field, $query->sortField, $sort);
                static::assertSame($descending, $query->descending, $sort . ' ' . $direction);
                static::assertSame(50, $query->limit);
                static::assertSame([Metric::QUERY_DURATION, 'sum'], $query->tie, $sort);
                static::assertSame(Metric::QUERY_DURATION, $query->seriesMetric);
                static::assertCount(1, $reader->totalRequests);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function removedSorts(): iterable
    {
        yield 'slow' => ['slow'];
        yield 'unknown' => ['nope'];
    }

    #[DataProvider('removedSorts')]
    public function testARemovedSortFallsBackToTheDefault(string $sort): void
    {
        $reader = $this->reader([$this->query('h1', 'SELECT 1')]);
        $page = (new ScreenBuilder($reader, true, new MockClock('@' . self::NOW)))->create($this->screen(), '1h', $sort, 'asc');

        static::assertSame('total', $page->sort);
        static::assertSame('desc', $page->direction);
        static::assertSame([], $page->sortQuery(), 'the links of the page ask for no sort');
        static::assertSame(Metric::QUERY_SLOW, $reader->queries[0]->sortMetric);
        static::assertSame('count', $reader->queries[0]->sortField);
        static::assertTrue($reader->queries[0]->descending);
    }

    public function testTheScreenShowsItsCardsWithTheirTablesThenEveryQuery(): void
    {
        $view = $this->build(
            [$this->query('h1', self::SQL, 12, 1500.0, 450.0, 3)],
            nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)],
            labels: [self::QUERY_ID => self::SQL],
        );

        static::assertSame(['Queries', 'SQL time', 'Slow queries', 'Repeated queries'], array_map(static fn(Tile $tile): string => $tile->label, $view->tiles));
        static::assertSame(['queries'], array_map(static fn(Table $table): string => $table->id, $view->tables));
        static::assertSame(
            ['Heading queries-activity', 'DetailRow', 'DetailRow', 'Heading queries-slow', 'DetailRow', 'Table slow', 'Heading queries-repeats', 'DetailRow', 'Table nplus1'],
            array_map(static fn(Heading|DetailRow|Table $part): string => (new \ReflectionClass($part))->getShortName() . ($part instanceof DetailRow ? '' : ' ' . $part->id), $view->detail),
        );
        static::assertNotNull($view->raised);
        static::assertTrue($view->raised->has('queries.slow'));
        static::assertTrue($view->raised->has('queries.repeated'));
        static::assertFalse($view->raised->has('requests.server_errors'));
    }

    public function testTheCellsOfAQuery(): void
    {
        $table = $this->table($this->build([$this->query('h1', self::SQL, 12, 60.0, 30.0, 2)]));
        $row = $table->rows[0];

        static::assertSame('queries', $table->id);
        static::assertSame('All queries', $table->title);
        static::assertTrue($table->titled);
        static::assertSame('query', $table->noun);
        static::assertSame('queries', $table->nounFor(2));
        static::assertSame(
            [
                ['sql', 'Query', false, null, null],
                ['executions', 'Runs', true, 'count', null],
                ['total', 'Total time', true, 'total', 'Runs × average.'],
                ['avg', 'Avg', true, 'avg', null],
                ['max', 'Max', true, 'max', null],
                ['problems', 'Problems', false, 'problems', null],
            ],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort, $column->definition], $table->columns),
        );
        static::assertSame('h1', $row->key);
        static::assertSame(['data-jm-query' => 'h1', 'data-jm-executions' => '12'], $row->attributes);
        static::assertFalse($row->muted);
        static::assertSame(
            ['sql' => self::SQL, 'executions' => '12', 'total' => '60 ms', 'avg' => '5 ms', 'max' => '30 ms', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame('sql', $row->cells['sql']->kind);
        static::assertSame('bar', $row->cells['total']->kind);
        static::assertSame('tags', $row->cells['problems']->kind);
        static::assertSame([['2 slow', 'warn', null, null]], self::tags($row));
        static::assertSame('warn', $row->cells['max']->tone);
        static::assertNull($row->cells['total']->tone);
    }

    public function testAQueryWithoutSlowExecutionIsNotHighlighted(): void
    {
        $row = $this->table($this->build([$this->query('h1', self::SQL, 3, 6.0, 3.0)]))->rows[0];

        static::assertSame([], $row->cells['problems']->tags);
        static::assertNull($row->cells['max']->tone);
    }

    public function testAQueryWhoseTextIsNotStoredYetSaysSo(): void
    {
        $row = $this->table($this->build([$this->query('h1', null)]))->rows[0];

        static::assertSame('(query text unavailable)', $row->cells['sql']->text);
        static::assertSame('text', $row->cells['sql']->kind);
        static::assertSame('zero', $row->cells['sql']->tone);
        static::assertSame('h1', $row->attributes['data-jm-query']);
    }

    public function testOtherQueriesComeLastAndTheRestIsCounted(): void
    {
        $other = new ReportRow('ho', Aggregator::OTHER, null, [Metric::QUERY_DURATION => new MetricValue(50, 500.0, 40.0)]);
        $table = $this->table($this->build([$this->query('h1', 'SELECT 1'), $this->query('h2', 'SELECT 2')], other: $other, keyCount: 130));

        static::assertCount(3, $table->rows);
        static::assertSame(['h1', 'h2', 'ho'], array_map(static fn(Row $row): string => $row->key, $table->rows));
        static::assertTrue($table->rows[2]->muted);
        static::assertSame('Other queries', $table->rows[2]->cells['sql']->text);
        static::assertSame('text', $table->rows[2]->cells['sql']->kind);
        static::assertSame('50', $table->rows[2]->cells['executions']->text);
        static::assertSame(128, $table->remaining);
    }

    public function testTheRemainingRowsFollowTheKeysOfTheSortMetric(): void
    {
        $table = $this->table($this->build([$this->query('h1', 'SELECT 1', slow: 1)], 'problems', keyCount: 1));

        static::assertSame(0, $table->remaining);
    }

    public function testTheTableOfQueriesShowsItsLineOfTitleWhateverTheSort(): void
    {
        $rows = [$this->query('h1', 'SELECT 1')];

        foreach ([['total', 'desc'], ['total', 'asc'], ['count', 'desc'], ['problems', 'desc']] as [$sort, $direction]) {
            $table = $this->table($this->build($rows, $sort, $direction));

            static::assertTrue($table->titled, $sort . ' ' . $direction);
        }
    }

    public function testTheBarIsTheShareOfTheLargestTotalShown(): void
    {
        $rows = [$this->query('h1', 'SELECT 1', 4, 200.0), $this->query('h2', 'SELECT 2', 1, 50.0)];
        $other = new ReportRow('ho', Aggregator::OTHER, null, [Metric::QUERY_DURATION => new MetricValue(9, 400.0, 100.0)]);

        $table = $this->table($this->build($rows, other: $other));
        static::assertSame(['50', '13', '100'], array_map(static fn(Row $row): string => $row->cells['total']->data['share'], $table->rows));
        static::assertSame(['200 ms', '50 ms', '400 ms'], array_map(static fn(Row $row): string => $row->cells['total']->text, $table->rows));

        static::assertSame(['100', '25'], array_map(static fn(Row $row): string => $row->cells['total']->data['share'], $this->table($this->build($rows))->rows));

        $table = $this->table($this->build([$this->query('h1', 'SELECT 1', 2, 0.0, 0.0), $this->query('h2', 'SELECT 2', 1, 0.0, 0.0)]));
        static::assertSame(['0', '0'], array_map(static fn(Row $row): string => $row->cells['total']->data['share'], $table->rows));
    }

    public function testTheTagsSaySlowThenNPlusOneWhichLeadsToTheTableOfRepeatedQueries(): void
    {
        $other = new ReportRow('ho', Aggregator::OTHER, self::SQL, [
            Metric::QUERY_DURATION => new MetricValue(50, 500.0, 400.0),
            Metric::QUERY_SLOW => new MetricValue(3, 0.0, 0.0),
        ]);
        $view = $this->build(
            [$this->query('h1', self::SQL, 12, 1500.0, 150.0, 1234), $this->query('h2', 'SELECT 2', 3, 300.0, 150.0, 1), $this->query('h3', self::SQL), $this->query('h4', 'SELECT 4')],
            other: $other,
            nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)],
            labels: [self::QUERY_ID => self::SQL],
        );

        static::assertSame(
            [
                [['1,234 slow', 'warn', null, null], ['N+1', 'warn', null, 'nplus1']],
                [['1 slow', 'warn', null, null]],
                [['N+1', 'warn', null, 'nplus1']],
                [],
                [['3 slow', 'warn', null, null]],
            ],
            array_map(self::tags(...), $this->table($view)->rows),
        );
        static::assertSame(['slow', 'nplus1'], self::listedTables($view));
    }

    public function testARepeatedQueryWithoutItsTextIsNotTagged(): void
    {
        $view = $this->build(
            [$this->query('h1', self::SQL), $this->query(self::QUERY_ID, null)],
            nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)],
        );

        static::assertSame([[], []], array_map(self::tags(...), $this->table($view)->rows));
        static::assertSame('(query text unavailable)', self::listed($view, 'nplus1')->rows[0]->cells['sql']->text);
    }

    public function testTheTilesDefineTheirFigures(): void
    {
        $series = range(1, 60);
        $view = (new QueriesScreen(true, self::checks(), 250, 7))->build(
            $this->reader([$this->query('h1', 'SELECT 1', 12, 60.0, 30.0, 2), $this->query('h2', 'SELECT 2', 3, 1500.0, 900.0, 1)], series: $series, nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)], totals: self::totals(25, 1600.0, 3)),
            Period::SixHours,
            self::NOW,
            'total',
            'desc',
        );

        static::assertSame(
            [
                ['Queries', '25', '', null, null, null, $series],
                ['SQL time', '1.6 s', 'Time your code spent waiting for the database.', null, null, null, []],
                ['Slow queries', '3', '250 ms or more.', ['Warning', 'warn'], null, 'slow', []],
                ['Repeated queries', '1', 'The same SELECT 7 times or more in one request, command, message or task.', ['Warning', 'warn'], null, 'nplus1', []],
            ],
            array_map(self::tile(...), $view->tiles),
        );
    }

    public function testTilesWithoutSlowOrRepeatedQueriesSayZeroWithoutTagNorLink(): void
    {
        $view = $this->build([$this->query('h1', 'SELECT 1')]);

        static::assertSame(
            [
                ['Slow queries', '0', '100 ms or more.', null, null, null, []],
                ['Repeated queries', '0', 'The same SELECT 10 times or more in one request, command, message or task.', null, null, null, []],
            ],
            array_map(self::tile(...), \array_slice($view->tiles, 2)),
        );
    }

    public function testEachProblemTileIsRaisedAlone(): void
    {
        $slow = $this->build([$this->query('h1', 'SELECT 1', 3, 600.0, 300.0, 2)]);

        static::assertSame([['Warning', 'warn'], null], [self::tile($slow->tiles[2])[3], self::tile($slow->tiles[3])[3]]);
        static::assertSame(['slow', null], [$slow->tiles[2]->table, $slow->tiles[3]->table]);

        $repeated = $this->build([$this->query('h1', 'SELECT 1')], nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)]);

        static::assertSame([null, ['Warning', 'warn']], [self::tile($repeated->tiles[2])[3], self::tile($repeated->tiles[3])[3]]);
        static::assertSame([null, 'nplus1'], [$repeated->tiles[2]->table, $repeated->tiles[3]->table]);
        static::assertNull($repeated->tiles[3]->sort);
    }

    public function testEachProblemTileCarriesTheSeverityOfItsOwnCheck(): void
    {
        $rows = [$this->query('h1', 'SELECT 1', 3, 600.0, 300.0, 2)];
        $nPlusOne = [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)];

        foreach ([[Severity::Critical, Severity::Warning], [Severity::Warning, Severity::Critical]] as [$slow, $repeated]) {
            $checks = new ApplicationChecks([self::withSeverity(new SlowQueriesCheck(), $slow), self::withSeverity(new RepeatedQueriesCheck(), $repeated)]);
            $view = (new QueriesScreen(true, $checks, 100, 10))->build($this->reader($rows, nPlusOne: $nPlusOne), Period::OneHour, self::NOW, 'total', 'desc');

            static::assertSame(
                [[$slow->label(), $slow->tone()], [$repeated->label(), $repeated->tone()]],
                [self::tile($view->tiles[2])[3], self::tile($view->tiles[3])[3]],
            );
        }
    }

    public function testTheThresholdOfSlowQueriesIsWrittenAsADuration(): void
    {
        $view = (new QueriesScreen(true, self::checks(), 1000, 10))->build($this->reader([$this->query('h1', 'SELECT 1')]), Period::OneHour, self::NOW, 'total', 'desc');

        static::assertSame('1.0 s or more.', $view->tiles[2]->definition);
    }

    public function testTheTilesTakeTheTotalsOfThePeriodAndNotTheRowsShownWhateverTheSort(): void
    {
        $rows = [$this->query('h1', 'SELECT 1', 12, 600.0, 90.0, 0), $this->query('h2', 'SELECT 2', 3, 300.0, 200.0, 2)];

        foreach (array_keys($this->screen()->sorts()) as $sort) {
            foreach (['desc', 'asc'] as $direction) {
                $view = $this->screen()->build($this->reader($rows, keyCount: 250, series: [1, 2], totals: self::totals(500, 4200.0, 17)), Period::OneHour, self::NOW, $sort, $direction);

                static::assertSame(['500', '4.2 s', '17'], [$view->tiles[0]->value, $view->tiles[1]->value, $view->tiles[2]->value], $sort . ' ' . $direction);
                static::assertSame('warn', $view->tiles[2]->tag?->tone);
            }
        }

        $view = $this->build($rows, totals: []);
        static::assertSame(['0', '<1 ms', '0'], [$view->tiles[0]->value, $view->tiles[1]->value, $view->tiles[2]->value]);
    }

    public function testTheTilesCountTheOtherQueries(): void
    {
        $other = new ReportRow('ho', Aggregator::OTHER, null, [
            Metric::QUERY_DURATION => new MetricValue(50, 1500.0, 400.0),
            Metric::QUERY_SLOW => new MetricValue(3, 0.0, 0.0),
        ]);
        $view = $this->build([$this->query('h1', 'SELECT 1', 2, 10.0, 6.0, 1)], other: $other);

        static::assertSame(['52', '1.5 s', '4'], [$view->tiles[0]->value, $view->tiles[1]->value, $view->tiles[2]->value]);
        static::assertSame(['1 slow'], array_map(static fn(Tag $tag): string => $tag->text, $this->table($view)->rows[0]->cells['problems']->tags));
        static::assertSame(['3 slow'], array_map(static fn(Tag $tag): string => $tag->text, $this->table($view)->rows[1]->cells['problems']->tags));
    }

    /**
     * @return iterable<string, array{list<ReportRow>, ?ReportRow, int, string}>
     */
    public static function repeatedCounts(): iterable
    {
        $one = self::repeat('n1', 'GET app_home');
        $two = self::repeat('n2', 'POST app_cart');
        $unreadable = new ReportRow('n3', 'malformed', 'malformed', [Metric::NPLUS1_CALLS => new MetricValue(1, 10.0, 10.0)]);
        $other = new ReportRow('no', Aggregator::OTHER, null, [Metric::NPLUS1_CALLS => new MetricValue(4, 60.0, 20.0)]);

        yield 'one' => [[$one], null, 1, '1'];
        yield 'two' => [[$one, $two], null, 2, '2'];
        yield 'beyond the lines read' => [[$one], null, 130, '130'];
        yield 'a line whose key does not read' => [[$one, $unreadable], null, 2, '2'];
        yield 'the other key alone' => [[], $other, 0, '1'];
        yield 'one and the other key' => [[$one], $other, 1, '2'];
        yield 'two and the other key' => [[$one, $two], $other, 2, '3'];
    }

    /**
     * @param list<ReportRow> $nPlusOne
     */
    #[DataProvider('repeatedCounts')]
    public function testTheRepeatedQueriesTileCountsAsItsCheck(array $nPlusOne, ?ReportRow $other, int $keyCount, string $tile): void
    {
        $repeated = new Report($nPlusOne, $other, $keyCount);
        $view = $this->build([$this->query('h1', 'SELECT 1')], nPlusOne: $nPlusOne, nPlusOneKeyCount: $keyCount, nPlusOneOther: $other);

        static::assertSame((string) RepeatedQueriesCheck::count($repeated), $tile);
        static::assertSame($tile, $view->tiles[3]->value);
        static::assertSame(['Warning', 'warn'], self::tile($view->tiles[3])[3]);
        static::assertSame('nplus1', $view->tiles[3]->table);
    }

    public function testNoCulpritIsReadWhateverTheSort(): void
    {
        $rows = [$this->query('h1', self::SQL, 12, 1500.0, 450.0, 3), $this->query('h2', 'SELECT 2', 3, 300.0, 150.0, 1)];

        foreach ([['problems', 'desc'], ['problems', 'asc'], ['total', 'desc'], ['count', 'desc'], ['avg', 'asc']] as [$sort, $direction]) {
            $reader = $this->reader($rows);
            $view = $this->screen()->build($reader, Period::OneHour, self::NOW, $sort, $direction);

            static::assertNotContains(Family::NPlusOne, array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries), $sort . ' ' . $direction);
            static::assertCount(1, $reader->totalRequests, $sort . ' ' . $direction);
            static::assertSame('4', $view->tiles[2]->value);
            static::assertNotNull($view->raised);
            static::assertTrue($view->raised->has('queries.slow'));
        }
    }

    public function testTheRepeatedQueriesAreNotReadWhenNoneIsRaised(): void
    {
        $reader = $this->reader([$this->query('h1', self::SQL, 12, 1500.0, 450.0, 3)]);

        $view = $this->screen()->build($reader, Period::OneHour, self::NOW, 'problems', 'desc');

        static::assertSame([Family::Query, Family::Request, Family::Command, Family::Message], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries));
        static::assertSame([], $reader->labelRequests);
        static::assertCount(1, $reader->totalRequests);
        static::assertSame(['slow'], self::listedTables($view));
        static::assertSame('0', $view->tiles[3]->value);
    }

    public function testTheRepeatedQueriesAreReadAsTheirCheckReadsThem(): void
    {
        $reader = $this->reader([$this->query('h1', self::SQL)], nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)], labels: [self::QUERY_ID => self::SQL]);

        $view = $this->screen()->build($reader, Period::SixHours, self::NOW, 'problems', 'desc');

        static::assertSame([Family::NPlusOne, Family::Query, Family::Request, Family::Command, Family::Message], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries));
        static::assertEquals(RepeatedQueriesCheck::query(Period::SixHours, self::NOW), $reader->queries[0]);
        static::assertSame([self::QUERY_ID], $reader->queries[1]->marked, 'the database ranks them after the slow ones');
        static::assertNull($view->sort);
        static::assertSame([[self::QUERY_ID]], $reader->labelRequests);
        static::assertCount(1, $reader->totalRequests);
        static::assertSame(['nplus1'], self::listedTables($view));
    }

    public function testWithoutCheckTheRaisedChecksAreStillGiven(): void
    {
        $view = $this->build([$this->query('h1', 'SELECT 1')], period: Period::SixHours);

        static::assertNotNull($view->raised);
        static::assertFalse($view->raised->any());
    }

    public function testAnEmptyScreenHasNeitherTileNorASecondTable(): void
    {
        $reader = $this->reader([]);

        $view = $this->screen()->build($reader, Period::OneHour, self::NOW, 'total', 'desc');

        static::assertTrue($view->isEmpty());
        static::assertSame([], $view->tiles);
        static::assertCount(1, $view->tables);
        static::assertSame('queries', $view->tables[0]->id);
        static::assertSame(['title' => 'No queries recorded yet', 'text' => 'SQL queries run through Doctrine DBAL show up here within a few seconds.'], $view->emptyState);
    }

    public function testTheQueriesAreSplitByStatementAndWhatIsLeftIsOther(): void
    {
        $count = static fn(int $queries): MetricValue => new MetricValue($queries, 0.0, 0.0);
        $reader = $this->reader([$this->query('h1', self::SQL, 90, 500.0, 20.0)]);
        $reader->timeline = [
            Metric::QUERY_DURATION => [58 => $count(40), 59 => $count(60)],
            'statement.select' => [58 => $count(30), 59 => $count(50)],
            'statement.insert' => [59 => $count(6)],
            'statement.update' => [58 => $count(4)],
        ];

        $view = $this->screen()->build($reader, Period::OneHour, self::NOW, 'total', 'desc', ['insert', 'nope']);

        static::assertSame([[Period::OneHour, self::NOW, QueriesDetail::metrics()]], $reader->timelineRequests);
        static::assertSame(['hide' => 'insert'], $view->query);

        $donut = self::card($view, 'queries-activity')->zones[0]->parts[0];
        static::assertInstanceOf(Donut::class, $donut);
        static::assertSame(['Queries', '100', 'queries'], [$donut->label, $donut->total, $donut->noun], 'the whole is the one of the buckets its parts are read in');
        static::assertSame(
            [['select', 'SELECT', 80, '80', "80\u{a0}%"], ['insert', 'INSERT', 6, '6', "6\u{a0}%"], ['update', 'UPDATE', 4, '4', "4\u{a0}%"], ['delete', 'DELETE', 0, '0', "0\u{a0}%"], ['other', 'Other', 10, '10', "10\u{a0}%"]],
            array_map(static fn(ShareLine $share): array => [$share->kind, $share->name, $share->count, $share->value, $share->share], $donut->shares),
        );
        static::assertSame([['Average rate', '1.7 / min'], ['Peak', '60 / min']], array_map(static fn(Figure $figure): array => [$figure->label, $figure->value], $donut->figures));

        $plot = self::card($view, 'queries-activity-plot')->zones[0]->parts[0];
        static::assertInstanceOf(Plot::class, $plot);
        static::assertSame([Plot::LINES, 'hide'], [$plot->kind, $plot->parameter]);
        static::assertSame(
            [['select', 'SELECT', 30, 50, false], ['insert', 'INSERT', 0, 6, true], ['update', 'UPDATE', 4, 0, false], ['delete', 'DELETE', 0, 0, false], ['other', 'Other', 6, 4, false]],
            array_map(static fn(PlotSeries $series): array => [$series->kind, $series->label, $series->values[58], $series->values[59], $series->hidden], $plot->series),
        );
    }

    public function testNothingIsOtherWhenEveryQueryHasItsStatement(): void
    {
        $reader = $this->reader([$this->query('h1', self::SQL, 9, 500.0, 20.0)]);
        $reader->timeline = [
            Metric::QUERY_DURATION => [59 => new MetricValue(9, 0.0, 0.0)],
            'statement.select' => [59 => new MetricValue(8, 0.0, 0.0)],
            'statement.delete' => [59 => new MetricValue(2, 0.0, 0.0)],
        ];

        $view = $this->screen()->build($reader, Period::OneHour, self::NOW, 'total', 'desc', ['other']);

        $donut = self::card($view, 'queries-activity')->zones[0]->parts[0];
        $plot = self::card($view, 'queries-activity-plot')->zones[0]->parts[0];
        static::assertInstanceOf(Donut::class, $donut);
        static::assertInstanceOf(Plot::class, $plot);
        static::assertSame(['select', 'insert', 'update', 'delete'], array_map(static fn(ShareLine $share): string => $share->kind, $donut->shares));
        static::assertSame(['select', 'insert', 'update', 'delete'], array_map(static fn(PlotSeries $series): string => $series->kind, $plot->series));
    }

    public function testTheSlowQueriesShowFiveOfThemUntilAllAreAsked(): void
    {
        $rows = array_map(fn(int $rank): ReportRow => $this->query('h' . $rank, 'SELECT ' . $rank, 20, 2000.0, 400.0, 8 - $rank), range(1, 7));
        $rows[] = $this->query('h8', 'SELECT 8', 20, 200.0, 40.0);
        $build = fn(array $whole): ScreenView => $this->screen()->build($this->reader($rows), Period::OneHour, self::NOW, 'problems', 'desc', [], $whole);

        $folded = self::listed($build([]), 'slow');

        static::assertSame(['Slow queries', false, true, 0], [$folded->title, $folded->titled, $folded->wide, $folded->remaining]);
        static::assertSame(['sql', 'slow', 'executions', 'avg', 'max'], array_map(static fn(Column $column): string => $column->id, $folded->columns));
        static::assertSame([null, null, null, null, null], array_map(static fn(Column $column): ?string => $column->sort, $folded->columns));
        static::assertSame(['h1', 'h2', 'h3', 'h4', 'h5'], array_map(static fn(Row $row): string => $row->key, $folded->rows));
        static::assertNotNull($folded->fold);
        static::assertSame(['all', 'slow', false, 'Show all 7'], [$folded->fold->parameter, $folded->fold->toggle, $folded->fold->open, $folded->fold->label]);
        static::assertSame(
            ['SELECT 1', '7', '100', '20', '100 ms', '400 ms'],
            [$folded->rows[0]->cells['sql']->text, $folded->rows[0]->cells['slow']->text, $folded->rows[0]->cells['slow']->data['share'], $folded->rows[0]->cells['executions']->text, $folded->rows[0]->cells['avg']->text, $folded->rows[0]->cells['max']->text],
        );
        static::assertSame(['data-jm-slow-query' => 'h1', 'data-jm-slow' => '7'], $folded->rows[0]->attributes);
        static::assertSame([], $build([])->query);

        $view = $build(['nope', 'slow']);
        $whole = self::listed($view, 'slow');

        static::assertCount(7, $whole->rows);
        static::assertNotNull($whole->fold);
        static::assertSame(['', true, 'Show fewer'], [$whole->fold->toggle, $whole->fold->open, $whole->fold->label]);
        static::assertSame(['all' => 'slow'], $view->query);
        static::assertSame('slow,nplus1', self::listed($build(['nplus1']), 'slow')->fold?->toggle, 'a table already whole stays so');

        $few = self::listed($this->build(\array_slice($rows, 0, 5), sort: 'problems'), 'slow');

        static::assertCount(5, $few->rows);
        static::assertNull($few->fold);
    }

    public function testTheSlowRunsOfTheQueriesNotTrackedOneByOneAreListedLast(): void
    {
        $other = new ReportRow('other', Aggregator::OTHER, null, [Metric::QUERY_DURATION => new MetricValue(40, 9000.0, 800.0), Metric::QUERY_SLOW => new MetricValue(12, 0.0, 0.0)]);

        $view = $this->build([$this->query('h1', self::SQL, 20, 2000.0, 400.0, 3)], 'problems', other: $other);
        $table = self::listed($view, 'slow');

        static::assertSame(['h1', 'other'], array_map(static fn(Row $row): string => $row->key, $table->rows));
        static::assertSame([false, true], array_map(static fn(Row $row): bool => $row->muted, $table->rows));
        static::assertSame(['Other queries', '12', '100', '40'], [$table->rows[1]->cells['sql']->text, $table->rows[1]->cells['slow']->text, $table->rows[1]->cells['slow']->data['share'], $table->rows[1]->cells['executions']->text]);
        static::assertSame('25', $table->rows[0]->cells['slow']->data['share']);
        static::assertSame([['Share of the queries', "25\u{a0}%"], ['Distinct queries', '1+'], ['Slowest', '800 ms']], self::figures(self::card($view, 'queries-slow')));

        $alone = $this->build([$this->query('h1', self::SQL, 20, 100.0, 9.0)], other: $other);

        static::assertSame(['other'], array_map(static fn(Row $row): string => $row->key, self::listed($alone, 'slow')->rows), 'the check then still leads to a table');
        static::assertSame('slow', $alone->tiles[2]->table);
    }

    public function testATagOfARepeatedQueryAsksForTheWholeOfTheTableItLeadsTo(): void
    {
        $view = $this->build([$this->query(self::QUERY_ID, self::SQL, 12)], 'problems', nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)], labels: [self::QUERY_ID => self::SQL]);
        $tags = $this->table($view)->rows[0]->cells['problems']->tags;

        static::assertSame([['N+1', 'nplus1', true]], array_map(static fn(Tag $tag): array => [$tag->text, $tag->table, $tag->whole], $tags));
    }

    public function testTheSlowQueriesAreReadAgainUnlessTheScreenAlreadyListsThemFirst(): void
    {
        $rows = [$this->query('h1', self::SQL, 12, 1500.0, 450.0, 3), $this->query('h2', 'SELECT 2', 3, 300.0, 150.0)];
        $families = static fn(FixedReader $reader): array => array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries);

        $reader = $this->reader($rows);
        $view = $this->screen()->build($reader, Period::OneHour, self::NOW, 'problems', 'desc');

        static::assertSame([Family::Query, Family::Request, Family::Command, Family::Message], $families($reader));
        static::assertSame(['h1'], array_map(static fn(Row $row): string => $row->key, self::listed($view, 'slow')->rows));

        foreach ([['problems', 'asc'], ['total', 'desc'], ['max', 'asc']] as [$sort, $direction]) {
            $reader = $this->reader($rows);
            $this->screen()->build($reader, Period::SixHours, self::NOW, $sort, $direction);

            static::assertSame([Family::Query, Family::Query, Family::Request, Family::Command, Family::Message], $families($reader), $sort . ' ' . $direction);
            static::assertEquals(new ReportQuery(Period::SixHours, self::NOW, Family::Query, Metric::QUERY_SLOW, 'count', true, 50, tie: [Metric::QUERY_DURATION, 'sum']), $reader->queries[1]);
        }

        $reader = $this->reader($rows);
        $ignoring = new QueriesScreen(true, new ApplicationChecks([new SlowQueriesCheck(), new RepeatedQueriesCheck()], ['queries.slow']), 100, 10);
        $view = $ignoring->build($reader, Period::OneHour, self::NOW, 'problems', 'desc');

        static::assertSame([Family::Query, Family::Query, Family::Request, Family::Command, Family::Message], $families($reader), 'the screen then lists the repeated queries first');
        static::assertSame(['slow'], self::listedTables($view), 'an ignored check keeps its figures');

        $reader = $this->reader([$this->query('h1', self::SQL)]);
        $this->screen()->build($reader, Period::OneHour, self::NOW, 'total', 'desc');

        static::assertSame([Family::Query, Family::Request, Family::Command, Family::Message], $families($reader), 'no slow query, nothing to list');
    }

    public function testTheRepeatedQueriesShowFiveOfThemUntilAllAreAsked(): void
    {
        $repeats = array_map(fn(int $rank): ReportRow => $this->nPlusOne('n' . $rank, 'GET app_' . $rank, self::QUERY_ID), range(1, 7));
        $build = fn(array $whole, ?int $keyCount = null): ScreenView => $this->screen()->build(
            $this->reader([$this->query('h1', self::SQL)], nPlusOne: $repeats, nPlusOneKeyCount: $keyCount, labels: [self::QUERY_ID => self::SQL]),
            Period::OneHour,
            self::NOW,
            'total',
            'desc',
            [],
            $whole,
        );

        $folded = self::listed($build([]), 'nplus1');

        static::assertCount(5, $folded->rows);
        static::assertNotNull($folded->fold);
        static::assertSame(['all', 'nplus1', false, 'Show all 7', 0], [$folded->fold->parameter, $folded->fold->toggle, $folded->fold->open, $folded->fold->label, $folded->remaining]);

        $capped = self::listed($build([], 60), 'nplus1');

        static::assertSame(['Show the first 7', 0], [$capped->fold?->label, $capped->remaining], 'the rows beyond those read are only counted once the table is whole');

        $view = $build(['slow', 'nplus1'], 60);
        $whole = self::listed($view, 'nplus1');

        static::assertCount(7, $whole->rows);
        static::assertSame(['slow', true, 'Show fewer', 53], [$whole->fold?->toggle, $whole->fold?->open, $whole->fold?->label, $whole->remaining]);
        static::assertSame(['all' => 'slow,nplus1'], $view->query);
    }

    public function testAHeadingCarriesTheSeverityOfItsCheckWhileItIsRaised(): void
    {
        $marks = static fn(ScreenView $view): array => array_map(
            static fn(Heading $heading): array => [$heading->id, $heading->title, $heading->mark === null ? null : [$heading->mark->tone, $heading->mark->label]],
            array_values(array_filter($view->detail, static fn(Heading|DetailRow|Table $part): bool => $part instanceof Heading)),
        );
        $rows = [$this->query('h1', self::SQL, 12, 1500.0, 450.0, 3)];
        $repeats = [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)];

        static::assertSame(
            [['queries-activity', 'Activity', null], ['queries-slow', 'Slow queries', ['warn', 'Warning']], ['queries-repeats', 'Repeated queries (N+1)', ['warn', 'Warning']]],
            $marks($this->build($rows, nPlusOne: $repeats, labels: [self::QUERY_ID => self::SQL])),
        );
        static::assertSame([null, null, null], array_column($marks($this->build([$this->query('h1', self::SQL)])), 2));

        $ignoring = new QueriesScreen(true, new ApplicationChecks([new SlowQueriesCheck(), new RepeatedQueriesCheck()], ['queries.slow']), 100, 10);
        $view = $ignoring->build($this->reader($rows), Period::OneHour, self::NOW, 'total', 'desc');

        static::assertSame([null, null, null], array_column($marks($view), 2));
        static::assertSame('3', self::big(self::card($view, 'queries-slow'))->value, 'the figure stays');
    }

    public function testTheCardsOfTheSlowAndTheRepeatedQueries(): void
    {
        $view = (new QueriesScreen(true, self::checks(), 250, 7))->build(
            $this->reader(
                [$this->query('h1', 'SELECT 1', 120, 6000.0, 900.0, 4), $this->query('h2', 'SELECT 2', 80, 1500.0, 1250.0, 2), $this->query('h3', 'SELECT 3', 800, 800.0, 3.0)],
                nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID, 3, 40.0, 15.0, 90.0), $this->nPlusOne('n2', 'POST app_cart', self::QUERY_ID, 1, 10.0, 10.0, 5.0)],
                labels: [self::QUERY_ID => self::SQL],
            ),
            Period::OneHour,
            self::NOW,
            'problems',
            'desc',
        );

        $slow = self::card($view, 'queries-slow');
        $repeated = self::card($view, 'queries-repeats');

        static::assertTrue($slow->untitled);
        static::assertSame(['250 ms or more', '6'], [self::big($slow)->label, self::big($slow)->value]);
        static::assertSame([['Share of the queries', "0.6\u{a0}%"], ['Distinct queries', '2'], ['Slowest', '1.3 s']], self::figures($slow));
        static::assertSame(['repeated queries', '2'], [self::big($repeated)->label, self::big($repeated)->value]);
        static::assertSame([['Share of the queries', "5\u{a0}%"], ['Queries run', '50'], ['Most repeats at once', '15']], self::figures($repeated));

        foreach (['queries-slow-plot' => ['queries-slow', 'slow'], 'queries-repeats-plot' => ['queries-repeats', 'repeats']] as $key => [$id, $kind]) {
            $plot = self::card($view, $key)->zones[0]->parts[0];
            static::assertInstanceOf(Plot::class, $plot);
            static::assertSame([$id, Plot::BARS, [$kind], []], [$plot->id, $plot->kind, array_map(static fn(PlotSeries $series): string => $series->kind, $plot->series), $plot->keys()]);
        }

        $config = self::card($view, 'queries-config');
        static::assertTrue($config->aside);
        static::assertSame([['sql.slow_threshold', '250 ms'], ['sql.n_plus_one_threshold', '7']], self::figures($config));
    }

    public function testWhereTheSqlTimeGoesRanksRequestsCommandsAndMessagesTogether(): void
    {
        $spent = static fn(string $key, string $metric, float $ms): ReportRow => new ReportRow(hash('xxh64', $key), $key, null, [$metric => new MetricValue(1, $ms, $ms)]);
        $queries = new Report([$this->query('h1', self::SQL, 100, 10000.0, 20.0)], null, 1, null, [Metric::QUERY_DURATION => new MetricValue(100, 10000.0, 20.0)]);
        $reports = [
            Family::Request->value => new Report([$spent('GET app_search', Metric::REQUEST_SQL_TIME, 4000.0), $spent('GET app_home', Metric::REQUEST_SQL_TIME, 500.0), $spent('GET app_static', Metric::REQUEST_SQL_TIME, 0.0), $spent('GET app_cart', Metric::REQUEST_SQL_TIME, 250.0)]),
            Family::Command->value => new Report([$spent('app:import', Metric::COMMAND_SQL_TIME, 3000.0), $spent('app:purge', Metric::COMMAND_SQL_TIME, 100.0)]),
            Family::Message->value => new Report([$spent('App\\Message\\Index', Metric::MESSAGE_SQL_TIME, 1000.0)]),
        ];
        $reader = new FixedReader(static fn(ReportQuery $query): Report => $reports[$query->family->value] ?? $queries);

        $view = $this->screen()->build($reader, Period::SixHours, self::NOW, 'total', 'desc');

        static::assertEquals(
            [new ReportQuery(Period::SixHours, self::NOW, Family::Request, metrics: [Metric::REQUEST_SQL_TIME]), new ReportQuery(Period::SixHours, self::NOW, Family::Command, metrics: [Metric::COMMAND_SQL_TIME]), new ReportQuery(Period::SixHours, self::NOW, Family::Message, metrics: [Metric::MESSAGE_SQL_TIME])],
            \array_slice($reader->queries, 1),
        );

        $card = self::card($view, 'queries-entry-points');
        $list = $card->zones[0]->parts[0];
        static::assertSame(['Where the SQL time goes', 2], [$card->title, $card->weight]);
        static::assertInstanceOf(ShareList::class, $list);
        static::assertSame(
            [['GET app_search', '4.0 s', "40\u{a0}%"], ['app:import', '3.0 s', "30\u{a0}%"], ['App\\Message\\Index', '1.0 s', "10\u{a0}%"], ['GET app_home', '500 ms', "5\u{a0}%"], ['GET app_cart', '250 ms', "2.5\u{a0}%"]],
            array_map(static fn(ShareLine $line): array => [$line->name, $line->value, $line->share], $list->lines),
        );

        static::assertSame([], self::card($this->build([$this->query('h1', self::SQL)]), 'queries-entry-points')->zones, 'nothing ran a query inside a request, a command or a message');
    }

    public function testOnlyOtherQueriesStillShow(): void
    {
        $other = new ReportRow('ho', Aggregator::OTHER, null, [Metric::QUERY_DURATION => new MetricValue(50, 500.0, 40.0)]);

        $view = $this->build([], other: $other);

        static::assertFalse($view->isEmpty());
        static::assertSame(['Other queries'], array_map(static fn(Row $row): string => $row->cells['sql']->text, $this->table($view)->rows));
        static::assertSame(['50', '500 ms'], [$view->tiles[0]->value, $view->tiles[1]->value]);
    }

    public function testTheTableOfRepeatedQueries(): void
    {
        $reader = $this->reader(
            [$this->query('h1', self::SQL)],
            nPlusOne: [
                $this->nPlusOne('n1', 'GET app_home', self::QUERY_ID, 3, 40.0, 15.0, 90.0),
                $this->nPlusOne('n2', 'POST app_cart', 'fedcba9876543210', 1, 10.0, 10.0, 5.0),
                new ReportRow('n3', 'malformed', 'malformed', [Metric::NPLUS1_CALLS => new MetricValue(1, 10.0, 10.0)]),
            ],
            labels: [self::QUERY_ID => self::SQL],
        );

        $view = $this->screen()->build($reader, Period::OneHour, self::NOW, 'total', 'desc');

        $table = self::listed($view, 'nplus1');
        static::assertSame('nplus1', $table->id);
        static::assertSame('Repeated queries (N+1)', $table->title);
        static::assertFalse($table->titled, 'the heading over it names it');
        static::assertNull($table->fold);
        static::assertSame('query', $table->noun);
        static::assertSame('queries', $table->nounFor(2));
        static::assertSame(
            [
                ['where', 'Where', false, null, null],
                ['sql', 'Query', false, null, null],
                ['calls', 'Times', true, null, 'How many requests, commands, messages or tasks repeated it.'],
                ['repeats', 'Repeats', true, null, 'Runs in one request, command, message or task, on average.'],
                ['total', 'Total time', true, null, null],
            ],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort, $column->definition], $table->columns),
        );
        static::assertCount(2, $table->rows);
        static::assertSame([[self::QUERY_ID, 'fedcba9876543210']], $reader->labelRequests);

        $row = $table->rows[0];
        static::assertSame('n1', $row->key);
        static::assertSame(['data-jm-nplus1' => 'GET app_home', 'data-jm-repeats-max' => '15'], $row->attributes);
        static::assertSame(
            ['where' => 'app_home', 'sql' => self::SQL, 'calls' => '3', 'repeats' => '13.3', 'total' => '90 ms'],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame('route', $row->cells['where']->kind);
        static::assertSame(['method' => 'GET'], $row->cells['where']->data);
        static::assertSame('sql', $row->cells['sql']->kind);
        static::assertFalse($row->muted);

        static::assertSame('(query text unavailable)', $table->rows[1]->cells['sql']->text);
        static::assertSame('text', $table->rows[1]->cells['sql']->kind);
        static::assertSame('10.0', $table->rows[1]->cells['repeats']->text);
    }

    public function testRepeatedQueriesOfACommandShowTheCommand(): void
    {
        $view = $this->build([$this->query('h1', 'SELECT 1')], nPlusOne: [
            $this->nPlusOne('n1', 'app:work', self::QUERY_ID, unitType: Entry::TYPE_COMMAND),
            $this->nPlusOne('n2', 'GET app_n_plus_one', self::QUERY_ID),
        ]);
        [$command, $request] = self::listed($view, 'nplus1')->rows;

        static::assertSame(['data-jm-nplus1' => 'app:work', 'data-jm-repeats-max' => '12'], $command->attributes);
        static::assertSame(['app:work', 'route', ['method' => 'CLI']], [$command->cells['where']->text, $command->cells['where']->kind, $command->cells['where']->data]);
        static::assertSame(['data-jm-nplus1' => 'GET app_n_plus_one', 'data-jm-repeats-max' => '12'], $request->attributes);
        static::assertSame(['app_n_plus_one', ['method' => 'GET']], [$request->cells['where']->text, $request->cells['where']->data]);
    }

    public function testRepeatedQueriesOfATaskAreMarkedWithItsLabel(): void
    {
        $task = (new TaskKey('default', '28af6db0', 'app:work', 'every 1 hour'))->toString();
        $view = $this->build([$this->query('h1', 'SELECT 1')], nPlusOne: [
            $this->nPlusOne('n1', $task, self::QUERY_ID, unitType: Entry::TYPE_TASK),
            $this->nPlusOne('n2', 'not a task key', self::QUERY_ID, unitType: Entry::TYPE_TASK),
        ]);
        [$parsed, $raw] = self::listed($view, 'nplus1')->rows;

        static::assertSame(['data-jm-nplus1' => 'app:work', 'data-jm-repeats-max' => '12'], $parsed->attributes);
        static::assertSame(['app:work', ['method' => 'TASK']], [$parsed->cells['where']->text, $parsed->cells['where']->data]);
        static::assertSame(['data-jm-nplus1' => 'not a task key', 'data-jm-repeats-max' => '12'], $raw->attributes);
    }

    public function testRepeatedQueriesFoldedIntoOtherComeLast(): void
    {
        $other = new ReportRow('no', Aggregator::OTHER, null, [
            Metric::NPLUS1_CALLS => new MetricValue(4, 60.0, 20.0),
            Metric::NPLUS1_DURATION => new MetricValue(4, 120.0, 50.0),
        ]);
        $view = $this->build([$this->query('h1', 'SELECT 1')], nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)], nPlusOneOther: $other);
        $table = self::listed($view, 'nplus1');
        $last = $table->rows[1];

        static::assertCount(2, $table->rows);
        static::assertTrue($last->muted);
        static::assertSame('no', $last->key);
        static::assertSame(['data-jm-nplus1' => Aggregator::OTHER, 'data-jm-repeats-max' => '20'], $last->attributes);
        static::assertSame(
            ['where' => 'Other repeated queries', 'calls' => '4', 'repeats' => '15.0', 'total' => '120 ms'],
            array_map(static fn(Cell $cell): string => $cell->text, $last->cells),
        );
        static::assertSame('text', $last->cells['where']->kind);
    }

    public function testRepeatedQueriesAllFoldedIntoOtherStillShow(): void
    {
        $other = new ReportRow('no', Aggregator::OTHER, null, [Metric::NPLUS1_CALLS => new MetricValue(1, 12.0, 12.0)]);
        $view = $this->build([$this->query('h1', 'SELECT 1')], nPlusOneOther: $other);

        static::assertSame(['nplus1'], self::listedTables($view));
        static::assertCount(1, self::listed($view, 'nplus1')->rows);
        static::assertTrue(self::listed($view, 'nplus1')->rows[0]->muted);
        static::assertSame(['1', 'nplus1'], [$view->tiles[3]->value, $view->tiles[3]->table]);
    }

    public function testRepeatedQueriesBeyondTheLimitAreCounted(): void
    {
        $view = $this->build([$this->query('h1', 'SELECT 1')], nPlusOne: [$this->nPlusOne('n1', 'GET app_home', self::QUERY_ID)], nPlusOneKeyCount: 130);

        static::assertSame(129, self::listed($view, 'nplus1')->remaining);
        static::assertSame('130', $view->tiles[3]->value);
    }

    public function testThePanelOfRepeatedQueriesIsLeftOutWhenThereAreNone(): void
    {
        $view = $this->build([$this->query('h1', 'SELECT 1')]);

        static::assertSame([], self::listedTables($view));
        static::assertFalse($view->isEmpty());
        static::assertTrue($this->build([])->isEmpty());

        $unreadable = $this->build([$this->query('h1', 'SELECT 1')], nPlusOne: [new ReportRow('n3', 'malformed', 'malformed', [Metric::NPLUS1_CALLS => new MetricValue(1, 10.0, 10.0)])]);

        static::assertSame([], self::listedTables($unreadable));
        static::assertSame(['1', 'nplus1'], [$unreadable->tiles[3]->value, $unreadable->tiles[3]->table]);
    }

    private function screen(): QueriesScreen
    {
        return new QueriesScreen(true, self::checks(), 100, 10);
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck(), new SlowQueriesCheck(), new RepeatedQueriesCheck()]);
    }

    /**
     * @param list<ReportRow>                  $rows
     * @param list<int>                        $series
     * @param list<ReportRow>                  $nPlusOne
     * @param array<string, string>            $labels
     * @param array<string, MetricValue>|null $totals
     */
    private function build(
        array $rows,
        string $sort = 'total',
        string $direction = 'desc',
        ?ReportRow $other = null,
        ?int $keyCount = null,
        array $series = [],
        array $nPlusOne = [],
        ?int $nPlusOneKeyCount = null,
        Period $period = Period::OneHour,
        ?ReportRow $nPlusOneOther = null,
        ?array $totals = null,
        array $labels = [],
    ): ScreenView {
        return $this->screen()->build($this->reader($rows, $other, $keyCount, $series, $nPlusOne, $nPlusOneKeyCount, $labels, $nPlusOneOther, $totals), $period, self::NOW, $sort, $direction);
    }

    /**
     * @param list<ReportRow>                  $rows
     * @param list<int>                        $series
     * @param list<ReportRow>                  $nPlusOne
     * @param array<string, string>            $labels
     * @param array<string, MetricValue>|null $totals null for the totals of the rows
     */
    private function reader(
        array $rows,
        ?ReportRow $other = null,
        ?int $keyCount = null,
        array $series = [],
        array $nPlusOne = [],
        ?int $nPlusOneKeyCount = null,
        array $labels = [],
        ?ReportRow $nPlusOneOther = null,
        ?array $totals = null,
    ): FixedReader {
        $totals ??= self::rowTotals([...$rows, ...($other === null ? [] : [$other])]);
        $queries = new Report($rows, $other, $keyCount ?? \count($rows), $series === [] ? null : new Series($series, self::NOW, 60), $totals);
        $repeated = new Report($nPlusOne, $nPlusOneOther, $nPlusOneKeyCount ?? \count($nPlusOne));

        if ($nPlusOne !== [] || $nPlusOneOther !== null) {
            $totals[Metric::NPLUS1_CALLS] = new MetricValue(\count($nPlusOne) + ($nPlusOneOther === null ? 0 : 1), 12.0, 12.0);
        }

        return new FixedReader(static fn(ReportQuery $query): Report => $query->family === Family::NPlusOne ? $repeated : $queries, $labels, $totals);
    }

    /** @return array<string, MetricValue> */
    private static function totals(int $executions, float $totalMs, int $slow): array
    {
        $totals = [Metric::QUERY_DURATION => new MetricValue($executions, $totalMs, 0.0)];
        if ($slow > 0) {
            $totals[Metric::QUERY_SLOW] = new MetricValue($slow, 0.0, 0.0);
        }

        return $totals;
    }

    /**
     * @param list<ReportRow> $rows
     *
     * @return array<string, MetricValue>
     */
    private static function rowTotals(array $rows): array
    {
        $totals = [];
        foreach ($rows as $row) {
            foreach ($row->metrics as $type => $value) {
                $total = $totals[$type] ?? new MetricValue(0, 0.0, 0.0);
                $totals[$type] = new MetricValue($total->count + $value->count, $total->sum + $value->sum, max($total->max, $value->max));
            }
        }

        return $totals;
    }

    /** @return list<array{string, string, ?string, ?string}> */
    private static function tags(Row $row): array
    {
        return array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone, $tag->path, $tag->table], $row->cells['problems']->tags);
    }

    private static function withSeverity(CheckInterface $check, Severity $severity): CheckInterface
    {
        return new class ($check, $severity) implements CheckInterface {
            public function __construct(private readonly CheckInterface $check, private readonly Severity $severity) {}

            public function id(): string
            {
                return $this->check->id();
            }

            public function severity(): Severity
            {
                return $this->severity;
            }

            public function screen(): string
            {
                return $this->check->screen();
            }

            public function headline(int $count): string
            {
                return $this->check->headline($count);
            }

            public function metrics(): array
            {
                return $this->check->metrics();
            }
        };
    }

    /** @return array{string, string, string, ?array{string, string}, ?string, ?string, list<int>} */
    private static function tile(Tile $tile): array
    {
        return [$tile->label, $tile->value, $tile->definition, $tile->tag === null ? null : [$tile->tag->text, $tile->tag->tone], $tile->sort, $tile->table, $tile->series?->values ?? []];
    }

    private function table(ScreenView $view): Table
    {
        return $view->tables[0];
    }

    private static function listed(ScreenView $view, string $id): Table
    {
        foreach ($view->detail as $part) {
            if ($part instanceof Table && $part->id === $id) {
                return $part;
            }
        }

        static::fail('No table ' . $id . ' among the cards.');
    }

    /** @return list<string> */
    private static function listedTables(ScreenView $view): array
    {
        return array_values(array_map(static fn(Table $table): string => $table->id, array_filter($view->detail, static fn(Heading|DetailRow|Table $part): bool => $part instanceof Table)));
    }

    /** @return list<DetailCard> */
    private static function cards(ScreenView $view): array
    {
        $cards = [];

        foreach ($view->detail as $part) {
            foreach ($part instanceof DetailRow ? $part->items : [] as $card) {
                if ($card instanceof DetailCard) {
                    $cards[] = $card;
                }
            }
        }

        return $cards;
    }

    private static function card(ScreenView $view, string $key): DetailCard
    {
        foreach (self::cards($view) as $card) {
            if ($card->key === $key) {
                return $card;
            }
        }

        static::fail('No card ' . $key . '.');
    }

    private static function big(DetailCard $card): BigValue
    {
        $part = $card->zones[0]->parts[0];
        static::assertInstanceOf(BigValue::class, $part);

        return $part;
    }

    /** @return list<array{string, string}> */
    private static function figures(DetailCard $card): array
    {
        foreach ($card->zones[0]->parts as $part) {
            if ($part instanceof FigureList) {
                return array_map(static fn(Figure $figure): array => [$figure->label, $figure->value], $part->figures);
            }
        }

        static::fail('No figure in the card ' . $card->key . '.');
    }

    private function query(string $hash, ?string $sql, int $count = 1, float $sumMs = 2.0, float $maxMs = 2.0, int $slow = 0): ReportRow
    {
        $metrics = [Metric::QUERY_DURATION => new MetricValue($count, $sumMs, $maxMs)];
        if ($slow > 0) {
            $metrics[Metric::QUERY_SLOW] = new MetricValue($slow, 0.0, 0.0);
        }

        return new ReportRow($hash, $sql ?? $hash, $sql, $metrics);
    }

    private function nPlusOne(string $hash, string $entryPoint, string $queryId, int $requests = 1, float $repeats = 12.0, float $maxRepeats = 12.0, float $durationMs = 24.0, string $unitType = Entry::TYPE_REQUEST): ReportRow
    {
        $key = $unitType . Entry::KEY_SEPARATOR . $entryPoint . Entry::KEY_SEPARATOR . $queryId;

        return new ReportRow($hash, $key, $key, [
            Metric::NPLUS1_CALLS => new MetricValue($requests, $repeats, $maxRepeats),
            Metric::NPLUS1_DURATION => new MetricValue($requests, $durationMs, $durationMs),
        ]);
    }

    private static function repeat(string $hash, string $entryPoint): ReportRow
    {
        $key = Entry::TYPE_REQUEST . Entry::KEY_SEPARATOR . $entryPoint . Entry::KEY_SEPARATOR . self::QUERY_ID;

        return new ReportRow($hash, $key, $key, [
            Metric::NPLUS1_CALLS => new MetricValue(1, 12.0, 12.0),
            Metric::NPLUS1_DURATION => new MetricValue(1, 24.0, 24.0),
        ]);
    }
}
