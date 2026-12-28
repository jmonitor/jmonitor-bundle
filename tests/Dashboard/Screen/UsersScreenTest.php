<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Doctrine\DBAL\DriverManager;
use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Screen\UsersScreen;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalReader;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalStorage;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Tests\Dashboard\Check\OtherSeverityCheck;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UsersScreenTest extends TestCase
{
    private const NOW = 1800000000;
    private const SERVER_ERRORS = Metric::REQUEST_STATUS_PREFIX . '5xx';

    public function testTheScreenDeclaresItself(): void
    {
        $screen = self::screen();

        static::assertSame('users', $screen->id());
        static::assertSame('Users', $screen->label());
        static::assertSame('Activity per signed-in user', $screen->heading());
        static::assertTrue($screen->isAvailable());
        static::assertSame(['problems' => 'desc', 'requests' => 'desc', 'avg' => 'desc', 'slow' => 'desc'], $screen->sorts());
    }

    public function testTheScreenIsUnavailableWithoutTheCapture(): void
    {
        static::assertFalse((new UsersScreen(false, self::checks(), 1000))->isAvailable());
    }

    public function testEverySortIsComputedByTheDatabase(): void
    {
        $sorts = [
            'problems' => [Metric::USER_ERROR, 'count'],
            'requests' => [Metric::USER_DURATION, 'count'],
            'avg' => [Metric::USER_DURATION, 'avg'],
            'slow' => [Metric::USER_SLOW, 'count'],
        ];
        $then = ['problems' => [[Metric::USER_SLOW, 'count']], 'slow' => [[Metric::USER_ERROR, 'count']]];

        static::assertSame(array_keys(self::screen()->sorts()), array_keys($sorts));

        foreach ($sorts as $sort => [$metric, $field]) {
            foreach (['desc' => true, 'asc' => false] as $direction => $descending) {
                $reader = self::reader([self::user('h1', 'alice')]);
                self::screen()->build($reader, Period::SixHours, self::NOW, $sort, $direction);

                static::assertCount(1, $reader->queries);
                $query = $reader->queries[0];
                static::assertSame(Family::User, $query->family);
                static::assertSame(Period::SixHours, $query->period);
                static::assertSame(self::NOW, $query->now);
                static::assertSame($metric, $query->sortMetric, $sort);
                static::assertSame($field, $query->sortField, $sort);
                static::assertSame($descending, $query->descending, $sort . ' ' . $direction);
                static::assertSame(50, $query->limit);
                static::assertSame($then[$sort] ?? [], $query->then, $sort);
                static::assertSame([Metric::USER_DURATION, 'count'], $query->tie, $sort);
                static::assertNull($query->seriesMetric);
                static::assertSame([], $reader->labelRequests);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function removedSorts(): iterable
    {
        yield 'total' => ['total'];
        yield 'errors' => ['errors'];
        yield 'unknown' => ['unknown'];
    }

    #[DataProvider('removedSorts')]
    public function testARemovedSortFallsBackToTheDefault(string $sort): void
    {
        $reader = self::reader([self::user('h1', 'alice')]);
        $view = self::screen()->build($reader, Period::OneHour, self::NOW, $sort, 'desc');

        static::assertSame([Metric::USER_ERROR, 'count', true], [$reader->queries[0]->sortMetric, $reader->queries[0]->sortField, $reader->queries[0]->descending]);
        static::assertSame(['alice'], array_map(static fn(Row $row): string => $row->cells['user']->text, $view->tables[0]->rows));
    }

    public function testTheColumnsOfTheTable(): void
    {
        $table = self::build([self::user('h1', 'alice')])->tables[0];

        static::assertSame('users', $table->id);
        static::assertSame('Users', $table->title);
        static::assertTrue($table->titled);
        static::assertSame(['user', 'users'], [$table->nounFor(1), $table->nounFor(2)]);
        static::assertTrue($table->wide);
        static::assertSame(
            [['user', 'User', false, null, null], ['track', 'Activity', false, null, null], ['requests', 'Requests', true, 'requests', null], ['avg', 'Avg', true, 'avg', 'The mean response time of their requests.'], ['problems', 'Problems', false, 'problems', null]],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort, $column->definition], $table->columns),
        );
        $bucket = Period::OneHour->bucketFor(self::NOW);
        static::assertSame([$bucket - 59 * 60, $bucket - 29 * 60, $bucket], $table->columns[1]->scale?->times);
        static::assertSame(['band' => 'Active', 'warn' => 'Slow request', 'bad' => 'Server error'], $table->columns[1]->scale?->keys);
        static::assertSame([null, null, null, null], array_map(static fn(int $rank): mixed => $table->columns[$rank]->scale, [0, 2, 3, 4]));
    }

    public function testTheCellsOfAUser(): void
    {
        $table = self::build([self::user('h1', 'alice@example.com', 12, 3000.0, 2, 1), self::user('h2', 'bob', 3, 30.0)])->tables[0];
        $row = $table->rows[0];

        static::assertSame('h1', $row->key);
        static::assertFalse($row->muted);
        static::assertSame(['data-jm-user' => 'alice@example.com', 'data-jm-requests' => '12'], $row->attributes);
        static::assertSame(
            ['user' => 'alice@example.com', 'track' => 'Active in 0 of 60 intervals', 'requests' => '12', 'avg' => '250 ms', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame(['user', 'A', hash('sha256', 'alice@example.com')], [$row->cells['user']->kind, $row->cells['user']->data['initial'], $row->cells['user']->data['gravatar']]);
        static::assertArrayNotHasKey('gravatar', $table->rows[1]->cells['user']->data, 'a name that is not an email address has no Gravatar');
        static::assertSame(['text', 'track'], [$row->cells['requests']->kind, $row->cells['track']->kind]);
        static::assertSame('3', $table->rows[1]->cells['requests']->text);
    }

    public function testTheTrackOfAUserTellsWhenTheyWereThereAndWhatWentWrong(): void
    {
        $reader = self::reader([self::user('h1', 'alice', 9, 90.0, 3, 1), self::user('h2', 'bob')], other: self::user('ho', Aggregator::OTHER, 2));
        $reader->keyTimelines = [
            Metric::USER_DURATION => [new KeyTimeline('h1', 'alice', [0 => 2, 1 => 1, 2 => 1, 10 => 4, 59 => 1], 0.0), new KeyTimeline('ho', Aggregator::OTHER, [30 => 2], 0.0)],
            Metric::USER_SLOW => [new KeyTimeline('h1', 'alice', [1 => 1, 10 => 2], 0.0)],
            Metric::USER_ERROR => [new KeyTimeline('h1', 'alice', [10 => 1], 0.0)],
        ];

        $rows = self::screen()->build($reader, Period::OneHour, self::NOW, 'requests', 'desc')->tables[0]->rows;
        $track = $rows[0]->cells['track']->track;

        static::assertSame([[Period::OneHour, self::NOW, [Metric::USER_DURATION, Metric::USER_SLOW, Metric::USER_ERROR], ['h1', 'h2', 'ho']]], $reader->keyTimelineRequests);
        static::assertNotNull($track);
        static::assertSame('Active in 5 of 60 intervals', $track->spoken);
        static::assertSame([0, 1, 2, 10, 59], array_keys(array_filter($track->active)));
        static::assertSame(
            [1 => ['tone' => 'warn', 'text' => '1 slow request · 58 min ago'], 10 => ['tone' => 'bad', 'text' => '1 server error · 2 slow requests · 49 min ago']],
            $track->problems,
        );
        static::assertSame(['Active in 0 of 60 intervals', []], [$rows[1]->cells['track']->text, $rows[1]->cells['track']->track?->problems]);
        static::assertSame([30], array_keys(array_filter($rows[2]->cells['track']->track?->active ?? [])), 'the other users have a track too');
    }

    public function testAnIgnoredCheckLeavesNeitherItsMarksNorItsKey(): void
    {
        $build = static function (string ...$ignored): ScreenView {
            $reader = self::reader([self::user('h1', 'alice', 9, 90.0, 3, 1)]);
            $reader->keyTimelines = [
                Metric::USER_DURATION => [new KeyTimeline('h1', 'alice', [1 => 1, 10 => 4], 0.0)],
                Metric::USER_SLOW => [new KeyTimeline('h1', 'alice', [1 => 1, 10 => 2], 0.0)],
                Metric::USER_ERROR => [new KeyTimeline('h1', 'alice', [10 => 1], 0.0)],
            ];

            return (new UsersScreen(true, new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck()], array_values($ignored)), 1000))->build($reader, Period::OneHour, self::NOW, 'requests', 'desc');
        };
        $told = static fn(ScreenView $view): array => [
            array_map(static fn(array $mark): string => $mark['tone'], $view->tables[0]->rows[0]->cells['track']->track?->problems ?? []),
            array_keys($view->tables[0]->columns[1]->scale?->keys ?? []),
        ];

        static::assertSame([[1 => 'warn', 10 => 'warn'], ['band', 'warn']], $told($build('requests.server_errors')));
        static::assertSame([[10 => 'bad'], ['band', 'bad']], $told($build('requests.slow')));
        static::assertSame([[], ['band']], $told($build('requests.server_errors', 'requests.slow')));
        static::assertCount(2, $build('requests.server_errors', 'requests.slow')->tables[0]->rows[0]->cells['track']->track?->bands() ?? [], 'the bands stay');
    }

    public function testTheCardOfPresenceTellsTheUsersOfEachBucket(): void
    {
        $counts = array_fill(0, 60, 2);
        [$counts[20], $counts[40], $counts[58], $counts[59]] = [7, 7, 3, 1];
        $card = static function (Period $period) use ($counts): DetailCard {
            $reader = self::reader([self::user('h1', 'alice'), self::user('h2', 'bob')], other: self::user('ho', Aggregator::OTHER), keyCount: 12);
            $reader->keyCounts = [Metric::USER_DURATION => $counts];
            $view = self::screen()->build($reader, $period, self::NOW, 'requests', 'desc');

            static::assertSame([[$period, self::NOW, Metric::USER_DURATION]], $reader->keyCountRequests);
            static::assertCount(1, $view->detail);
            static::assertFalse($view->hasCards(), 'the tiles keep their totals beside it');

            return self::presence($view);
        };

        $hour = $card(Period::OneHour);
        [$big, $figures] = $hour->zones[0]->parts;
        $plot = $hour->zones[1]->parts[0];

        static::assertSame(['users-presence', 'Signed-in users', 'Users who made at least one request, per minute.'], [$hour->key, $hour->title, $hour->hint]);
        static::assertInstanceOf(BigValue::class, $big);
        static::assertSame(['Users', '13+', true, 'Signed-in users who made at least one request.'], [$big->label, $big->value, $big->labelled, $big->hint]);
        static::assertInstanceOf(FigureList::class, $figures);
        static::assertSame(
            [['Last minute', '3', 'Users who made a request in the last full minute.', null], ['Peak', '7', 'The most users in one minute.', '19 min ago']],
            array_map(static fn(Figure $figure): array => [$figure->label, $figure->value, $figure->hint, $figure->detail], $figures->figures),
        );
        static::assertInstanceOf(Plot::class, $plot);
        static::assertSame([Plot::AREA, $counts, Period::OneHour->bucketFor(self::NOW), 60, 'count'], [$plot->kind, $plot->series[0]->values, $plot->lastBucket, $plot->bucketSeconds, $plot->unit]);
        static::assertTrue($plot->series[0]->filled);

        $figures = $card(Period::SixHours)->zones[0]->parts[1];
        static::assertInstanceOf(FigureList::class, $figures);
        static::assertSame(['Last 6 minutes', 'Users who made a request in the last full 6 minutes.'], [$figures->figures[0]->label, $figures->figures[0]->hint]);
    }

    public function testTheBucketStillFillingOnlyTellsSinceWhen(): void
    {
        $now = Period::SixHours->bucketFor(self::NOW) + 200;
        $reader = self::reader([self::user('h1', 'alice', 9, 90.0, 2, 1)]);
        $reader->keyCounts = [Metric::USER_DURATION => [...array_fill(0, 59, 0), 1]];
        $reader->keyTimelines = [
            Metric::USER_DURATION => [new KeyTimeline('h1', 'alice', [58 => 1, 59 => 1], 0.0)],
            Metric::USER_SLOW => [new KeyTimeline('h1', 'alice', [58 => 1, 59 => 1], 0.0)],
        ];

        $view = self::screen()->build($reader, Period::SixHours, $now, 'requests', 'desc');
        $figures = self::presence($view)->zones[0]->parts[1];

        static::assertInstanceOf(FigureList::class, $figures);
        static::assertSame('since 3 min ago', $figures->figures[1]->detail);
        static::assertSame(
            [58 => '1 slow request · 9 min ago', 59 => '1 slow request · since 3 min ago'],
            array_map(static fn(array $mark): string => $mark['text'], $view->tables[0]->rows[0]->cells['track']->track?->problems ?? []),
        );

        $reader->keyCounts = [Metric::USER_DURATION => [...array_fill(0, 59, 0), 1]];
        $figures = self::presence(self::screen()->build($reader, Period::SixHours, $now - 170, 'requests', 'desc'))->zones[0]->parts[1];

        static::assertInstanceOf(FigureList::class, $figures);
        static::assertSame('30 s ago', $figures->figures[1]->detail, 'under a minute, the start of the bucket is close enough');
    }

    public function testAPeriodWithoutAUserInAnyBucketHasAPeakOfZeroWithoutItsInstant(): void
    {
        $figures = self::presence(self::build([self::user('h1', 'alice')]))->zones[0]->parts[1];

        static::assertInstanceOf(FigureList::class, $figures);
        static::assertSame([['Last minute', '0', null], ['Peak', '0', null]], array_map(static fn(Figure $figure): array => [$figure->label, $figure->value, $figure->detail], $figures->figures));
    }

    public function testTheTagsComeInOrder(): void
    {
        $rows = self::build([
            self::user('h1', 'alice', 12, 30.0, 2, 1),
            self::user('h2', 'bob', 5, 30.0, 0, 1200),
            self::user('h3', 'carol', 4, 30.0, 3),
            self::user('h4', 'dave'),
        ])->tables[0]->rows;
        $tags = static fn(Row $row): array => array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone, $tag->path, $tag->table], $row->cells['problems']->tags);

        static::assertSame('tags', $rows[0]->cells['problems']->kind);
        static::assertSame([['1 × 5xx', 'bad', 'exceptions', null], ['2 slow', 'warn', null, null]], $tags($rows[0]));
        static::assertSame([['1,200 × 5xx', 'bad', 'exceptions', null]], $tags($rows[1]));
        static::assertSame([['3 slow', 'warn', null, null]], $tags($rows[2]));
        static::assertSame([], $tags($rows[3]));
    }

    public function testOtherUsersCarryTheirRequestsAndTheirProblems(): void
    {
        $other = self::user('ho', Aggregator::OTHER, 40, 500.0, 1, 2);
        $rows = self::build([self::user('h1', 'alice', 20), self::user('h2', 'bob', 10)], other: $other, keyCount: 5)->tables[0]->rows;

        static::assertSame(['20', '10', '40'], array_map(static fn(Row $row): string => $row->cells['requests']->text, $rows));
        static::assertSame([['2 × 5xx', 'bad'], ['1 slow', 'warn']], array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $rows[2]->cells['problems']->tags));
    }

    public function testOtherUsersComeLastAndTheRestIsCounted(): void
    {
        $other = self::user('ho', Aggregator::OTHER, 50, 500.0);
        $table = self::build([self::user('h1', 'alice'), self::user('h2', 'bob')], other: $other, keyCount: 130)->tables[0];

        static::assertSame(['h1', 'h2', 'ho'], array_map(static fn(Row $row): string => $row->key, $table->rows));
        $last = $table->rows[2];
        static::assertTrue($last->muted);
        static::assertSame(['Other users', 'text'], [$last->cells['user']->text, $last->cells['user']->kind], 'the other users have no avatar');
        static::assertSame('50', $last->cells['requests']->text);
        static::assertSame(['data-jm-user' => Aggregator::OTHER, 'data-jm-requests' => '50'], $last->attributes);
        static::assertSame(128, $table->remaining);
    }

    public function testTheHeaderShowsTheRequestsWhileNoUserHasAProblem(): void
    {
        $other = self::user('ho', Aggregator::OTHER, 1, 20.0, 9, 9);

        static::assertSame('requests', self::build([self::user('h1', 'alice')], other: $other, sort: 'problems')->sort, 'the other users are not told one by one');
        static::assertNull(self::build([self::user('h1', 'alice', 1, 20.0, 1, 0)], sort: 'problems')->sort);
        static::assertNull(self::build([self::user('h1', 'alice')], sort: 'avg')->sort);
    }

    public function testEachSortOfProblemsListsEveryUserItCountsBeyondTheLimit(): void
    {
        $now = 1700003600;
        $entries = [];
        for ($i = 0; $i < 150; ++$i) {
            $failed = \in_array($i, [10, 20, 30, 145], true);
            $slow = $i === 30 || $i >= 140;
            $entries[] = new Entry(Entry::TYPE_REQUEST, 'GET app_hello', $now - 30.0, $slow ? 2000.0 : 10.0, ['status' => $failed ? 500 : 200], [new Entry(Entry::TYPE_USER, sprintf('u%03d', $i), $now - 30.0, 0.0, ['n' => 1])]);
        }
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new DbalStorage($connection, 604800))->store((new Aggregator(1000))->aggregate($entries), $now);
        $users = static fn(ScreenView $view): array => array_map(static fn(Row $row): string => $row->cells['user']->text, $view->tables[0]->rows);

        $bySlowness = self::screen()->build(new DbalReader($connection), Period::OneHour, $now, 'slow', 'desc');
        $byErrors = self::screen()->build(new DbalReader($connection), Period::OneHour, $now, 'problems', 'desc');

        $slow = ['u140', 'u141', 'u142', 'u143', 'u144', 'u146', 'u147', 'u148', 'u149'];
        static::assertEqualsCanonicalizing(['u030', 'u145'], \array_slice($users($bySlowness), 0, 2), 'those whose requests also failed come first');
        static::assertEqualsCanonicalizing($slow, \array_slice($users($bySlowness), 2, 9));
        static::assertEqualsCanonicalizing(['u030', 'u145'], \array_slice($users($byErrors), 0, 2));
        static::assertEqualsCanonicalizing(['u010', 'u020'], \array_slice($users($byErrors), 2, 2));
        static::assertEqualsCanonicalizing($slow, \array_slice($users($byErrors), 4, 9), 'a user who only made slow requests is listed too');
        foreach ([$bySlowness, $byErrors] as $view) {
            static::assertCount(50, $view->tables[0]->rows);
            static::assertSame(100, $view->tables[0]->remaining);
            static::assertSame(['150', '150', '4', '11'], array_map(static fn(Tile $tile): string => $tile->value, $view->tiles));
        }
    }

    public function testTheTiles(): void
    {
        $view = self::build(
            [self::user('h1', 'alice', 12, 3000.0, 2, 1), self::user('h2', 'bob', 3, 30.0)],
            keyCount: 140,
            period: Period::OneDay,
            totals: self::totals(250, 9000.0, 4, 2),
            all: 1000,
        );

        static::assertSame(
            [['Users', '140', null, null], ['Requests', '250', null, null], ['Server errors', '2', 'Critical', 'bad'], ['Slow requests', '4', 'Warning', 'warn']],
            array_map(static fn(Tile $tile): array => [$tile->label, $tile->value, $tile->tag?->text, $tile->tag?->tone], $view->tiles),
        );
        static::assertSame(
            ['Signed-in users who made at least one request.', 'Requests of signed-in users. 25 % of all the requests.', 'Responses with a 5xx status sent to a signed-in user.', 'Requests of a signed-in user that took 1.0 s or more.'],
            array_map(static fn(Tile $tile): string => $tile->definition, $view->tiles),
        );
        static::assertSame([null, null, 'problems', 'slow'], array_map(static fn(Tile $tile): ?string => $tile->sort, $view->tiles));
        static::assertSame([null, null, null, null], array_map(static fn(Tile $tile): ?string => $tile->table, $view->tiles));
        static::assertSame([null, null, null, null], array_map(static fn(Tile $tile): ?Series => $tile->series, $view->tiles));
        self::assertOnlyTilesAndTable($view);
    }

    public function testTheTilesCountTheOtherLine(): void
    {
        $view = self::build([self::user('h1', 'alice', 2, 20.0, 1)], other: self::user('ho', Aggregator::OTHER, 5, 50.0, 2, 3));

        static::assertSame(['2+', '7', '3', '3'], array_map(static fn(Tile $tile): string => $tile->value, $view->tiles));
        static::assertSame('1+', self::build([], other: self::user('ho', Aggregator::OTHER))->tiles[0]->value);
        static::assertSame('1,201+', self::build([self::user('h1', 'alice')], other: self::user('ho', Aggregator::OTHER), keyCount: 1200)->tiles[0]->value);
        static::assertSame('2', self::build([self::user('h1', 'alice'), self::user('h2', 'bob')])->tiles[0]->value);
    }

    public function testTilesWithoutProblemCarryNeitherTagNorSort(): void
    {
        $view = self::build([self::user('h1', 'alice')], threshold: 750);

        static::assertSame(['1', '1', '0', '0'], array_map(static fn(Tile $tile): string => $tile->value, $view->tiles));
        static::assertSame([null, null, null, null], array_map(static fn(Tile $tile): ?Tag => $tile->tag, $view->tiles));
        static::assertSame([null, null, null, null], array_map(static fn(Tile $tile): ?string => $tile->sort, $view->tiles));
        static::assertSame([false, false, true, true], array_map(static fn(Tile $tile): bool => $tile->isMuted(), $view->tiles));
        static::assertSame('Requests of a signed-in user that took 750 ms or more.', $view->tiles[3]->definition);
    }

    public function testTheWordOfATileIsTheSeverityOfItsCheck(): void
    {
        $checks = new ApplicationChecks([new OtherSeverityCheck(new ServerErrorsCheck(), Severity::Warning), new OtherSeverityCheck(new SlowRequestsCheck(), Severity::Critical)]);
        $view = (new UsersScreen(true, $checks, 1000))->build(self::reader([self::user('h1', 'alice', 3, 20.0, 1, 1)]), Period::OneHour, self::NOW, 'requests', 'desc');

        static::assertSame([['Warning', 'warn'], ['Critical', 'bad']], array_map(static fn(Tile $tile): array => [$tile->tag?->text, $tile->tag?->tone], \array_slice($view->tiles, 2)));

        $unchecked = (new UsersScreen(true, new ApplicationChecks([]), 1000))->build(self::reader([self::user('h1', 'alice', 3, 20.0, 1, 1)]), Period::OneHour, self::NOW, 'requests', 'desc');

        static::assertSame([null, null], array_map(static fn(Tile $tile): ?Tag => $tile->tag, \array_slice($unchecked->tiles, 2)));
        static::assertSame([null, null], array_map(static fn(Tile $tile): ?string => $tile->sort, \array_slice($unchecked->tiles, 2)));
    }

    /**
     * @return iterable<string, array{?int, string}>
     */
    public static function shares(): iterable
    {
        yield 'every request was signed in' => [15, 'Requests of signed-in users. 100 % of all the requests.'];
        yield 'many visitor requests' => [1215, 'Requests of signed-in users. 1.2 % of all the requests.'];
        yield 'total unknown' => [null, 'Requests of signed-in users.'];
        yield 'total below the signed-in requests' => [10, 'Requests of signed-in users.'];
    }

    #[DataProvider('shares')]
    public function testTheRequestsTileSaysTheShareOfTheSignedInRequestsWhenTheTotalIsKnown(?int $all, string $definition): void
    {
        static::assertSame($definition, self::build([self::user('h1', 'alice', 12), self::user('h2', 'bob', 3)], all: $all)->tiles[1]->definition);
    }

    public function testWithoutAnyRequestCountedTheRequestsTileGivesNoShare(): void
    {
        $view = self::build([self::user('h1', 'alice', 0, 0.0)], all: 0);

        static::assertSame(['1', '0'], [$view->tiles[0]->value, $view->tiles[1]->value]);
        static::assertSame('Requests of signed-in users.', $view->tiles[1]->definition);
    }

    public function testTheReadsAreTheSameWhetherOrNotAUserMetAProblem(): void
    {
        $raised = [self::SERVER_ERRORS => new MetricValue(3, 0.0, 0.0), Metric::REQUEST_SLOW => new MetricValue(2, 0.0, 0.0)];

        foreach ([
            'nothing raised' => [self::user('h1', 'alice', 3, 20.0, 1, 1), []],
            'raised, no user met it' => [self::user('h1', 'alice', 3), $raised],
            'raised, a user met both' => [self::user('h1', 'alice', 3, 20.0, 1, 1), $raised],
        ] as $case => [$user, $totals]) {
            $reader = self::reader([$user], raised: $totals, all: 20);
            $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'requests', 'desc');

            static::assertSame([Family::User], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries), $case);
            static::assertCount(1, $reader->totalRequests, $case);
            static::assertCount(1, $reader->keyTimelineRequests, $case);
            static::assertCount(1, $reader->keyCountRequests, $case);
            static::assertContains(Metric::REQUEST_DURATION, $reader->totalRequests[0][2], $case);
            static::assertSame('Requests of signed-in users. 15 % of all the requests.', $view->tiles[1]->definition, $case);
            self::assertOnlyTilesAndTable($view);
        }
    }

    public function testAnEmptyScreenReadsNoCheckAndShowsItsTilesAtZero(): void
    {
        $reader = self::reader([], raised: [self::SERVER_ERRORS => new MetricValue(3, 0.0, 0.0)], all: 40);
        $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'requests', 'desc');

        static::assertTrue($view->isEmpty());
        static::assertCount(1, $reader->queries);
        static::assertSame([], $reader->totalRequests);
        static::assertSame([[], []], [$reader->keyTimelineRequests, $reader->keyCountRequests]);
        static::assertNull($view->raised);
        static::assertSame([], $view->detail);
        static::assertSame([], $view->tables[0]->rows);
        static::assertSame(['users', false], [$view->tables[0]->id, $view->tables[0]->wide]);
        static::assertSame(['user', 'requests', 'avg', 'problems'], array_map(static fn(Column $column): string => $column->id, $view->tables[0]->columns));
        static::assertSame(
            [['Users', '0', null, null], ['Requests', '0', null, null], ['Server errors', '0', null, null], ['Slow requests', '0', null, null]],
            array_map(static fn(Tile $tile): array => [$tile->label, $tile->value, $tile->tag, $tile->sort], $view->tiles),
        );
        static::assertSame('Requests of signed-in users.', $view->tiles[1]->definition);
        static::assertSame([true, true, true, true], array_map(static fn(Tile $tile): bool => $tile->isMuted(), $view->tiles));
        self::assertOnlyTilesAndTable($view);
        static::assertFalse(self::build([], other: self::user('ho', Aggregator::OTHER))->isEmpty());
    }

    public function testTheViewCarriesTheRaisedChecks(): void
    {
        $view = self::build([self::user('h1', 'alice', 3, 20.0, 0, 1)], raised: [self::SERVER_ERRORS => new MetricValue(3, 0.0, 0.0)]);

        static::assertNotNull($view->raised);
        static::assertTrue($view->raised->has('requests.server_errors'));
    }

    private static function presence(ScreenView $view): DetailCard
    {
        $card = $view->detail[0] ?? null;
        static::assertInstanceOf(DetailCard::class, $card);

        return $card;
    }

    private static function assertOnlyTilesAndTable(ScreenView $view): void
    {
        static::assertCount(1, $view->tables);
    }

    /**
     * @param list<ReportRow>                 $rows
     * @param array<string, MetricValue>|null $totals null for the totals of the rows
     * @param array<string, MetricValue>      $raised metric type => total, for the checks
     */
    private static function build(
        array $rows,
        ?ReportRow $other = null,
        ?int $keyCount = null,
        Period $period = Period::OneHour,
        ?array $totals = null,
        string $sort = 'requests',
        string $direction = 'desc',
        ?int $all = null,
        array $raised = [],
        int $threshold = 1000,
    ): ScreenView {
        return self::screen($threshold)->build(self::reader($rows, $other, $keyCount, $totals, $raised, $all), $period, self::NOW, $sort, $direction);
    }

    /**
     * @param list<ReportRow>                 $rows
     * @param array<string, MetricValue>|null $totals null for the totals of the rows
     * @param array<string, MetricValue>      $raised metric type => total, for the checks
     */
    private static function reader(
        array $rows,
        ?ReportRow $other = null,
        ?int $keyCount = null,
        ?array $totals = null,
        array $raised = [],
        ?int $all = null,
    ): FixedReader {
        $shown = [...$rows, ...($other === null ? [] : [$other])];
        $totals ??= self::totals(
            array_sum(array_map(static fn(ReportRow $row): int => $row->count(Metric::USER_DURATION), $shown)),
            array_sum(array_map(static fn(ReportRow $row): float => $row->sum(Metric::USER_DURATION), $shown)),
            array_sum(array_map(static fn(ReportRow $row): int => $row->count(Metric::USER_SLOW), $shown)),
            array_sum(array_map(static fn(ReportRow $row): int => $row->count(Metric::USER_ERROR), $shown)),
        );
        $users = new Report($rows, $other, $keyCount ?? \count($rows), null, $shown === [] ? [] : $totals);

        return new FixedReader($users, totals: $raised + ($all === null ? [] : [Metric::REQUEST_DURATION => new MetricValue($all, 0.0, 0.0)]));
    }

    /** @return array<string, MetricValue> */
    private static function totals(int $requests, float $totalMs, int $slow, int $errors): array
    {
        return [
            Metric::USER_DURATION => new MetricValue($requests, $totalMs, 0.0),
            Metric::USER_SLOW => new MetricValue($slow, 0.0, 0.0),
            Metric::USER_ERROR => new MetricValue($errors, 0.0, 0.0),
        ];
    }

    private static function screen(int $threshold = 1000): UsersScreen
    {
        return new UsersScreen(true, self::checks(), $threshold);
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck(), new SlowQueriesCheck(), new RepeatedQueriesCheck(), new FailedMessagesCheck()]);
    }

    private static function user(string $hash, string $identifier, int $requests = 1, float $totalMs = 20.0, int $slow = 0, int $errors = 0): ReportRow
    {
        $metrics = [Metric::USER_DURATION => new MetricValue($requests, $totalMs, $totalMs)];
        if ($slow > 0) {
            $metrics[Metric::USER_SLOW] = new MetricValue($slow, 0.0, 0.0);
        }
        if ($errors > 0) {
            $metrics[Metric::USER_ERROR] = new MetricValue($errors, 0.0, 0.0);
        }

        return new ReportRow($hash, $identifier, $identifier, $metrics);
    }
}
