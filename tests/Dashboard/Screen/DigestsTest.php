<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\ActivitySourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedCommandsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Screen\CacheScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ExceptionsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\HttpScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\QueriesScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\RequestsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\UsersScreen;
use Jmonitor\JmonitorBundle\Dashboard\Section\CommandsSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\MessagesSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\TasksSection;
use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\TestCase;

final class DigestsTest extends TestCase
{
    private const NOW = 1800000000;
    private const SERVER_ERRORS = Metric::REQUEST_STATUS_PREFIX . '5xx';
    private const HTTP_4XX = Metric::HTTP_STATUS_PREFIX . '4xx';
    private const HTTP_5XX = Metric::HTTP_STATUS_PREFIX . '5xx';
    private const QUERY_ID = '0123456789abcdef';
    private const SQL = 'SELECT * FROM demo_items WHERE id = ?';

    public function testRequestsListTheRoutesWithAProblemBeforeTheSlowest(): void
    {
        $digest = $this->digest($this->requests(), [Family::Request->value => new Report([
            self::route('GET app_fast', 10),
            self::route('GET app_slowest', 5, bound: '1000'),
            self::route('GET app_repeats', 4),
            self::route('GET app_slow', 3, bound: '25', slow: 2),
            self::route('GET app_errors', 5, errors: 1, slow: 4),
        ], null, 5), Family::NPlusOne->value => new Report([self::repeat(Entry::TYPE_REQUEST, 'GET app_repeats')], null, 1)], [
            self::SERVER_ERRORS => self::counted(1),
            Metric::REQUEST_SLOW => self::counted(6),
            Metric::NPLUS1_CALLS => self::counted(1),
        ]);

        static::assertSame(['requests', 'Requests', 'bad', false], [$digest->id, $digest->title, $digest->tone, $digest->empty]);
        static::assertSame([], self::figures($digest), 'its count is in Activity');
        static::assertSame([
            ['app_errors', '5', '10 ms', '10 ms', '1 × 5xx'],
            ['app_slow', '3', '25 ms', '24 ms', '2 slow'],
            ['app_repeats', '4', '10 ms', '10 ms', 'N+1'],
            ['app_slowest', '5', '1.0 s', '975 ms', ''],
            ['app_fast', '10', '10 ms', '10 ms', ''],
        ], self::rows($digest));
        static::assertSame([['Route', 'Requests', 'Avg', 'p95', 'Problems'], 'problems', 'desc', false, []], self::head($digest));
        static::assertSame(['route', 'GET'], [$digest->table?->rows[0]->cells['route']->kind, $digest->table?->rows[0]->cells['route']->data['method']]);
        static::assertSame([
            ['requests.server_errors', 'bad', '1 server error', 'Requests', 'requests', ['sort' => 'problems', 'dir' => 'desc'], null],
            ['requests.slow', 'warn', '6 slow requests', 'Requests', 'requests', ['sort' => 'problems', 'dir' => 'desc'], null],
        ], self::alerts($digest), 'the check of Queries stays on its own card');
    }

    public function testRequestsWithoutAProblemAreSortedByTheirP95(): void
    {
        $digest = $this->digest($this->requests(), [Family::Request->value => new Report([
            self::route('GET app_a', 10),
            self::route('GET app_b', 5, bound: '1000'),
            self::route('GET app_c', 5, bound: '100'),
            self::route('GET app_d', 5, bound: '25'),
            self::route('GET app_gone', 0),
        ], self::route('(other)', 2), 5)]);

        static::assertSame('ok', $digest->tone);
        static::assertSame(['app_b', 'app_c', 'app_d', 'app_a', 'Other routes'], self::names($digest), 'the others come last, while there is room');
        static::assertSame(['p95', 'desc', false, []], \array_slice(self::head($digest), 1), 'the header shows what orders the rows');
    }

    public function testACardTakesTheSortChosenForItAndItsButtonCarriesIt(): void
    {
        $reports = [Family::Request->value => new Report([
            self::route('GET app_a', 10, bound: '100'),
            self::route('GET app_b', 5, bound: '1000', errors: 1),
            self::route('GET app_c', 20),
        ], null, 3)];

        $ascending = $this->digest($this->requests(), $reports, sorts: ['requests' => ['requests', 'asc'], 'queries' => ['avg', 'desc']]);
        static::assertSame(['app_b', 'app_a', 'app_c'], self::names($ascending));
        static::assertSame(['requests', 'asc', false, ['sort' => 'requests', 'dir' => 'asc']], \array_slice(self::head($ascending), 1));
        static::assertSame(['desc', 'desc'], [$ascending->table?->directionFor('requests'), $ascending->table?->directionFor('avg')]);

        $problems = $this->digest($this->requests(), [Family::Request->value => new Report([self::route('GET app_a', 10)], null, 1)], sorts: ['requests' => ['problems', 'desc']]);
        static::assertSame(['problems', 'desc', false, ['sort' => 'problems', 'dir' => 'desc']], \array_slice(self::head($problems), 1), 'a chosen sort stays, even without a problem');
        static::assertSame('asc', $problems->table?->directionFor('problems'));
    }

