<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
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
use Jmonitor\JmonitorBundle\Dashboard\Screen\ExceptionsScreen;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\TestCase;

final class ExceptionsScreenTest extends TestCase
{
    private const NOW = 1800000000;

    /** @var array<string, string> check id => the metric that raises it */
    private const RAISING = [
        'requests.server_errors' => Metric::REQUEST_STATUS_PREFIX . '5xx',
        'messages.failed' => Metric::MESSAGE_FAILED,
        'tasks.failed' => Metric::TASK_FAILED,
        'commands.failed' => Metric::COMMAND_FAILED,
    ];

    public function testTheScreenDeclaresItself(): void
    {
        $screen = self::screen();

        static::assertSame('exceptions', $screen->id());
        static::assertSame('Exceptions', $screen->label());
        static::assertSame('Errors per exception class', $screen->heading());
        static::assertTrue($screen->isAvailable());
        static::assertSame(['count' => 'desc', 'last' => 'desc', 'class' => 'asc'], $screen->sorts());
        static::assertSame(
            ['title' => 'No exceptions recorded', 'text' => 'An exception behind a 5xx response, a failed command or a failed message shows up here within a few seconds.'],
            $screen->emptyState(),
        );
    }

    public function testTheScreenIsUnavailableWithoutTheCapture(): void
    {
        static::assertFalse((new ExceptionsScreen(false, self::checks()))->isAvailable());
    }

