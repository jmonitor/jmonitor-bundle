<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedCommandsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\LateTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\CurveSourceInterface;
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
use Jmonitor\JmonitorBundle\Dashboard\View\CardPart;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\FaceItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedSchedules;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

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
        static::assertSame([[['Requests', '27', null]]], self::figures($digest));
        static::assertSame([
            ['app_errors', '5', '10 ms', '10 ms', '1 × 5xx'],
            ['app_slow', '3', '25 ms', '24 ms', '2 slow'],
            ['app_repeats', '4', '10 ms', '10 ms', 'N+1'],
            ['app_slowest', '5', '1.0 s', '975 ms', ''],
            ['app_fast', '10', '10 ms', '10 ms', ''],
        ], self::rows($digest));
        static::assertSame([['Route', 'Requests', 'Avg', 'p95', 'Problems'], 'problems', 'desc', []], self::head($digest));
        static::assertSame(['route', 'GET'], [$digest->table?->rows[0]->cells['route']->kind, $digest->table?->rows[0]->cells['route']->data['method']]);
        static::assertSame([
            ['requests.server_errors', 'bad', '1 server error', 'Requests', 'requests', ['sort' => 'problems', 'dir' => 'desc'], null],
            ['requests.slow', 'warn', '6 slow requests', 'Requests', 'requests', ['sort' => 'problems', 'dir' => 'desc'], null],
        ], self::alerts($digest), 'the check of Queries stays on its own card');
    }

    public function testRequestsWithoutAProblemAreSortedByTheirAverage(): void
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
        static::assertSame(['avg', 'desc', []], \array_slice(self::head($digest), 1), 'the header shows what orders the rows');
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
        static::assertSame(['requests', 'asc', ['sort' => 'requests', 'dir' => 'asc']], \array_slice(self::head($ascending), 1));
        static::assertSame(['desc', 'desc'], [$ascending->table?->directionFor('requests'), $ascending->table?->directionFor('avg')]);

        $problems = $this->digest($this->requests(), [Family::Request->value => new Report([self::route('GET app_a', 10)], null, 1)], sorts: ['requests' => ['problems', 'desc']]);
        static::assertSame(['problems', 'desc', ['sort' => 'problems', 'dir' => 'desc']], \array_slice(self::head($problems), 1), 'a chosen sort stays, even without a problem');
        static::assertSame('asc', $problems->table?->directionFor('problems'));
    }

    public function testASortThatNoColumnOfTheCardHasChoosesNothing(): void
    {
        foreach (['total', 'nothing'] as $sort) {
            $digest = $this->digest($this->requests(), [Family::Request->value => new Report([self::route('GET app_a', 10)], null, 1)], sorts: ['requests' => [$sort, 'asc']]);

            static::assertSame(['avg', 'desc', []], \array_slice(self::head($digest), 1), $sort);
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
        static::assertSame([[['Queries', '127', null]]], self::figures($digest));
        static::assertSame([
            ['SELECT b', '10', '5 ms', '50 ms', '3 slow'],
            [self::SQL, '12', '2 ms', '24 ms', 'N+1'],
            ['SELECT a', '100', '9 ms', '900 ms', ''],
            ['Other queries', '5', '80 ms', '400 ms', ''],
        ], self::rows($digest));
        static::assertSame([['Query', 'Runs', 'Avg', 'Total', 'Problems'], 'problems', 'desc', []], self::head($digest));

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
        static::assertSame([[['Exceptions', '48', 'bad']]], self::figures($digest));
        static::assertSame([['App\\Frequent', '35', '2 min ago'], ['App\\Second', '9', '10 min ago'], ['App\\Third', '3', '15 min ago'], ['App\\Rare', '1', '50 min ago']], self::rows($digest));
        static::assertSame([['Exception', 'Count', 'Last seen'], 'count', 'desc', []], self::head($digest));
        static::assertSame('code', $digest->table?->rows[0]->cells['exception']->kind);
        static::assertSame('4 classes', $digest->far);
    }

    public function testRequestsQueriesAndExceptionsDrawTheirCurveInTheReportOfTheirRows(): void
    {
        $series = static fn(int ...$values): Series => new Series(array_values($values), self::NOW, 60);
        $reader = $this->reader([
            Family::Request->value => new Report([self::route('GET app_a', 10)], self::route('(other)', 2, bound: '100'), 1, $series(0, 5, 7)),
            Family::Query->value => new Report([self::query('a', 'SELECT a', 100, 900.0)], null, 1, $series(1, 2, 3), [Metric::QUERY_DURATION => new MetricValue(127, 1374.0, 300.0)]),
            Family::Exception->value => new Report([self::exception('App\\Frequent', 35, self::NOW - 120)], null, 1, $series(0, 4, 0), [Metric::EXCEPTION_COUNT => self::counted(48)]),
        ]);
        $context = $this->context($reader);

        $digests = array_map(static fn(DigestSourceInterface $screen): Digest => $screen->digest($context), [$this->requests(), $this->queries(), $this->exceptions()]);
        $figures = array_map(static fn(Digest $digest): DigestFigure => $digest->groups[0][0], $digests);

        static::assertSame(
            [['Requests', '12', null, [0, 5, 7]], ['Queries', '127', null, [1, 2, 3]], ['Exceptions', '48', 'bad', [0, 4, 0]]],
            array_map(static fn(DigestFigure $figure): array => [$figure->label, $figure->value, $figure->tone, $figure->series?->values], $figures),
        );
        static::assertSame([Metric::REQUEST_DURATION, Metric::QUERY_DURATION, Metric::EXCEPTION_COUNT], array_map(static fn(ReportQuery $query): ?string => $query->seriesMetric, $reader->queries));
        static::assertSame(['avg 25 ms · p95 85 ms', '1.4 s in SQL', '1 class'], array_map(static fn(Digest $digest): ?string => $digest->far, $digests), 'read from afar, their head adds what their count does not say, from the same report');
    }

    public function testACardThatListsNothingOfItsOwnNamesTheRest(): void
    {
        $requests = $this->digest($this->requests(), [Family::Request->value => new Report([], self::route('(other)', 2), 0)]);
        $queries = $this->digest($this->queries(), [Family::Query->value => new Report([], self::query('(other)', '(other)', 5, 400.0, slow: 2), 0, null, [Metric::QUERY_DURATION => new MetricValue(5, 400.0, 100.0)])]);
        $exceptions = $this->digest($this->exceptions(), [Family::Exception->value => new Report([], self::exception('(other)', 4, self::NOW), 0, null, [Metric::EXCEPTION_COUNT => self::counted(4)])]);

        static::assertSame([['Other routes'], ['Other queries'], ['Other exceptions']], [self::names($requests), self::names($queries), self::names($exceptions)]);
        static::assertTrue($requests->table?->rows[0]->muted);
        static::assertSame([false, false, false], [$requests->empty, $queries->empty, $exceptions->empty]);
    }

    public function testHttpCallsTellTheirCountThenTheHostsTheDatabaseSortsByTheirProblems(): void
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
        static::assertSame([], self::figures($digest), 'its count is in its head');
        static::assertSame([
            ['down.example', '5', '10 ms', '1 no answer'],
            ['broken.example', '5', '10 ms', '2 × 5xx'],
            ['refusing.example', '5', '10 ms', '4 × 4xx'],
            ['slow.example', '5', '800 ms', ''],
            ['fast.example', '50', '10 ms', ''],
        ], self::rows($digest));
        static::assertSame([['Host', 'Calls', 'Avg', 'Problems'], 'problems', 'desc', []], self::head($digest));
        static::assertSame('hosts', $digest->table?->noun);
        static::assertSame([DigestFace::TILES, '70 calls'], [$digest->face?->kind, $digest->far]);
        static::assertSame([
            ['down.example', '5', 'calls', 'avg 10 ms', '1 no answer', null],
            ['broken.example', '5', 'calls', 'avg 10 ms', '2 × 5xx', null],
            ['refusing.example', '5', 'calls', 'avg 10 ms', '4 × 4xx', null],
        ], self::faced($digest->face), 'from afar, the first hosts of the card');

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

    public function testFromAfarAHostCalledOnceSaysOneCall(): void
    {
        $digest = $this->digest($this->http(), [Family::Http->value => new Report([self::host('once.example', 1, 40.0, 40.0)], null, 1, null, [Metric::HTTP_DURATION => new MetricValue(1, 40.0, 40.0)])]);

        static::assertSame('1 call', $digest->far);
        static::assertSame([['once.example', '1', 'call', 'avg 40 ms', null, null]], self::faced($digest->face));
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
        static::assertSame([['User', 'Requests', 'Avg', 'Problems'], 'problems', 'desc', []], self::head($digest));
        static::assertSame([], $digest->alerts, 'the checks of Requests are counted on their own card');

        $query = $reader->queries[0];
        static::assertSame(
            [Family::User, Metric::USER_ERROR, 'count', true, Digest::MAX_LINES, [[Metric::USER_SLOW, 'count']], [Metric::USER_DURATION, 'count']],
            [$query->family, $query->sortMetric, $query->sortField, $query->descending, $query->limit, $query->then, $query->tie],
        );
    }

    public function testFromAfarUsersAreThoseOfTheCardThenOneItemForAllTheOthers(): void
    {
        $listed = [self::user('unlucky', 5, errors: 3), self::user('waiting', 20, slow: 7), self::user('admin', 291), self::user('quiet', 2), self::user('rare', 1)];
        $users = fn(array $rows, ?ReportRow $other, int $known, int $requests): Digest => $this->digest($this->users(), [Family::User->value => new Report($rows, $other, $known, null, [Metric::USER_DURATION => self::counted($requests)])]);

        $digest = $users($listed, null, 12, 400);

        static::assertSame([DigestFace::AVATARS, '12 users'], [$digest->face?->kind, $digest->far]);
        static::assertSame([
            ['unlucky', '5', 'requests', null, '3 × 5xx', null],
            ['waiting', '20', 'requests', null, '7 slow', null],
            ['admin', '291', 'requests', null, null, null],
            ['quiet', '2', 'requests', null, null, null],
            ['rare', '1', 'request', null, null, null],
            ['Other users', '81', 'requests', null, null, '+7'],
        ], self::faced($digest->face), 'the users the card has no room for are counted with their requests');

        $slowest = $this->digest($this->users(), [Family::User->value => new Report([self::user('admin', 291)], null, 1, null, [Metric::USER_DURATION => self::counted(300)])], sorts: ['users' => ['avg', 'desc']]);
        static::assertSame([['admin', '<1 ms', 'avg', null, null, null], ['Other users', '9', 'requests', null, null, '+']], self::faced($slowest->face), 'a card sorted by the average shows it');

        $uncounted = $users(\array_slice($listed, 0, 4), self::user('(other)', 40), 4, 358);
        static::assertSame('5+ users', $uncounted->far);
        static::assertSame(['Other users', '40', 'requests', null, null, '+'], self::faced($uncounted->face)[4], 'users nobody counted have no number');

        static::assertCount(5, self::faced($users($listed, null, 5, 319)->face), 'without anyone else, no item');
    }

    public function testTheOtherUsersHaveTheirRowWhileThereIsRoom(): void
    {
        $names = fn(int $count): array => self::names($this->digest($this->users(), [Family::User->value => new Report(array_map(static fn(int $rank): ReportRow => self::user('u' . $rank, 10 - $rank), range(1, $count)), self::user('(other)', 7), $count, null, [Metric::USER_DURATION => self::counted(10)])]));

        static::assertSame(['u1', 'u2', 'u3', 'u4', 'Other users'], $names(4));
        static::assertSame(['u1', 'u2', 'u3', 'u4', 'u5'], $names(5));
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
        static::assertSame([['Pool', 'Reads', 'Hit rate'], 'reads', 'desc', []], self::head($digest));
        static::assertSame([['cache.fine', '100', '90 %'], ['cache.colder', '40', '0 %'], ['cache.cold', '32', '6.3 %'], ['cache.rare', (string) (CacheHitRateCheck::MIN_READS - 1), '0 %']], self::rows($digest));
        static::assertSame([[null, null], ['warn', 'Low hit rate'], ['warn', 'Low hit rate'], [null, null]], array_map(static fn(Row $row): array => [$row->cells['rate']->tone, $row->cells['rate']->data['title'] ?? null], $digest->table->rows ?? []));
        static::assertSame([['cache.low_hit_rate', 'warn', '2 pools under 50 %', 'Cache', 'cache', ['sort' => 'problems', 'dir' => 'desc'], 'jm-pools-wrap']], self::alerts($digest));
        static::assertSame([DigestFace::GAUGES, '191 reads'], [$digest->face?->kind, $digest->far]);
        static::assertSame([
            ['cache.fine', '90 %', null, '100 reads', null, null],
            ['cache.colder', '0 %', null, '40 reads', 'low hit rate', null],
            ['cache.cold', '6.3 %', null, '32 reads', 'low hit rate', null],
        ], self::faced($digest->face), 'from afar, the first pools of the card');
        static::assertSame([null, 'warn', 'warn'], array_map(static fn(FaceItem $item): ?string => $item->value->tone, $digest->face->items ?? []));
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
        static::assertSame('pools', $digest->table?->noun);

        $full = $this->digest($this->cache(), [Family::Cache->value => new Report(array_map(static fn(int $rank): ReportRow => self::pool('cache.' . $rank, 10 - $rank, 0), range(1, 5)), $other, 5, null, [])]);
        static::assertSame(['cache.1', 'cache.2', 'cache.3', 'cache.4', 'cache.5'], self::names($full));

        $none = $this->digest($this->cache());
        static::assertSame([null, 'Nothing recorded'], [$none->table, $none->none]);
    }

    public function testTheCacheListsItsPoolsAtZeroWithoutARead(): void
    {
        $digest = $this->digest(new CacheScreen(true, self::checks(), ['cache.app' => 'Redis', 'app.idle' => 'Array']));

        static::assertTrue($digest->empty, 'the card alone does not make the period one with data');
        static::assertSame([['app.idle', '0', '—'], ['cache.app', '0', '—']], self::rows($digest));
        static::assertNull($digest->far);
        static::assertSame([['app.idle', '—', null, '0 reads', null, null], ['cache.app', '—', null, '0 reads', null, null]], self::faced($digest->face));
    }

    public function testBackgroundHasOnePartPerSectionEachWithItsOwnTable(): void
    {
        $nightly = new TaskKey('default', 'nightly', 'App\\Task\\Nightly', 'every day');
        $digest = $this->digest($this->background(), [
            Family::Message->value => new Report([
                self::counts('App\\Message\\Fine', [Metric::MESSAGE_SENT => 100, Metric::MESSAGE_DURATION => 90], [Metric::MESSAGE_LAST_RUN => self::ranAgo(5)]),
                self::counts('App\\Message\\SendInvoice', [Metric::MESSAGE_SENT => 50, Metric::MESSAGE_DURATION => 40, Metric::MESSAGE_FAILED => 3, Metric::MESSAGE_RETRIED => 6], [Metric::MESSAGE_LAST_RUN => self::ranAgo(120)]),
                self::counts('App\\Message\\Retried', [Metric::MESSAGE_DURATION => 4, Metric::MESSAGE_RETRIED => 2], [Metric::MESSAGE_LAST_RUN => self::ranAgo(60)]),
            ], null, 3, null, [Metric::MESSAGE_SENT => self::counted(150), Metric::MESSAGE_DURATION => self::counted(134), Metric::MESSAGE_FAILED => self::counted(3)]),
            Family::Task->value => new Report([
                self::counts($nightly->toString(), [Metric::TASK_DURATION => 7, Metric::TASK_FAILED => 5], [Metric::TASK_LAST_RUN => self::ranAgo(7200)]),
            ], null, 1, null, [Metric::TASK_DURATION => self::counted(7), Metric::TASK_FAILED => self::counted(5)]),
            Family::Command->value => new Report([
                self::counts('app:import', [Metric::COMMAND_DURATION => 12, Metric::COMMAND_FAILED => 1], [Metric::COMMAND_LAST_RUN => self::ranAgo(3600)]),
                self::counts('app:export', [Metric::COMMAND_DURATION => 2], [Metric::COMMAND_LAST_RUN => self::ranAgo(30)]),
            ], self::counts('(other)', [Metric::COMMAND_DURATION => 1]), 2, null, [Metric::COMMAND_DURATION => self::counted(14), Metric::COMMAND_FAILED => self::counted(1)]),
        ], [Metric::MESSAGE_FAILED => self::counted(3), Metric::TASK_FAILED => self::counted(5), Metric::COMMAND_FAILED => self::counted(1)]);

        static::assertSame(['background', 'Background', 'bad', false, [], null], [$digest->id, $digest->title, $digest->tone, $digest->empty, $digest->groups, $digest->table]);
        static::assertSame([['background-tasks', 'Scheduled tasks'], ['background-messages', 'Messages'], ['background-commands', 'Commands']], array_map(static fn(CardPart $part): array => [$part->id, $part->title], $digest->parts), 'what runs next comes first');
        static::assertSame([
            ['App\\Message\\SendInvoice', '2 min ago', '40', '<1 ms', '3 failed'],
            ['App\\Message\\Retried', '1 min ago', '4', '<1 ms', '2 retried'],
            ['App\\Message\\Fine', '5 s ago', '90', '<1 ms', ''],
        ], self::rows($digest, 1));
        static::assertSame([['App\\Task\\Nightly', '—', '2 h ago', '5 failed']], self::rows($digest, 0));
        static::assertSame([
            ['app:import', '1 h ago', '12', '<1 ms', '1 failed'],
            ['app:export', '30 s ago', '2', '<1 ms', ''],
            ['Other commands', '—', '1', '<1 ms', ''],
        ], self::rows($digest, 2));
        static::assertSame([['Messages', 'Last run', 'Runs', 'Avg', 'Problems'], 'problems', 'desc', []], self::head($digest, 1));
        static::assertSame([['Scheduled tasks', 'Next run', 'Last run', 'Problems'], 'next', 'asc', []], self::head($digest, 0));
        static::assertSame([['Commands', 'Last run', 'Runs', 'Avg', 'Problems'], 'problems', 'desc', []], self::head($digest, 2));
        static::assertSame(
            [[DigestFace::NEXT, null, '', '1 task'], [DigestFace::LINES, '134', 'handled', null], [DigestFace::LINES, null, '', null]],
            array_map(static fn(CardPart $part): array => [$part->face->kind, $part->face->figure, $part->face->label, $part->far], $digest->parts),
        );
        static::assertSame([
            ['App\\Message\\SendInvoice', '40', null, null, '3 failed', null],
            ['App\\Message\\Retried', '4', null, null, '2 retried', null],
            ['App\\Message\\Fine', '90', null, null, null, null],
        ], self::faced($digest->parts[1]->face), 'a message is read by its runs');
        static::assertSame([['App\\Task\\Nightly', '—', null, 'every day', '5 failed', null]], self::faced($digest->parts[0]->face));
        static::assertSame([
            ['app:import', '1 h ago', null, null, '1 failed', null],
            ['app:export', '30 s ago', null, null, null, null],
            ['Other commands', '—', null, null, null, null],
        ], self::faced($digest->parts[2]->face), 'and a command by its last run');
        static::assertSame([
            ['tasks.failed', 'bad', '5 failed task runs', 'Background', 'background', ['sort' => 'tasks.problems', 'dir' => 'desc'], 'jm-tasks'],
            ['messages.failed', 'bad', '3 failed messages', 'Background', 'background', ['sort' => 'messages.problems', 'dir' => 'desc'], 'jm-messages'],
            ['commands.failed', 'bad', '1 failed command run', 'Background', 'background', ['sort' => 'commands.problems', 'dir' => 'desc'], 'jm-commands'],
        ], self::alerts($digest), 'each leads to its section, sorted by what failed');
    }

    public function testAPartWithoutAFailureRestsOnWhatItsFaceShowsAndTakesItsOwnSort(): void
    {
        $reports = [
            Family::Message->value => new Report([self::counts('App\\Message\\Sent', [Metric::MESSAGE_SENT => 9])], self::counts('(other)', [Metric::MESSAGE_DURATION => 3]), 1),
            Family::Command->value => new Report([
                self::counts('app:often', [Metric::COMMAND_DURATION => 8], [Metric::COMMAND_LAST_RUN => self::ranAgo(900)]),
                self::counts('app:rare', [], [Metric::COMMAND_DURATION => new MetricValue(2, 900.0, 800.0), Metric::COMMAND_LAST_RUN => self::ranAgo(60)]),
            ], null, 2),
        ];
        $digest = $this->digest($this->background(), $reports);

        static::assertSame(['ok', false, 'runs', 'last'], [$digest->tone, $digest->empty, self::head($digest, 1)[1], self::head($digest, 2)[1]], 'the messages by their runs, the commands by their last one');
        static::assertSame([['App\\Message\\Sent', '—', '0', '—', ''], ['Other messages', '—', '3', '<1 ms', '']], self::rows($digest, 1), 'a message only sent never ran');
        static::assertNull($digest->parts[0]->table, 'without a task, the part stays without a table');
        static::assertSame(['app:rare', 'app:often'], self::names($digest, 2));

        $chosen = $this->digest($this->background(), $reports, sorts: ['background' => ['avg', 'desc'], 'background-commands' => ['runs', 'desc']]);
        static::assertSame(['app:often', 'app:rare'], self::names($chosen, 2));
        static::assertSame(['runs', 'desc', []], \array_slice(self::head($chosen, 2), 1), 'its modal has three tables, which keep their own sorts');
        static::assertSame('runs', self::head($chosen, 1)[1]);
        static::assertSame([['app:often', '8', 'runs', null, null, null], ['app:rare', '2', 'runs', null, null, null]], self::faced($chosen->parts[2]->face), 'a face shows the figure its card is sorted by');

        $slowest = $this->digest($this->background(), $reports, sorts: ['background-messages' => ['last', 'desc'], 'background-commands' => ['avg', 'desc']]);
        static::assertSame([['App\\Message\\Sent', '—'], ['Other messages', '—']], array_map(static fn(array $item): array => \array_slice($item, 0, 2), self::faced($slowest->parts[1]->face)));
        static::assertSame([null, null], array_column(self::faced($slowest->parts[2]->face), 2), 'a duration needs no unit');
    }

    public function testATaskDeployedWithAnotherScheduleIsOneRow(): void
    {
        $key = static fn(string $trigger): string => (new TaskKey('default', 'nightly', 'App\\Task\\Nightly', $trigger))->toString();
        $digest = $this->digest($this->background(), [Family::Task->value => new Report([
            self::counts($key('every day'), [Metric::TASK_DURATION => 7, Metric::TASK_FAILED => 1], [Metric::TASK_LAST_RUN => self::ranAgo(7200)]),
            self::counts($key('every hour'), [Metric::TASK_DURATION => 3, Metric::TASK_FAILED => 1], [Metric::TASK_LAST_RUN => self::ranAgo(60)]),
        ], null, 2)]);

        static::assertSame([['App\\Task\\Nightly', '—', '1 min ago', '2 failed']], self::rows($digest, 0));
    }

    public function testALateTaskRaisesTheCardEvenWhenNothingRanInThePeriod(): void
    {
        $nightly = RecurringMessage::every('1 day', new RunCommandMessage('app:nightly'), '@' . (self::NOW - 180000));
        $declared = new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($nightly)]));
        $kept = new Report([self::counts((new TaskKey('default', $nightly->getId(), 'app:nightly', 'every 1 day'))->toString(), [Metric::TASK_DURATION => 1], [Metric::TASK_LAST_RUN => self::ranAgo(180000)])], null, 1);
        $screen = new ComposedScreen('background', 'Background', '', [new TasksSection(true, $declared, self::checks())]);

        $digest = $screen->digest($this->context(new FixedReader(static fn(ReportQuery $query): Report => $query->period === Period::SixHours ? new Report() : $kept)));

        static::assertSame(['bad', false], [$digest->tone, $digest->empty]);
        static::assertSame([['app:nightly', '1 d late', '2 d ago', '']], self::rows($digest, 0));
        static::assertSame([['tasks.late', 'bad', '1 late task', 'Background', 'background', ['sort' => 'tasks.late', 'dir' => 'desc'], 'jm-tasks']], self::alerts($digest));
    }

    public function testFromAfarTheTasksAreThoseThatRunNextWhateverTheSortOfTheirTable(): void
    {
        $tasks = [];
        $rows = [];

        foreach (['app:far' => 60, 'app:last' => 600, 'app:later' => 1800, 'app:soon' => 3000, 'app:nightly' => 180000] as $command => $ago) {
            $every = $command === 'app:nightly' ? '1 day' : '1 hour';
            $tasks[] = $task = RecurringMessage::every($every, new RunCommandMessage($command), '@' . (self::NOW - $ago));
            $rows[] = self::counts((new TaskKey('default', $task->getId(), $command, 'every ' . $every))->toString(), [Metric::TASK_DURATION => 1], [Metric::TASK_LAST_RUN => self::ranAgo($ago)]);
        }

        $declared = new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add(...$tasks)]));
        $screen = new ComposedScreen('background', 'Background', '', [new TasksSection(true, $declared, self::checks())]);

        $part = $this->digest($screen, [Family::Task->value => new Report($rows, null, 5)], sorts: ['background-tasks' => ['last', 'desc']])->parts[0];

        static::assertSame(['app:far', 'app:last', 'app:later', 'app:soon', 'app:nightly'], array_column(array_map(static fn(Row $row): array => [$row->cells['name']->text], $part->table->rows ?? []), 0));
        static::assertSame([DigestFace::NEXT, '5 tasks'], [$part->face->kind, $part->far]);
        static::assertSame([
            ['app:nightly', '1 d late', null, 'every 1 day', null, null],
            ['app:soon', 'in 10 min', null, 'every 1 hour', null, null],
            ['app:later', 'in 30 min', null, 'every 1 hour', null, null],
            ['app:last', 'in 50 min', null, 'every 1 hour', null, null],
        ], self::faced($part->face), 'the late one first, as it takes the place of the next one');
        static::assertSame('bad', $part->face->items[0]->value->tags[0]->tone ?? null);

        $undeclared = new ComposedScreen('background', 'Background', '', [new TasksSection(true, new DeclaredTasks(), self::checks())]);
        $uncounted = $this->digest($undeclared, [Family::Task->value => new Report([], self::counts('(other)', [Metric::TASK_DURATION => 3]), 0)])->parts[0];
        static::assertSame([[['Other tasks', '—', null, null, null, null]], '1+ tasks'], [self::faced($uncounted->face), $uncounted->far], 'tasks nobody counted still have their line');
        static::assertCount(4, self::faced($this->digest($screen, [Family::Task->value => new Report($rows, self::counts('(other)', [Metric::TASK_DURATION => 3]), 5)])->parts[0]->face));
    }

    public function testBackgroundOnlyTellsTheSectionsThatAreAvailableAndRecorded(): void
    {
        $parts = function (ComposedScreen $screen): array {
            $read = array_map(static fn(CardPart $part): array => [$part->id, $part->title], $this->digest($screen)->parts);
            static::assertSame($read, array_map(static fn(CardPart $part): array => [$part->id, $part->title], $screen->digestParts()), 'the parts awaited are those read');
            static::assertSame(
                array_map(static fn(CardPart $part): ?string => $part->face->kind, $this->digest($screen)->parts),
                array_map(static fn(CardPart $part): ?string => $part->face->kind, $screen->digestParts()),
                'with the face they will have',
            );

            return array_column($read, 1);
        };

        static::assertSame(['Scheduled tasks', 'Messages', 'Commands'], $parts($this->background()), 'what runs next comes first');
        static::assertSame(['Messages', 'Commands'], $parts($this->background(tasks: false)));
        static::assertSame(['Commands'], $parts($this->background(messages: false, tasks: false)));
        static::assertSame(['Scheduled tasks', 'Commands'], $parts($this->background(recorded: false)), 'messages whose queues alone are read have no part');
    }

    public function testADigestHasAtMostFiveRows(): void
    {
        $rows = array_map(static fn(int $rank): ReportRow => self::exception('App\\E' . $rank, 10 - $rank, self::NOW), range(1, 7));

        $digest = $this->digest($this->exceptions(), [Family::Exception->value => new Report($rows, null, 7, null, [Metric::EXCEPTION_COUNT => self::counted(35)])]);

        static::assertCount(5, $digest->table->rows ?? []);
    }

    public function testWithoutDataEveryDigestKeepsItsFiguresMutedWithoutATableAndSaysItIsEmpty(): void
    {
        $expected = [
            'requests' => [[['Requests', '0', null]]],
            'queries' => [[['Queries', '0', null]]],
            'exceptions' => [[['Exceptions', '0', null]]],
            'http' => [],
            'users' => [],
            'background' => [],
            'cache' => [],
        ];

        foreach ([$this->requests(), $this->queries(), $this->exceptions(), $this->http(), $this->users(), $this->background(), $this->cache()] as $screen) {
            $digest = $this->digest($screen);

            static::assertSame($expected[$screen->id()], self::figures($digest), $screen->id());
            static::assertSame(['ok', null, true, null], [$digest->tone, $digest->table, $digest->empty, $digest->far], $screen->id());
            static::assertSame($screen->id() === 'exceptions' ? 'No exception' : 'Nothing recorded', $digest->none, $screen->id());
            static::assertSame([], array_merge($digest->face->items ?? [], ...array_map(static fn(CardPart $part): array => array_merge($part->face->items ?? [], array_filter([$part->far, $part->face->figure])), $digest->parts)), $screen->id() . ' has nothing to show from afar');
            static::assertSame(array_map(static fn(array $group): array => array_column($group, 0), $expected[$screen->id()]), $screen->digestFigures(), $screen->id() . ' awaits the figures it shows');
            static::assertSame($screen instanceof CurveSourceInterface, $digest->curve, $screen->id() . ' awaits the curve it draws');
            $figures = array_merge(...$digest->groups);
            static::assertSame($figures === [] ? [] : [true], array_values(array_unique(array_map(static fn(DigestFigure $figure): bool => $figure->isMuted(), $figures))), $screen->id());
        }
    }

    public function testADigestReadsOneReportOfItsFamilyAndBackgroundWhenEachLastRanToo(): void
    {
        $families = [
            'requests' => [Family::Request],
            'queries' => [Family::Query],
            'exceptions' => [Family::Exception],
            'http' => [Family::Http],
            'users' => [Family::User],
            'background' => [Family::Task, Family::Task, Family::Message, Family::Message, Family::Command, Family::Command],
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
            new LateTasksCheck(),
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
    private static function rows(Digest $digest, ?int $part = null): array
    {
        $table = self::table($digest, $part);
        $columns = $table->columns ?? [];

        return array_map(static fn(Row $row): array => array_map(static function (Column $column) use ($row): string {
            $cell = $row->cells[$column->id];

            return $cell->kind === 'tags' ? $cell->tags[0]->text ?? '' : $cell->text;
        }, $columns), $table->rows ?? []);
    }

    /** @return list<string> */
    private static function names(Digest $digest, ?int $part = null): array
    {
        return array_column(self::rows($digest, $part), 0);
    }

    /** @return array{list<string>, ?string, ?string, ?array<string, string>} its columns, the sort its header shows, and what its button asks for */
    private static function head(Digest $digest, ?int $part = null): array
    {
        $table = self::table($digest, $part);

        return [array_map(static fn(Column $column): string => $column->label, $table->columns ?? []), $table?->sort, $table?->direction, $table?->query];
    }

    /** @return list<array{string, string, string, string, string, array<string, string>, ?string}> */
    private static function alerts(Digest $digest): array
    {
        return array_map(static fn(Alert $alert): array => [$alert->id, $alert->tone, $alert->headline, $alert->source, $alert->path, $alert->query, $alert->anchor], $digest->alerts);
    }

    /** @return list<array{string, string, ?string, ?string, ?string, ?string}> the name of each item of a face, its value, its unit, what goes with it, its tag and how many rows it stands for */
    private static function faced(?DigestFace $face): array
    {
        return array_map(static fn(FaceItem $item): array => [$item->name->text, $item->value->text, $item->unit, $item->detail, $item->tag?->text, $item->count], $face->items ?? []);
    }

    private static function table(Digest $digest, ?int $part): ?DigestTable
    {
        return $part === null ? $digest->table : $digest->parts[$part]->table;
    }

    private static function ranAgo(int $seconds): MetricValue
    {
        return new MetricValue(1, 0.0, (float) (self::NOW - $seconds));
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