    public function testASortThatNoColumnOfTheCardHasChoosesNothing(): void
    {
        foreach (['total', 'nothing'] as $sort) {
            $digest = $this->digest($this->requests(), [Family::Request->value => new Report([self::route('GET app_a', 10)], null, 1)], sorts: ['requests' => [$sort, 'asc']]);

            static::assertSame(['p95', 'desc', false, []], \array_slice(self::head($digest), 1), $sort);
        }
    }

    public function testRequestsOnlyReadTheRepeatedQueriesWhileTheirCheckIsRaised(): void
    {
        $reader = $this->reader([Family::Request->value => new Report([self::route('GET app_a', 1)], null, 1)]);

        $this->requests()->digest($this->context($reader));

        static::assertSame([Family::Request], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries));
    }

    public function testTheDatabaseSortsTheQueriesTheSlowThenTheRepeatedThenTheLongest(): void
    {
        $reader = $this->reader([
            Family::Query->value => new Report([
                self::query('b', 'SELECT b', 10, 50.0, slow: 3),
                self::query(self::QUERY_ID, self::SQL, 12, 24.0),
                self::query('a', 'SELECT a', 100, 900.0),
            ], self::query('(other)', '(other)', 5, 400.0), 7, new Series([1, 2, 3], self::NOW, 60), [Metric::QUERY_DURATION => new MetricValue(127, 1374.0, 300.0), Metric::QUERY_SLOW => self::counted(3)]),
            Family::NPlusOne->value => new Report([self::repeat(Entry::TYPE_REQUEST, 'GET app_repeats')], null, 1),
        ], [Metric::QUERY_SLOW => self::counted(3), Metric::NPLUS1_CALLS => self::counted(1)], [self::QUERY_ID => self::SQL]);

        $digest = $this->queries()->digest($this->context($reader));

        static::assertSame(['queries', 'Queries', 'warn', false], [$digest->id, $digest->title, $digest->tone, $digest->empty]);
        static::assertSame([], self::figures($digest), 'their count is in Activity');
        static::assertSame([
            ['SELECT b', '10', '5 ms', '50 ms', '3 slow'],
            [self::SQL, '12', '2 ms', '24 ms', 'N+1'],
            ['SELECT a', '100', '9 ms', '900 ms', ''],
            ['Other queries', '5', '80 ms', '400 ms', ''],
        ], self::rows($digest));
        static::assertSame([['Query', 'Runs', 'Avg', 'Total', 'Problems'], 'problems', 'desc', true, []], self::head($digest));

        $query = $reader->queries[1];
        static::assertSame(
            [Family::Query, Metric::QUERY_SLOW, 'count', true, Digest::MAX_LINES, Metric::QUERY_DURATION, [self::QUERY_ID], [Metric::QUERY_DURATION, 'sum']],
            [$query->family, $query->sortMetric, $query->sortField, $query->descending, $query->limit, $query->seriesMetric, $query->marked, $query->tie],
        );
    }

    public function testAChosenSortOfTheQueriesIsTheOneOfTheDatabase(): void
    {
        $reader = $this->reader();

        $this->queries()->digest($this->context($reader, ['queries' => ['avg', 'asc']]));

        $query = $reader->queries[0];
        static::assertSame([Metric::QUERY_DURATION, 'avg', false, [], [Metric::QUERY_DURATION, 'sum']], [$query->sortMetric, $query->sortField, $query->descending, $query->marked, $query->tie]);
    }

    public function testAQueryWithoutItsTextStillHasItsLine(): void
    {
        $digest = $this->digest($this->queries(), [Family::Query->value => new Report([self::query('d', null, 5, 400.0)], null, 1, null, [Metric::QUERY_DURATION => new MetricValue(5, 400.0, 100.0)])]);

        static::assertSame([['(query text unavailable)', '5', '80 ms', '400 ms', '']], self::rows($digest));
        static::assertSame('zero', $digest->table?->rows[0]->cells['sql']->tone);
        static::assertSame('total', $digest->table?->sort);
    }

    public function testExceptionsListTheMostFrequentClasses(): void
    {
        $digest = $this->digest($this->exceptions(), [Family::Exception->value => new Report([
            self::exception('App\\Rare', 1, self::NOW - 3000),
            self::exception('App\\Frequent', 35, self::NOW - 120),
            self::exception('App\\Third', 3, self::NOW - 900),
            self::exception('App\\Second', 9, self::NOW - 600),
        ], null, 4, new Series([0, 4, 0], self::NOW, 60), [Metric::EXCEPTION_COUNT => self::counted(48)])], [self::SERVER_ERRORS => self::counted(35)]);

        static::assertSame(['exceptions', 'Exceptions', 'ok', false], [$digest->id, $digest->title, $digest->tone, $digest->empty]);
        static::assertSame([], self::figures($digest), 'their count is in Activity');
        static::assertSame([['App\\Frequent', '35', '2 min ago'], ['App\\Second', '9', '10 min ago'], ['App\\Third', '3', '15 min ago'], ['App\\Rare', '1', '50 min ago']], self::rows($digest));
        static::assertSame([['Exception', 'Count', 'Last seen'], 'count', 'desc', false, []], self::head($digest));
        static::assertSame('code', $digest->table?->rows[0]->cells['exception']->kind);
    }

    public function testActivityDrawsOneCountPerSourceInTheReportOfItsDigest(): void
    {
        $series = static fn(int ...$values): Series => new Series(array_values($values), self::NOW, 60);
        $reader = $this->reader([
            Family::Request->value => new Report([self::route('GET app_a', 10)], self::route('(other)', 2), 1, $series(0, 5, 7)),
            Family::Query->value => new Report([self::query('a', 'SELECT a', 100, 900.0)], null, 1, $series(1, 2, 3), [Metric::QUERY_DURATION => new MetricValue(127, 1374.0, 300.0)]),
            Family::Exception->value => new Report([self::exception('App\\Frequent', 35, self::NOW - 120)], null, 1, $series(0, 4, 0), [Metric::EXCEPTION_COUNT => self::counted(48)]),
        ]);
        $context = $this->context($reader);

        $figures = array_map(static fn(ActivitySourceInterface $screen): DigestFigure => $screen->activity($context), [$this->requests(), $this->queries(), $this->exceptions()]);

        static::assertSame(
            [['Requests', '12', null, [0, 5, 7]], ['Queries', '127', null, [1, 2, 3]], ['Exceptions', '48', 'bad', [0, 4, 0]]],
            array_map(static fn(DigestFigure $figure): array => [$figure->label, $figure->value, $figure->tone, $figure->series?->values], $figures),
        );
        static::assertSame([Metric::REQUEST_DURATION, Metric::QUERY_DURATION, Metric::EXCEPTION_COUNT], array_map(static fn(ReportQuery $query): ?string => $query->seriesMetric, $reader->queries));
    }

    public function testActivityWithoutDataCountsZeroInNoTone(): void
    {
        foreach ([$this->requests(), $this->queries(), $this->exceptions()] as $screen) {
            $figure = $screen->activity($this->context($this->reader()));

            static::assertSame(['0', true, null], [$figure->value, $figure->isMuted(), $figure->tone], $screen->id());
        }
    }

    public function testACardThatListsNothingOfItsOwnNamesTheRest(): void
    {
        $requests = $this->digest($this->requests(), [Family::Request->value => new Report([], self::route('(other)', 2), 0)]);
        $queries = $this->digest($this->queries(), [Family::Query->value => new Report([], self::query('(other)', '(other)', 5, 400.0, slow: 2), 0, null, [Metric::QUERY_DURATION => new MetricValue(5, 400.0, 100.0)])]);
        $exceptions = $this->digest($this->exceptions(), [Family::Exception->value => new Report([], self::exception('(other)', 4, self::NOW), 0, null, [Metric::EXCEPTION_COUNT => self::counted(4)])]);

        static::assertSame([['Other routes'], ['Other queries'], ['Other exceptions']], [self::names($requests), self::names($queries), self::names($exceptions)]);
        static::assertTrue($requests->table?->rows[0]->muted);
        static::assertSame([false, false, false], [$requests->table->cut, $queries->table?->cut, $exceptions->table?->cut]);
        static::assertSame([false, false, false], [$requests->empty, $queries->empty, $exceptions->empty]);
    }

    public function testHttpCallsTellTheirCountAndTheirTimeThenTheHostsTheDatabaseSortsByTheirProblems(): void
    {
        $reader = $this->reader([Family::Http->value => new Report([
            self::host('down.example', 5, 50.0, 10.0, failures: 1),
            self::host('broken.example', 5, 50.0, 10.0, clientErrors: 9, serverErrors: 2),
            self::host('refusing.example', 5, 50.0, 10.0, clientErrors: 4),
            self::host('slow.example', 5, 4000.0, 1500.0),
            self::host('fast.example', 50, 500.0, 20.0),
        ], self::host('(other)', 3, 30.0, 10.0), 9, null, [Metric::HTTP_DURATION => new MetricValue(70, 4650.0, 1500.0)])], [
            Metric::HTTP_FAILED => self::counted(1),
            self::HTTP_4XX => self::counted(13),
            self::HTTP_5XX => self::counted(2),
        ]);

        $digest = $this->http()->digest($this->context($reader));

        static::assertSame(['http', 'HTTP calls', 'bad', false], [$digest->id, $digest->title, $digest->tone, $digest->empty]);
        static::assertSame([[['Calls', '70', null], ['Time in calls', '4.7 s', null]]], self::figures($digest));
        static::assertSame([
            ['down.example', '5', '10 ms', '1 no answer'],
            ['broken.example', '5', '10 ms', '2 × 5xx'],
            ['refusing.example', '5', '10 ms', '4 × 4xx'],
            ['slow.example', '5', '800 ms', ''],
            ['fast.example', '50', '10 ms', ''],
        ], self::rows($digest));
        static::assertSame([['Host', 'Calls', 'Avg', 'Problems'], 'problems', 'desc', true, []], self::head($digest));
        static::assertSame('hosts', $digest->table?->noun);

        $query = $reader->queries[0];
        static::assertSame(
            [Family::Http, Metric::HTTP_FAILED, 'count', true, Digest::MAX_LINES, [[self::HTTP_5XX, 'count'], [self::HTTP_4XX, 'count']], [Metric::HTTP_DURATION, 'avg']],
            [$query->family, $query->sortMetric, $query->sortField, $query->descending, $query->limit, $query->then, $query->tie],
        );
    }

    public function testHostsWithoutAProblemAreSortedByTheirAverage(): void
    {
        $digest = $this->digest($this->http(), [Family::Http->value => new Report([
            self::host('slow.example', 5, 4000.0, 1500.0),
            self::host('fast.example', 50, 500.0, 20.0),
        ], null, 2, null, [Metric::HTTP_DURATION => new MetricValue(55, 4500.0, 1500.0)])]);

        static::assertSame('ok', $digest->tone);
        static::assertSame(['slow.example', 'fast.example'], self::names($digest));
        static::assertSame('avg', $digest->table?->sort);
    }

    public function testUsersListThoseWithAProblemBeforeTheBusiestWithoutAFigure(): void
    {
        $reader = $this->reader([Family::User->value => new Report([
            self::user('unlucky', 5, slow: 9, errors: 3),
            self::user('waiting', 20, slow: 7),
            self::user('admin', 291),
            self::user('quiet', 2),
        ], self::user('(other)', 40), 4, null, [Metric::USER_DURATION => self::counted(358), Metric::USER_ERROR => self::counted(3), Metric::USER_SLOW => self::counted(16)])], [
            self::SERVER_ERRORS => self::counted(3),
            Metric::REQUEST_SLOW => self::counted(16),
        ]);

        $digest = $this->users()->digest($this->context($reader));

        static::assertSame(['users', 'Users', 'bad', false], [$digest->id, $digest->title, $digest->tone, $digest->empty], 'the card takes the tone of the worst problem of its users');
        static::assertSame([[], 'Nothing recorded'], [$digest->groups, $digest->none]);
        static::assertSame([['unlucky', '3 × 5xx'], ['waiting', '7 slow'], ['admin', ''], ['quiet', ''], ['Other users', '']], array_map(static fn(array $row): array => [$row[0], $row[3]], self::rows($digest)));
        static::assertSame([['User', 'Requests', 'Avg', 'Problems'], 'problems', 'desc', false, []], self::head($digest));
        static::assertSame([], $digest->alerts, 'the checks of Requests are counted on their own card');

        $query = $reader->queries[0];
        static::assertSame(
            [Family::User, Metric::USER_ERROR, 'count', true, Digest::MAX_LINES, [[Metric::USER_SLOW, 'count']], [Metric::USER_DURATION, 'count']],
            [$query->family, $query->sortMetric, $query->sortField, $query->descending, $query->limit, $query->then, $query->tie],
        );
    }

    public function testACardIsCutOnlyWhenItLeavesRowsOut(): void
    {
        $users = static fn(int $count): array => array_map(static fn(int $rank): ReportRow => self::user('u' . $rank, 10 - $rank), range(1, $count));
        $cut = fn(array $rows, ?ReportRow $other, int $count): ?bool => $this->digest($this->users(), [Family::User->value => new Report($rows, $other, $count, null, [Metric::USER_DURATION => self::counted(10)])])->table?->cut;

        static::assertFalse($cut($users(5), null, 5));
        static::assertFalse($cut($users(4), self::user('(other)', 7), 4), 'the other users have their row');
        static::assertTrue($cut($users(5), self::user('(other)', 7), 5), 'the other users have no room left');
        static::assertTrue($cut($users(5), self::user('(other)', 7), 80));
    }

    public function testUsersWhoAreAllOtherUsersHaveOneRow(): void
    {
        $digest = $this->digest($this->users(), [Family::User->value => new Report([], self::user('(other)', 40, errors: 2), 0, null, [Metric::USER_DURATION => self::counted(40)])]);

        static::assertSame([['Other users', '40', '<1 ms', '2 × 5xx']], self::rows($digest));
        static::assertFalse($digest->empty);
    }

    public function testTheCacheListsItsMostReadPoolsThoseUnderTheThresholdInAmberWithoutAFigure(): void
    {
        $pools = [
            self::pool('cache.fine', 90, 10),
            self::pool('cache.cold', 2, 30),
            self::pool('cache.colder', 0, 40),
            self::pool('cache.rare', 0, CacheHitRateCheck::MIN_READS - 1),
        ];
        $digest = $this->digest($this->cache(), [Family::Cache->value => new Report($pools, null, 4, null, [
            Metric::CACHE_HIT => self::counted(92),
            Metric::CACHE_MISS => self::counted(99),
        ])], keyTotals: [
            Metric::CACHE_HIT => [md5('cache.cold') => self::counted(2)],
            Metric::CACHE_MISS => [md5('cache.cold') => self::counted(30)],
        ]);

        static::assertSame(['cache', 'Cache', 'warn', false], [$digest->id, $digest->title, $digest->tone, $digest->empty]);
        static::assertSame([], $digest->groups, 'the totals of every pool would mix pools that have nothing in common');
        static::assertSame([], $digest->lines);
        static::assertSame([['Pool', 'Reads', 'Hit rate'], 'reads', 'desc', false, []], self::head($digest));
        static::assertSame([['cache.fine', '100', '90 %'], ['cache.colder', '40', '0 %'], ['cache.cold', '32', '6.3 %'], ['cache.rare', (string) (CacheHitRateCheck::MIN_READS - 1), '0 %']], self::rows($digest));
        static::assertSame([[null, null], ['warn', 'Low hit rate'], ['warn', 'Low hit rate'], [null, null]], array_map(static fn(Row $row): array => [$row->cells['rate']->tone, $row->cells['rate']->data['title'] ?? null], $digest->table->rows ?? []));
        static::assertSame([['cache.low_hit_rate', 'warn', '2 pools under 50 %', 'Cache', 'cache', ['sort' => 'problems', 'dir' => 'desc'], 'jm-pools-wrap']], self::alerts($digest));
    }

    public function testTheOtherPoolsFillTheRoomOfTheTable(): void
    {
        $other = self::pool('(other)', 5, 5);
        $digest = $this->digest($this->cache(), [Family::Cache->value => new Report([self::pool('cache.fine', 90, 10), self::pool('cache.idle', 0, 0)], $other, 2, null, [
            Metric::CACHE_HIT => self::counted(95),
            Metric::CACHE_MISS => self::counted(15),
        ])]);

        static::assertSame(['ok', false], [$digest->tone, $digest->empty]);
        static::assertSame([['cache.fine', '100', '90 %'], ['cache.idle', '0', '—'], ['Other pools', '10', '50 %']], self::rows($digest));
        static::assertSame([false, 'pools'], [$digest->table?->cut, $digest->table?->noun]);

        $full = $this->digest($this->cache(), [Family::Cache->value => new Report(array_map(static fn(int $rank): ReportRow => self::pool('cache.' . $rank, 10 - $rank, 0), range(1, 5)), $other, 5, null, [])]);
        static::assertSame(['cache.1', 'cache.2', 'cache.3', 'cache.4', 'cache.5'], self::names($full));
        static::assertTrue($full->table?->cut);

        $none = $this->digest($this->cache());
        static::assertSame([null, 'Nothing recorded'], [$none->table, $none->none]);
    }

    public function testBackgroundHasOneGroupOfFiguresPerSectionAndMixesWhatRanTheFailedFirst(): void
    {
        $nightly = new TaskKey('default', 'nightly', 'App\\Task\\Nightly', 'every day');
        $digest = $this->digest($this->background(), [
            Family::Message->value => new Report([
                self::counts('App\\Message\\Fine', [Metric::MESSAGE_SENT => 100, Metric::MESSAGE_DURATION => 90]),
                self::counts('App\\Message\\SendInvoice', [Metric::MESSAGE_SENT => 50, Metric::MESSAGE_DURATION => 40, Metric::MESSAGE_FAILED => 3, Metric::MESSAGE_RETRIED => 6]),
                self::counts('App\\Message\\Retried', [Metric::MESSAGE_DURATION => 4, Metric::MESSAGE_RETRIED => 2]),
            ], null, 3, null, [Metric::MESSAGE_SENT => self::counted(150), Metric::MESSAGE_DURATION => self::counted(134), Metric::MESSAGE_FAILED => self::counted(3)]),
            Family::Task->value => new Report([
                self::counts($nightly->toString(), [Metric::TASK_DURATION => 7, Metric::TASK_FAILED => 5]),
            ], null, 1, null, [Metric::TASK_DURATION => self::counted(7), Metric::TASK_FAILED => self::counted(5)]),
            Family::Command->value => new Report([
                self::counts('app:import', [Metric::COMMAND_DURATION => 12, Metric::COMMAND_FAILED => 1]),
                self::counts('app:export', [Metric::COMMAND_DURATION => 2]),
            ], self::counts('(other)', [Metric::COMMAND_DURATION => 1]), 2, null, [Metric::COMMAND_DURATION => self::counted(14), Metric::COMMAND_FAILED => self::counted(1)]),
        ], [Metric::MESSAGE_FAILED => self::counted(3), Metric::TASK_FAILED => self::counted(5), Metric::COMMAND_FAILED => self::counted(1)]);

        static::assertSame(['background', 'Background', 'bad', false], [$digest->id, $digest->title, $digest->tone, $digest->empty]);
        static::assertSame([
            [['Messages sent', '150', null], ['Handled', '134', null], ['Failed', '3', 'bad']],
            [['Task runs', '7', null], ['Failed', '5', 'bad']],
            [['Command runs', '14', null], ['Failed', '1', 'bad']],
        ], self::figures($digest));
        static::assertSame([
            ['App\\Task\\Nightly', '7', '<1 ms', '5 failed'],
            ['App\\Message\\SendInvoice', '40', '<1 ms', '3 failed'],
            ['app:import', '12', '<1 ms', '1 failed'],
            ['App\\Message\\Retried', '4', '<1 ms', '2 retried'],
            ['App\\Message\\Fine', '90', '<1 ms', ''],
        ], self::rows($digest));
        static::assertSame(['TASK', 'MSG', 'CLI', 'MSG', 'MSG'], array_map(static fn(Row $row): string => $row->cells['name']->data['method'], $digest->table->rows ?? []));
        static::assertSame([['Name', 'Runs', 'Avg', 'Problems'], 'problems', 'desc', true, []], self::head($digest));
        static::assertSame([
            ['messages.failed', 'bad', '3 failed messages', 'Background', 'background', ['sort' => 'messages.problems', 'dir' => 'desc'], 'jm-messages'],
            ['tasks.failed', 'bad', '5 failed task runs', 'Background', 'background', ['sort' => 'tasks.problems', 'dir' => 'desc'], 'jm-tasks'],
            ['commands.failed', 'bad', '1 failed command run', 'Background', 'background', ['sort' => 'commands.problems', 'dir' => 'desc'], 'jm-commands'],
        ], self::alerts($digest), 'each leads to its section, sorted by what failed');
    }

    public function testBackgroundWithoutAFailureIsSortedByItsRuns(): void
    {
        $reports = [
            Family::Message->value => new Report([self::counts('App\\Message\\Sent', [Metric::MESSAGE_SENT => 9])], self::counts('(other)', [Metric::MESSAGE_DURATION => 3]), 1),
            Family::Command->value => new Report([self::counts('app:rare', [Metric::COMMAND_DURATION => 2], [Metric::COMMAND_DURATION => new MetricValue(2, 900.0, 800.0)]), self::counts('app:often', [Metric::COMMAND_DURATION => 8])], null, 2),
        ];
        $digest = $this->digest($this->background(), $reports);

        static::assertSame(['ok', false, 'runs'], [$digest->tone, $digest->empty, $digest->table?->sort]);
        static::assertSame([['app:often', '8', '<1 ms', ''], ['app:rare', '2', '450 ms', ''], ['App\\Message\\Sent', '0', '—', ''], ['Other messages', '3', '<1 ms', '']], self::rows($digest), 'a message only sent never ran');

        $chosen = $this->digest($this->background(), $reports, sorts: ['background' => ['avg', 'desc']]);
        static::assertSame(['app:rare', 'app:often', 'App\\Message\\Sent', 'Other messages'], self::names($chosen));
        static::assertSame(['avg', 'desc', false, []], \array_slice(self::head($chosen), 1), 'its modal has three tables, which keep their own sorts');
    }

    public function testATaskDeployedWithAnotherScheduleIsOneRow(): void
    {
        $key = static fn(string $trigger): string => (new TaskKey('default', 'nightly', 'App\\Task\\Nightly', $trigger))->toString();
        $digest = $this->digest($this->background(), [Family::Task->value => new Report([
            self::counts($key('every day'), [Metric::TASK_DURATION => 7, Metric::TASK_FAILED => 1]),
            self::counts($key('every hour'), [Metric::TASK_DURATION => 3, Metric::TASK_FAILED => 1]),
        ], null, 2)]);

        static::assertSame([['App\\Task\\Nightly', '10', '<1 ms', '2 failed']], self::rows($digest));
    }

    public function testBackgroundOnlyTellsTheSectionsThatAreAvailableAndRecorded(): void
    {
        $figures = fn(ComposedScreen $screen): array => array_map(static fn(array $group): string => $group[0][0], self::figures($this->digest($screen)));

        static::assertSame(['Messages sent', 'Task runs', 'Command runs'], $figures($this->background()));
        static::assertSame(['Messages sent', 'Command runs'], $figures($this->background(tasks: false)));
        static::assertSame(['Command runs'], $figures($this->background(messages: false, tasks: false)));
        static::assertSame(['Task runs', 'Command runs'], $figures($this->background(recorded: false)), 'messages whose queues alone are read have no figure');
    }

    public function testADigestHasAtMostFiveRows(): void
    {
        $rows = array_map(static fn(int $rank): ReportRow => self::exception('App\\E' . $rank, 10 - $rank, self::NOW), range(1, 7));

        $digest = $this->digest($this->exceptions(), [Family::Exception->value => new Report($rows, null, 7, null, [Metric::EXCEPTION_COUNT => self::counted(35)])]);

        static::assertCount(5, $digest->table->rows ?? []);
        static::assertTrue($digest->table?->cut);
    }

    public function testWithoutDataEveryDigestKeepsItsFiguresMutedWithoutATableAndSaysItIsEmpty(): void
    {
        $expected = [
            'requests' => [],
            'queries' => [],
            'exceptions' => [],
            'http' => [[['Calls', '0', null], ['Time in calls', '0', null]]],
            'users' => [],
            'background' => [[['Messages sent', '0', null], ['Handled', '0', null], ['Failed', '0', null]], [['Task runs', '0', null], ['Failed', '0', null]], [['Command runs', '0', null], ['Failed', '0', null]]],
            'cache' => [],
        ];

        foreach ([$this->requests(), $this->queries(), $this->exceptions(), $this->http(), $this->users(), $this->background(), $this->cache()] as $screen) {
            $digest = $this->digest($screen);

            static::assertSame($expected[$screen->id()], self::figures($digest), $screen->id());
            static::assertSame(['ok', [], null, true], [$digest->tone, $digest->lines, $digest->table, $digest->empty], $screen->id());
            static::assertSame($screen->id() === 'exceptions' ? 'No exception' : 'Nothing recorded', $digest->none, $screen->id());
            static::assertSame(array_map(static fn(array $group): array => array_column($group, 0), $expected[$screen->id()]), $screen->digestFigures(), $screen->id() . ' awaits the figures it shows');
            $figures = array_merge(...$digest->groups);
            static::assertSame($figures === [] ? [] : [true], array_values(array_unique(array_map(static fn(DigestFigure $figure): bool => $figure->isMuted(), $figures))), $screen->id());
        }
    }

    public function testADigestReadsOneReportOfItsFamily(): void
    {
        $families = [
            'requests' => [Family::Request],
            'queries' => [Family::Query],
            'exceptions' => [Family::Exception],
            'http' => [Family::Http],
            'users' => [Family::User],
            'background' => [Family::Message, Family::Task, Family::Command],
            'cache' => [Family::Cache],
        ];

        foreach ([$this->requests(), $this->queries(), $this->exceptions(), $this->http(), $this->users(), $this->background(), $this->cache()] as $screen) {
            $reader = $this->reader();

            $screen->digest($this->context($reader));

            static::assertSame($families[$screen->id()], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries), $screen->id());
            static::assertSame([Period::SixHours, self::NOW], [$reader->queries[0]->period, $reader->queries[0]->now], $screen->id());
            static::assertSame([], $reader->labelRequests, $screen->id());
        }
    }

    public function testTheRepeatedQueriesAreReadOnceForEveryDigest(): void
    {
        $reader = $this->reader([
            Family::Request->value => new Report([self::route('GET app_repeats', 4)], null, 1),
            Family::Query->value => new Report([self::query('c', self::SQL, 12, 24.0)], null, 1, null, [Metric::QUERY_DURATION => new MetricValue(12, 24.0, 2.0)]),
            Family::NPlusOne->value => new Report([self::repeat(Entry::TYPE_REQUEST, 'GET app_repeats')], null, 1),
        ], [Metric::NPLUS1_CALLS => self::counted(1)], [self::QUERY_ID => self::SQL]);
        $context = $this->context($reader);

        $requests = $this->requests()->digest($context);
        $queries = $this->queries()->digest($context);

        static::assertSame([['app_repeats', '4', '10 ms', '10 ms', 'N+1']], self::rows($requests));
        static::assertSame([[self::SQL, '12', '2 ms', '24 ms', 'N+1']], self::rows($queries));
        static::assertSame([Family::Request, Family::NPlusOne, Family::Query], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries));
        static::assertEquals(RepeatedQueriesCheck::query(Period::SixHours, self::NOW), $reader->queries[1]);
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([
            new ServerErrorsCheck(),
            new SlowRequestsCheck(),
            new SlowQueriesCheck(),
            new RepeatedQueriesCheck(),
            new HttpFailuresCheck(),
            new HttpErrorsCheck(),
            new CacheHitRateCheck(),
            new FailedMessagesCheck(),
            new FailedTasksCheck(),
            new FailedCommandsCheck(),
        ]);
    }

    private function requests(): RequestsScreen
    {
        return new RequestsScreen(self::checks(), 1000);
    }

    private function queries(): QueriesScreen
    {
        return new QueriesScreen(true, self::checks(), 100, 10);
    }

    private function exceptions(): ExceptionsScreen
    {
        return new ExceptionsScreen(true, self::checks());
    }

    private function http(): HttpScreen
    {
        return new HttpScreen(true, self::checks());
    }

    private function users(): UsersScreen
    {
        return new UsersScreen(true, self::checks(), 1000);
    }

    private function cache(): CacheScreen
    {
        return new CacheScreen(true, self::checks());
    }

    private function background(bool $messages = true, bool $tasks = true, bool $recorded = true): ComposedScreen
    {
        return new ComposedScreen('background', 'Background', 'Everything your application does without a visitor waiting for the answer', [
            new MessagesSection($messages, $recorded, null, self::checks()),
            new TasksSection($tasks, new DeclaredTasks(), self::checks()),
            new CommandsSection(true, self::checks()),
        ]);
    }

    /**
     * @param array<string, Report>                     $reports   family => its report
     * @param array<string, MetricValue>                $totals
     * @param array<string, string>                     $labels
     * @param array<string, array<string, MetricValue>> $keyTotals
     */
    private function reader(array $reports = [], array $totals = [], array $labels = [], array $keyTotals = []): FixedReader
    {
        return new FixedReader(static fn(ReportQuery $query): Report => $reports[$query->family->value] ?? new Report(), $labels, $totals, $keyTotals);
    }

    /** @param array<string, array{string, 'asc'|'desc'}> $sorts */
    private function context(FixedReader $reader, array $sorts = []): DigestContext
    {
        $checks = self::checks();

        return new DigestContext($reader, Period::SixHours, self::NOW, $checks->raised($reader, Period::SixHours, self::NOW), $checks, $sorts);
    }

    /**
     * @param array<string, Report>                     $reports
     * @param array<string, MetricValue>                $totals
     * @param array<string, array<string, MetricValue>> $keyTotals
     * @param array<string, array{string, 'asc'|'desc'}> $sorts
     */
    private function digest(DigestSourceInterface $screen, array $reports = [], array $totals = [], array $keyTotals = [], array $sorts = []): Digest
    {
        return $screen->digest($this->context($this->reader($reports, $totals, keyTotals: $keyTotals), $sorts));
    }

    /** @return list<list<array{string, string, ?string}>> the label, the value and the tone of each figure, group by group */
    private static function figures(Digest $digest): array
    {
        return array_map(static fn(array $group): array => array_map(static fn(DigestFigure $figure): array => [$figure->label, $figure->value, $figure->tone], $group), $digest->groups);
    }

    /** @return list<list<string>> the text of each cell of a card, its worst tag for its problems */
    private static function rows(Digest $digest): array
    {
        $columns = $digest->table->columns ?? [];

        return array_map(static fn(Row $row): array => array_map(static function (Column $column) use ($row): string {
            $cell = $row->cells[$column->id];

            return $cell->kind === 'tags' ? $cell->tags[0]->text ?? '' : $cell->text;
        }, $columns), $digest->table->rows ?? []);
    }

    /** @return list<string> */
    private static function names(Digest $digest): array
    {
        return array_column(self::rows($digest), 0);
    }

    /** @return array{list<string>, ?string, ?string, ?bool, ?array<string, string>} its columns, the sort its header shows, whether it leaves rows out, and what its button asks for */
    private static function head(Digest $digest): array
    {
        $table = $digest->table;

        return [array_map(static fn(Column $column): string => $column->label, $table->columns ?? []), $table?->sort, $table?->direction, $table?->cut, $table?->query];
    }

    /** @return list<array{string, string, string, string, string, array<string, string>, ?string}> */
    private static function alerts(Digest $digest): array
    {
        return array_map(static fn(Alert $alert): array => [$alert->id, $alert->tone, $alert->headline, $alert->source, $alert->path, $alert->query, $alert->anchor], $digest->alerts);
    }

    private static function counted(int $count): MetricValue
    {
        return new MetricValue($count, 0.0, 0.0);
    }

    /** a route whose requests all fall under one bound of the histogram */
    private static function route(string $key, int $requests, string $bound = '10', int $errors = 0, int $slow = 0): ReportRow
    {
        return self::counts($key, array_filter([
            Metric::REQUEST_DURATION_LE_PREFIX . $bound => $requests,
            self::SERVER_ERRORS => $errors,
            Metric::REQUEST_SLOW => $slow,
        ]), [Metric::REQUEST_DURATION => new MetricValue($requests, (float) $bound * $requests, (float) $bound)]);
    }

    private static function repeat(string $unitType, string $unitKey): ReportRow
    {
        $key = $unitType . Entry::KEY_SEPARATOR . $unitKey . Entry::KEY_SEPARATOR . self::QUERY_ID;

        return new ReportRow(md5($key), $key, null, [
            Metric::NPLUS1_CALLS => new MetricValue(1, 12.0, 12.0),
            Metric::NPLUS1_DURATION => new MetricValue(1, 10.0, 10.0),
        ]);
    }

    private static function query(string $hash, ?string $sql, int $count, float $sumMs, int $slow = 0): ReportRow
    {
        return new ReportRow($hash, $sql ?? $hash, $sql, [Metric::QUERY_DURATION => new MetricValue($count, $sumMs, $sumMs)] + ($slow > 0 ? [Metric::QUERY_SLOW => self::counted($slow)] : []));
    }

    private static function exception(string $class, int $count, int $last): ReportRow
    {
        return new ReportRow(md5($class), $class, $class, [Metric::EXCEPTION_COUNT => new MetricValue($count, 0.0, (float) $last)]);
    }

    private static function host(string $host, int $calls, float $totalMs, float $maxMs, int $clientErrors = 0, int $serverErrors = 0, int $failures = 0): ReportRow
    {
        return self::counts($host, array_filter([self::HTTP_4XX => $clientErrors, self::HTTP_5XX => $serverErrors, Metric::HTTP_FAILED => $failures]), [Metric::HTTP_DURATION => new MetricValue($calls, $totalMs, $maxMs)]);
    }

    private static function user(string $identifier, int $requests, int $slow = 0, int $errors = 0): ReportRow
    {
        return self::counts($identifier, array_filter([Metric::USER_DURATION => $requests, Metric::USER_SLOW => $slow, Metric::USER_ERROR => $errors]));
    }

    private static function pool(string $name, int $hits, int $misses): ReportRow
    {
        return self::counts($name, array_filter([Metric::CACHE_HIT => $hits, Metric::CACHE_MISS => $misses]));
    }

    /**
     * @param array<string, int>         $counts  metric type => count
     * @param array<string, MetricValue> $metrics
     */
    private static function counts(string $key, array $counts, array $metrics = []): ReportRow
    {
        return new ReportRow(md5($key), $key, $key, $metrics + array_map(static fn(int $count): MetricValue => self::counted($count), $counts));
    }
}