    public function testTheScreenReadsBothFamiliesThenItsChecks(): void
    {
        foreach (array_keys(self::screen()->sorts()) as $sort) {
            $reader = self::reader([self::exception('h1', \RuntimeException::class)]);
            self::screen()->build($reader, Period::SixHours, self::NOW, $sort, 'desc');

            static::assertSame([Family::Exception, Family::ExceptionWhere], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries), $sort);
            static::assertSame([Period::SixHours, Period::SixHours], array_map(static fn(ReportQuery $query): Period => $query->period, $reader->queries));
            static::assertSame([self::NOW, self::NOW], array_map(static fn(ReportQuery $query): int => $query->now, $reader->queries));
            static::assertSame([Metric::EXCEPTION_COUNT, null], array_map(static fn(ReportQuery $query): ?string => $query->seriesMetric, $reader->queries));
            static::assertSame([[Period::SixHours, self::NOW]], array_map(static fn(array $request): array => [$request[0], $request[1]], $reader->totalRequests));
            static::assertSame([], $reader->labelRequests);
        }
    }

    public function testAnEmptyScreenReadsNoCheckAndShowsItsTilesAtZero(): void
    {
        $reader = self::reader([], series: [0, 0, 0], totals: self::raising(...array_keys(self::RAISING)));
        $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'count', 'desc');

        static::assertTrue($view->isEmpty());
        static::assertSame([], $reader->totalRequests);
        static::assertSame([Family::Exception], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries));
        static::assertNull($view->raised);
        static::assertSame('exceptions', $view->tables[0]->id);
        static::assertSame([], $view->tables[0]->rows);
        static::assertSame([['Exceptions', '0', null, [], true], ['Classes', '0', null, [], false], ['Last one', '—', null, [], false]], self::tiles($view));
        static::assertTrue($view->tiles[0]->isMuted());
        static::assertTrue($view->tiles[2]->isMuted());
        self::assertOnlyTilesAndTable($view);
    }

    public function testTheTable(): void
    {
        $table = self::build([self::exception('h1', \RuntimeException::class, 3, self::NOW - 42)])->tables[0];
        $row = $table->rows[0];

        static::assertSame('exceptions', $table->id);
        static::assertSame('Exceptions by class', $table->title);
        static::assertFalse($table->titled);
        static::assertSame(
            [['exception', 'Exception', false, 'class'], ['count', 'Count', true, 'count'], ['last', 'Last seen', true, 'last']],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort], $table->columns),
        );
        static::assertSame(['class', 'classes'], [$table->nounFor(1), $table->nounFor(3)]);
        static::assertNull($table->note);
        static::assertNull($table->footnote);
        static::assertFalse($table->partsLegend);

        static::assertSame('h1', $row->key);
        static::assertFalse($row->muted);
        static::assertFalse($row->nested);
        static::assertSame(['data-jm-exception' => \RuntimeException::class, 'data-jm-count' => '3'], $row->attributes);
        static::assertSame(
            ['exception' => \RuntimeException::class, 'count' => '3', 'last' => '42 s ago'],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame('code', $row->cells['exception']->kind);
    }

    public function testTheSortsOrderTheClassesAndThePlacesFollowTheirClass(): void
    {
        $rows = [
            self::exception('h1', 'RuntimeException', 5, self::NOW - 100),
            self::exception('h2', 'LogicException', 2, self::NOW - 10),
            self::exception('h3', 'App\FooException', 5, self::NOW - 3000),
        ];
        $where = [
            self::where('w1', 'GET app_a', 'RuntimeException', 5),
            self::where('w2', 'GET app_b', 'LogicException', 2),
            self::where('w3', 'GET app_c', 'App\FooException', 5),
        ];

        $expected = [
            'count desc' => ['App\FooException', 'RuntimeException', 'LogicException'],
            'count asc' => ['LogicException', 'App\FooException', 'RuntimeException'],
            'last desc' => ['LogicException', 'RuntimeException', 'App\FooException'],
            'last asc' => ['App\FooException', 'RuntimeException', 'LogicException'],
            'class asc' => ['App\FooException', 'LogicException', 'RuntimeException'],
            'class desc' => ['RuntimeException', 'LogicException', 'App\FooException'],
        ];

        foreach ($expected as $order => $classes) {
            [$sort, $direction] = explode(' ', $order);
            $view = self::screen()->build(self::reader($rows, where: $where), Period::OneHour, self::NOW, $sort, $direction);
            $tableRows = $view->tables[0]->rows;

            static::assertSame($classes, array_map(static fn(Row $row): string => $row->attributes['data-jm-exception'], array_values(array_filter($tableRows, static fn(Row $row): bool => !$row->nested))), $order);
            static::assertSame(
                array_merge(...array_map(static fn(string $class): array => [$class, $class], $classes)),
                array_map(static fn(Row $row): string => $row->attributes['data-jm-exception'], $tableRows),
                $order,
            );
            static::assertSame([false, true, false, true, false, true], array_map(static fn(Row $row): bool => $row->nested, $tableRows), $order);
        }
    }

    public function testOtherExceptionsComeLastAndTheRestIsCounted(): void
    {
        $rows = [];
        for ($i = 1; $i <= 102; ++$i) {
            $rows[] = self::exception('h' . $i, sprintf('App\E%03dException', $i), $i, self::NOW - 60);
        }
        $other = self::exception('ho', Aggregator::OTHER, 7, self::NOW - 600);

        $table = self::build($rows, other: $other)->tables[0];

        static::assertCount(101, $table->rows);
        static::assertSame('App\E102Exception', $table->rows[0]->cells['exception']->text);
        static::assertSame('App\E003Exception', $table->rows[99]->cells['exception']->text);
        $last = $table->rows[100];
        static::assertTrue($last->muted);
        static::assertFalse($last->nested);
        static::assertSame('ho', $last->key);
        static::assertSame(['data-jm-exception' => Aggregator::OTHER, 'data-jm-count' => '7'], $last->attributes);
        static::assertSame(['exception' => 'Other exceptions', 'count' => '7', 'last' => '10 min ago'], array_map(static fn(Cell $cell): string => $cell->text, $last->cells));
        static::assertSame('text', $last->cells['exception']->kind);
        static::assertSame(2, $table->remaining);
    }

    public function testThePlacesOfAClassAreNestedUnderItTheMostCountedFirst(): void
    {
        $view = self::build([self::exception('h1', \RuntimeException::class, 7, self::NOW - 5)], where: [
            self::where('w1', 'GET app_boom', \RuntimeException::class, 1, self::NOW - 3600),
            self::where('w2', 'POST app_save', \RuntimeException::class, 3, self::NOW - 5),
            self::where('w3', 'GET app_list', \RuntimeException::class, 3, self::NOW - 60),
        ]);

        static::assertCount(1, $view->tables);
        $rows = $view->tables[0]->rows;
        static::assertSame(['h1', 'w3', 'w2', 'w1'], array_map(static fn(Row $row): string => $row->key, $rows));

        $row = $rows[3];
        static::assertTrue($row->nested);
        static::assertFalse($row->muted);
        static::assertSame(['data-jm-exception' => \RuntimeException::class, 'data-jm-place' => 'request GET app_boom', 'data-jm-count' => '1'], $row->attributes);
        static::assertSame(
            ['exception' => 'app_boom', 'count' => '1', 'last' => '1 h ago'],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame(['exception', 'count', 'last'], array_keys($row->cells));
        static::assertSame('route', $row->cells['exception']->kind);
        static::assertSame(['method' => 'GET'], $row->cells['exception']->data);
    }

    public function testAPlaceMayBeARequestACommandAMessageOrATask(): void
    {
        $task = (new TaskKey('default', '28af6db0', 'app:cleanup', 'every 1 hour'))->toString();
        $rows = self::build([self::exception('h1', \RuntimeException::class, 10)], where: [
            self::where('w1', 'app:work', \RuntimeException::class, 4, unitType: Entry::TYPE_COMMAND),
            self::where('w2', 'App\Message\SendInvoice', \RuntimeException::class, 3, unitType: Entry::TYPE_MESSAGE),
            self::where('w3', $task, \RuntimeException::class, 2, unitType: Entry::TYPE_TASK),
            self::where('w4', 'GET app_boom', \RuntimeException::class, 1),
        ])->tables[0]->rows;
        $place = static fn(Row $row): array => [$row->cells['exception']->text, $row->cells['exception']->kind, $row->cells['exception']->data, $row->attributes['data-jm-place']];

        static::assertSame(['h1', 'w1', 'w2', 'w3', 'w4'], array_map(static fn(Row $row): string => $row->key, $rows));
        static::assertSame(['app:work', 'route', ['method' => 'CLI'], 'command app:work'], $place($rows[1]));
        static::assertSame(['App\Message\SendInvoice', 'route', ['method' => 'MSG'], 'message App\Message\SendInvoice'], $place($rows[2]));
        static::assertSame(['app:cleanup', 'route', ['method' => 'TASK'], 'task app:cleanup'], $place($rows[3]));
        static::assertSame(['app_boom', 'route', ['method' => 'GET'], 'request GET app_boom'], $place($rows[4]));
    }

    public function testOnlyThePlacesOfTheListedClassesAreShown(): void
    {
        $rows = [];
        for ($i = 1; $i <= 101; ++$i) {
            $rows[] = self::exception('h' . $i, sprintf('App\E%03dException', $i), $i + 1);
        }
        $other = self::exception('ho', Aggregator::OTHER, 1);
        $where = [
            self::where('w1', 'GET app_listed', 'App\E101Exception', 2),
            self::where('w2', 'GET app_unlisted', 'App\E001Exception', 2),
            self::where('w3', 'GET app_unknown', 'App\NeverReadException', 2),
            self::where('w4', 'GET app_other', Aggregator::OTHER, 2),
            new ReportRow('w5', 'malformed', 'malformed', [Metric::EXCEPTION_WHERE_COUNT => new MetricValue(9, 0.0, self::NOW)]),
        ];
        $whereOther = new ReportRow('wo', Aggregator::OTHER, null, [Metric::EXCEPTION_WHERE_COUNT => new MetricValue(4, 0.0, self::NOW)]);

        $table = self::build($rows, other: $other, where: $where, whereOther: $whereOther)->tables[0];
        $nested = array_values(array_filter($table->rows, static fn(Row $row): bool => $row->nested));

        static::assertSame(['w1'], array_map(static fn(Row $row): string => $row->key, $nested));
        static::assertSame('h101', $table->rows[0]->key);
        static::assertSame('w1', $table->rows[1]->key);
        static::assertSame('h100', $table->rows[2]->key);
        static::assertSame('ho', $table->rows[\count($table->rows) - 1]->key);
        static::assertCount(102, $table->rows);
        static::assertSame(1, $table->remaining);
    }

    public function testAClassWithoutPlaceStandsAlone(): void
    {
        $rows = self::build([
            self::exception('h1', \RuntimeException::class, 2),
            self::exception('h2', \LogicException::class, 1),
        ], where: [self::where('w1', 'GET app_boom', \LogicException::class)])->tables[0]->rows;

        static::assertSame(['h1', 'h2', 'w1'], array_map(static fn(Row $row): string => $row->key, $rows));
        static::assertSame([false, false, true], array_map(static fn(Row $row): bool => $row->nested, $rows));
    }

    public function testTheTiles(): void
    {
        $other = self::exception('ho', Aggregator::OTHER, 4, self::NOW - 7200);
        $view = self::build([
            self::exception('h1', \RuntimeException::class, 3, self::NOW - 300),
            self::exception('h2', \LogicException::class, 2, self::NOW - 90),
        ], other: $other, series: [1, 0, 8], where: [
            self::where('w1', 'GET app_boom', \RuntimeException::class),
            self::where('w2', 'GET app_save', \LogicException::class),
        ], whereKeyCount: 130, period: Period::OneDay);

        static::assertSame([['Exceptions', '9', null, [1, 0, 8], true], ['Classes', '3+', null, [], false], ['Last one', '1 min ago', null, [], false]], self::tiles($view));
        static::assertSame(
            ['Errors your code did not recover from. The trace is in your logs.', 'Distinct kinds of error.', 'When the most recent one was thrown.'],
            array_map(static fn(Tile $tile): string => $tile->definition, $view->tiles),
        );
        static::assertSame([[null, null], [null, null], [null, null]], array_map(static fn(Tile $tile): array => [$tile->sort, $tile->table], $view->tiles));
        static::assertSame([false, false, false], array_map(static fn(Tile $tile): bool => $tile->isMuted(), $view->tiles));
        self::assertOnlyTilesAndTable($view);
    }

    public function testTheExceptionsTileCountsTheOtherLineAndDrawsTheSeries(): void
    {
        $view = self::build([self::exception('h1', \RuntimeException::class, 2)], other: self::exception('ho', Aggregator::OTHER, 1200), series: [0, 2, 1200]);

        static::assertSame('1,202', $view->tiles[0]->value);
        static::assertSame([0, 2, 1200], $view->tiles[0]->series);
        static::assertSame('1,200', self::build([], other: self::exception('ho', Aggregator::OTHER, 1200))->tiles[0]->value);
    }

    public function testTheLastOneMayBeAnOtherException(): void
    {
        $view = self::build([self::exception('h1', \RuntimeException::class, 1, self::NOW - 600)], other: self::exception('ho', Aggregator::OTHER, 1, self::NOW - 120));

        static::assertSame('2 min ago', $view->tiles[2]->value);
    }

    public function testTheClassesTileCountsTheClassesBehindTheOtherLine(): void
    {
        static::assertSame('2', self::build([self::exception('h1', 'A'), self::exception('h2', 'B')])->tiles[1]->value);
        static::assertSame('3+', self::build([self::exception('h1', 'A'), self::exception('h2', 'B')], other: self::exception('ho', Aggregator::OTHER))->tiles[1]->value);
        static::assertSame('1+', self::build([], other: self::exception('ho', Aggregator::OTHER, 2))->tiles[1]->value);
    }

    public function testNoCheckShowsAndNoCulpritIsReadEvenWhenEveryCheckIsRaised(): void
    {
        $reader = self::reader([self::exception('h1', \RuntimeException::class, 4)], where: [
            self::where('w1', 'app:work', \RuntimeException::class, 1, unitType: Entry::TYPE_COMMAND),
            self::where('w2', 'App\Message\Send', \RuntimeException::class, 1, unitType: Entry::TYPE_MESSAGE),
            self::where('w3', 'GET app_boom', \RuntimeException::class, 2),
        ], totals: self::raising(...array_keys(self::RAISING)));
        $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'count', 'desc');

        static::assertSame([Family::Exception, Family::ExceptionWhere], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries));
        static::assertCount(1, $reader->totalRequests);
        static::assertSame([null, null, null], array_map(static fn(Tile $tile): ?Tag => $tile->tag, $view->tiles));
        self::assertOnlyTilesAndTable($view);
    }

    public function testTheViewCarriesTheRaisedChecks(): void
    {
        $view = self::screen()->build(self::reader([self::exception('h1', 'A')], totals: self::raising('tasks.failed')), Period::OneHour, self::NOW, 'count', 'desc');

        static::assertNotNull($view->raised);
        static::assertTrue($view->raised->has('tasks.failed'));
        static::assertNull($view->raised->badge('exceptions'));
    }

    public function testAScreenWithOnlyTheOtherLineIsNotEmptyAndReadsNoPlace(): void
    {
        $reader = self::reader([], other: self::exception('ho', Aggregator::OTHER, 3), where: [self::where('w1', 'GET app_boom', Aggregator::OTHER, 3)]);
        $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'count', 'desc');

        static::assertFalse($view->isEmpty());
        static::assertSame([Family::Exception], array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries));
        static::assertSame([['ho', false]], array_map(static fn(Row $row): array => [$row->key, $row->nested], $view->tables[0]->rows));
        static::assertSame(['3', '1+'], [$view->tiles[0]->value, $view->tiles[1]->value]);
        static::assertTrue(self::build([])->isEmpty());
    }

    /** @return list<array{string, string, ?string, list<int>, bool}> label, value, tone of its tag, series, whether it names the page */
    private static function tiles(ScreenView $view): array
    {
        return array_map(static fn(Tile $tile): array => [$tile->label, $tile->value, $tile->tag?->tone, $tile->series, $tile->namesPage], $view->tiles);
    }

    private static function assertOnlyTilesAndTable(ScreenView $view): void
    {
        static::assertSame([], $view->cards);
        static::assertNull($view->lead);
        static::assertNull($view->checks);
        static::assertNull($view->guide);
        static::assertNull($view->brief);
        static::assertCount(1, $view->tables);
    }

    /**
     * @param list<ReportRow> $rows
     * @param list<int>       $series
     * @param list<ReportRow> $where
     */
    private static function build(
        array $rows,
        ?ReportRow $other = null,
        array $series = [],
        array $where = [],
        ?ReportRow $whereOther = null,
        ?int $whereKeyCount = null,
        Period $period = Period::OneHour,
    ): ScreenView {
        return self::screen()->build(self::reader($rows, $other, $series, $where, $whereOther, $whereKeyCount), $period, self::NOW, 'count', 'desc');
    }

    /**
     * @param list<ReportRow>            $rows
     * @param list<int>                  $series
     * @param list<ReportRow>            $where
     * @param array<string, MetricValue> $totals metric type => total, for the checks
     */
    private static function reader(
        array $rows,
        ?ReportRow $other = null,
        array $series = [],
        array $where = [],
        ?ReportRow $whereOther = null,
        ?int $whereKeyCount = null,
        array $totals = [],
    ): FixedReader {
        $all = [...$rows, ...($other === null ? [] : [$other])];
        $total = new MetricValue(
            array_sum(array_map(static fn(ReportRow $row): int => $row->count(Metric::EXCEPTION_COUNT), $all)),
            0.0,
            (float) max([0, ...array_map(static fn(ReportRow $row): float => $row->max(Metric::EXCEPTION_COUNT), $all)]),
        );
        $exceptions = new Report($rows, $other, \count($rows), $series, $all === [] ? [] : [Metric::EXCEPTION_COUNT => $total]);
        $places = new Report($where, $whereOther, $whereKeyCount ?? \count($where));

        return new FixedReader(static fn(ReportQuery $query): Report => match ($query->family) {
            Family::Exception => $exceptions,
            Family::ExceptionWhere => $places,
            default => new Report(),
        }, totals: $totals);
    }

    /** @return array<string, MetricValue> */
    private static function raising(string ...$checks): array
    {
        $totals = [];
        foreach ($checks as $check) {
            $totals[self::RAISING[$check]] = new MetricValue(2, 0.0, 0.0);
        }

        return $totals;
    }

    private static function screen(): ExceptionsScreen
    {
        return new ExceptionsScreen(true, self::checks());
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([
            new ServerErrorsCheck(),
            new SlowRequestsCheck(1000),
            new SlowQueriesCheck(100),
            new RepeatedQueriesCheck(10),
            new HttpFailuresCheck(),
            new HttpErrorsCheck(),
            new CacheHitRateCheck(),
            new FailedMessagesCheck(),
            new FailedTasksCheck(),
            new FailedCommandsCheck(),
        ]);
    }

    private static function exception(string $hash, string $class, int $count = 1, int $last = self::NOW): ReportRow
    {
        return new ReportRow($hash, $class, $class, [Metric::EXCEPTION_COUNT => new MetricValue($count, 0.0, (float) $last)]);
    }

    private static function where(string $hash, string $entryPoint, string $class, int $count = 1, int $last = self::NOW, string $unitType = Entry::TYPE_REQUEST): ReportRow
    {
        $key = $unitType . Entry::KEY_SEPARATOR . $entryPoint . Entry::KEY_SEPARATOR . $class;

        return new ReportRow($hash, $key, $key, [Metric::EXCEPTION_WHERE_COUNT => new MetricValue($count, 0.0, (float) $last)]);
    }
}
