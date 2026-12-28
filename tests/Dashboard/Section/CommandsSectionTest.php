<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedCommandsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Section\CommandsSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\LastRuns;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandsSectionTest extends TestCase
{
    private const NOW = 1800000000;

    public function testTheSectionDeclaresItself(): void
    {
        $screen = self::section();

        static::assertSame('commands', $screen->id());
        static::assertSame('Commands', $screen->title());
        static::assertTrue($screen->isAvailable());
        static::assertSame(
            ['last' => 'desc', 'command' => 'asc', 'runs' => 'desc', 'avg' => 'desc', 'max' => 'desc', 'problems' => 'desc'],
            $screen->sorts(),
        );
    }

    public function testTheScreenFollowsItsAvailability(): void
    {
        static::assertFalse((new CommandsSection(false, self::checks()))->isAvailable());
        static::assertTrue((new CommandsSection(true, self::checks()))->isAvailable());
    }

    public function testTheScreenReadsTheCommandFamilyOfThePeriodThenWhenEachLastRanOverAllThatIsKept(): void
    {
        foreach (array_keys(self::section()->sorts()) as $sort) {
            $reader = new FixedReader();
            self::section()->build($reader, Period::SixHours, self::NOW, $sort, 'asc', self::raised());

            static::assertCount(2, $reader->queries, $sort);
            [$query, $last] = $reader->queries;
            static::assertSame([Family::Command, Period::SixHours, self::NOW, null], [$query->family, $query->period, $query->now, $query->seriesMetric]);
            static::assertSame([Family::Command, Period::SevenDays, self::NOW, null, [Metric::COMMAND_LAST_RUN]], [$last->family, $last->period, $last->now, $last->seriesMetric, $last->metrics]);
            static::assertSame([], $reader->labelRequests);
            static::assertSame([], $reader->totalRequests);
        }
    }

    public function testTheCellsOfACommand(): void
    {
        $table = $this->table($this->build([self::command('h1', 'app:work', 4, 10000.0, 4000.0, failed: 1, memory: 2097152, lastRun: self::NOW - 90, sqlRuns: 2, sqlTime: 60.0, sqlCount: 3.0, httpRuns: 1, httpTime: 2000.0)]));
        $row = $table->rows[0];

        static::assertSame('commands', $table->id);
        static::assertSame('Commands', $table->title);
        static::assertSame('command', $table->noun);
        static::assertFalse($table->titled);
        static::assertSame(
            [
                ['command', 'Command', false, 'command', null, false],
                ['track', 'Activity', false, null, null, false],
                ['runs', 'Runs', true, 'runs', null, false],
                ['avg', 'Avg', true, 'avg', null, false],
                ['max', 'Max', true, 'max', 'The longest run.', false],
                ['last', 'Last run', true, 'last', null, false],
                ['split', 'Where the average goes', false, null, null, true],
                ['problems', 'Problems', false, 'problems', null, false],
            ],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort, $column->definition, $column->legend], $table->columns),
        );
        static::assertSame('h1', $row->key);
        static::assertFalse($row->muted);
        static::assertSame(['data-jm-command' => 'app:work', 'data-jm-runs' => '4'], $row->attributes);
        static::assertSame(
            ['command' => 'app:work', 'track' => 'Ran in 0 of 60 intervals', 'runs' => '4', 'avg' => '2.5 s', 'max' => '4.0 s', 'last' => '1 min ago', 'split' => 'HTTP 500 ms', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame('code', $row->cells['command']->kind);
        static::assertSame(['split', ['php' => 1985.0, 'sql' => 15.0, 'http' => 500.0]], [$row->cells['split']->kind, $row->cells['split']->parts]);
        static::assertSame('PHP 2.0 s, SQL 15 ms, HTTP out 500 ms', $row->cells['split']->data['spoken']);
        static::assertSame([['1 failed', 'bad']], self::tags($row));
        static::assertSame(['exceptions', null], [$row->cells['problems']->tags[0]->path, $row->cells['problems']->tags[0]->table]);
    }

    public function testTheBarsOfACommandAreItsRunsByDurationAndTheTableCountsThemBesideItsTitle(): void
    {
        $reader = $this->reader([self::command('h1', 'app:work', 3, 900.0, failed: 1), self::command('h2', 'app:idle', 1, 40.0)], self::command('ho', Aggregator::OTHER, 2, 20.0));
        $reader->keyTimelines = [
            Metric::COMMAND_DURATION => [new KeyTimeline('h1', 'app:work', [4 => 2, 50 => 1], 0.0, [4 => 400.0, 50 => 500.0]), new KeyTimeline('ho', Aggregator::OTHER, [12 => 2], 0.0, [12 => 20.0])],
            Metric::COMMAND_FAILED => [new KeyTimeline('h1', 'app:work', [50 => 1], 0.0)],
        ];

        $table = $this->table(self::section()->build($reader, Period::OneHour, self::NOW, 'runs', 'desc', self::raised()));

        static::assertSame([[Period::OneHour, self::NOW, [Metric::COMMAND_DURATION, Metric::COMMAND_FAILED], ['h1', 'h2', 'ho']]], $reader->keyTimelineRequests);
        static::assertSame(
            [[[4 => 200.0, 50 => 500.0], [50 => 'bad'], 'Ran in 2 of 60 intervals'], [[], [], 'Ran in 0 of 60 intervals'], [[12 => 10.0], [], 'Ran in 1 of 60 intervals']],
            array_map(static fn(Row $row): array => [array_filter($row->cells['track']->pulse->values ?? []), $row->cells['track']->pulse?->tones, $row->cells['track']->text], $table->rows),
        );
        static::assertSame(['bar' => 'Run, by duration', 'bad' => 'Failed run'], $table->columns[1]->scale?->keys);
        static::assertSame('6 runs · 1 failed', $table->badge?->text);
        static::assertStringStartsWith('Runs of bin/console.', (string) $table->badge?->hint);
    }

    public function testWithoutTheCheckOfTheFailuresABarMarksNoneAndNoneIsRead(): void
    {
        $reader = $this->reader([self::command('h1', 'app:work', 1, failed: 1)]);
        $reader->keyTimelines = [Metric::COMMAND_DURATION => [new KeyTimeline('h1', 'app:work', [50 => 1], 0.0, [50 => 100.0])], Metric::COMMAND_FAILED => [new KeyTimeline('h1', 'app:work', [50 => 1], 0.0)]];

        $table = $this->table((new CommandsSection(true, new ApplicationChecks([new FailedCommandsCheck()], ['commands.failed'])))->build($reader, Period::OneHour, self::NOW, 'runs', 'desc', self::raised()));

        static::assertSame([Metric::COMMAND_DURATION], $reader->keyTimelineRequests[0][2]);
        static::assertSame([], $table->rows[0]->cells['track']->pulse?->tones);
        static::assertSame(['bar' => 'Run, by duration'], $table->columns[1]->scale?->keys);
        static::assertSame('1 run · 1 failed', $table->badge?->text, 'the count stays');
    }

    /**
     * @return iterable<string, array{ReportRow, string, array{php: float, sql: float, http: float}}>
     */
    public static function splits(): iterable
    {
        yield 'SQL and HTTP longer than the average' => [self::command('h', 'app:a', 2, 100.0, sqlRuns: 2, sqlTime: 80.0, sqlCount: 20.0, httpRuns: 2, httpTime: 60.0), 'SQL 40 ms', ['php' => 0.0, 'sql' => 40.0, 'http' => 30.0]];
        yield 'neither SQL nor an outgoing call' => [self::command('h', 'app:a', 2, 100.0), '', ['php' => 50.0, 'sql' => 0.0, 'http' => 0.0]];
        yield 'an outgoing call only' => [self::command('h', 'app:a', 2, 100.0, httpRuns: 1, httpTime: 30.0), 'HTTP 15 ms', ['php' => 35.0, 'sql' => 0.0, 'http' => 15.0]];
        yield 'SQL as long as the outgoing calls' => [self::command('h', 'app:a', 2, 100.0, sqlRuns: 2, sqlTime: 40.0, sqlCount: 2.0, httpRuns: 2, httpTime: 40.0), 'SQL 20 ms', ['php' => 10.0, 'sql' => 20.0, 'http' => 20.0]];
        yield 'queries that took no time' => [self::command('h', 'app:a', 2, 100.0, sqlRuns: 2, sqlTime: 0.0, sqlCount: 2.0), '', ['php' => 50.0, 'sql' => 0.0, 'http' => 0.0]];
    }

    /**
     * @param array{php: float, sql: float, http: float} $parts
     */
    #[DataProvider('splits')]
    public function testWhereTheAverageRunGoes(ReportRow $command, string $text, array $parts): void
    {
        $split = $this->table($this->build([$command]))->rows[0]->cells['split'];

        static::assertSame(['split', $text, $parts], [$split->kind, $split->text, $split->parts]);
    }

    public function testACommandWithoutFailureHasNoTag(): void
    {
        $row = $this->table($this->build([self::command('h1', 'app:import')]))->rows[0];

        static::assertSame([], self::tags($row));
        static::assertSame('', $row->cells['split']->text);
    }

    public function testTheLastRunComesFirstByDefault(): void
    {
        $view = self::section()->build($this->reader([
            self::command('h1', 'app:old', lastRun: self::NOW - 3600),
            self::command('h2', 'app:recent', lastRun: self::NOW - 10),
            self::command('h3', 'app:middle', lastRun: self::NOW - 600),
        ]), Period::OneHour, self::NOW, (string) array_key_first(self::section()->sorts()), 'desc', self::raised());

        static::assertSame(['app:recent', 'app:middle', 'app:old'], $this->names($view));
    }

    public function testEverySortKey(): void
    {
        $rows = [
            self::command('ha', 'app:a', 10, 1000.0, 300.0, 0, 1024, self::NOW - 50, 10, 100.0, 10.0),
            self::command('hb', 'app:b', 2, 4000.0, 3000.0, 2, 8192, self::NOW - 400),
            self::command('hc', 'app:c', 5, 2500.0, 900.0, 1, 4096, self::NOW - 5, 5, 250.0, 5.0),
        ];
        $descending = [
            'last' => ['app:c', 'app:a', 'app:b'],
            'command' => ['app:c', 'app:b', 'app:a'],
            'runs' => ['app:a', 'app:c', 'app:b'],
            'avg' => ['app:b', 'app:c', 'app:a'],
            'max' => ['app:b', 'app:c', 'app:a'],
            'problems' => ['app:b', 'app:c', 'app:a'],
        ];

        static::assertSame(array_keys(self::section()->sorts()), array_keys($descending));

        foreach ($descending as $sort => $expected) {
            static::assertSame($expected, $this->names($this->build($rows, $sort, 'desc')), $sort . ' desc');
            static::assertSame(array_reverse($expected), $this->names($this->build($rows, $sort, 'asc')), $sort . ' asc');
        }
    }

    public function testARemovedSortFallsBackToTheDefault(): void
    {
        $rows = [
            self::command('ha', 'app:a', failed: 4, lastRun: self::NOW - 600, sqlRuns: 1, sqlTime: 900.0, sqlCount: 90.0),
            self::command('hb', 'app:b', lastRun: self::NOW - 5),
        ];

        foreach (['memory', 'failed', 'sql', 'unknown'] as $sort) {
            static::assertSame(['app:b', 'app:a'], $this->names($this->build($rows, $sort, 'desc')), $sort);
        }
    }

    public function testOtherCommandsComeLastMutedWithTheirCells(): void
    {
        $other = self::command('ho', Aggregator::OTHER, 7, 700.0, 200.0, failed: 3, lastRun: self::NOW, sqlRuns: 7, sqlTime: 35.0, sqlCount: 14.0);

        foreach ([['last', 'desc'], ['last', 'asc'], ['command', 'asc'], ['runs', 'desc'], ['problems', 'desc']] as [$sort, $direction]) {
            $table = $this->table($this->build([self::command('h1', 'app:a'), self::command('h2', 'app:b', failed: 9)], $sort, $direction, $other));
            $last = $table->rows[2];

            static::assertCount(3, $table->rows);
            static::assertTrue($last->muted);
            static::assertSame('ho', $last->key);
            static::assertSame('Other commands', $last->cells['command']->text);
            static::assertSame('text', $last->cells['command']->kind);
            static::assertSame('7', $last->cells['runs']->text);
            static::assertSame('SQL 5 ms', $last->cells['split']->text);
            static::assertSame([['3 failed', 'bad']], self::tags($last));
            static::assertSame(['data-jm-command' => Aggregator::OTHER, 'data-jm-runs' => '7'], $last->attributes);
        }
    }

    public function testTheTableShowsFiftyCommandsAndCountsTheOthers(): void
    {
        $rows = [];
        for ($i = 1; $i <= 55; ++$i) {
            $rows[] = self::command('h' . $i, sprintf('app:%03d', $i), $i);
        }

        $table = $this->table($this->build($rows, 'runs', 'desc'));

        static::assertCount(50, $table->rows);
        static::assertSame(5, $table->remaining);
        static::assertSame('app:055', $table->rows[0]->attributes['data-jm-command']);
        static::assertSame('app:006', $table->rows[49]->attributes['data-jm-command']);
    }

    public function testTheViewIsTilesAndOneTable(): void
    {
        $view = $this->build([self::command('h1', 'app:a', 3, 3000.0, 2000.0, 1)], other: self::command('ho', Aggregator::OTHER));

        static::assertNull($view->raised);
        static::assertCount(1, $view->tables);
        static::assertCount(2, $view->tiles);
    }

    public function testTheTilesCountTheRunsOfThePeriodTheOtherCommandsIncluded(): void
    {
        $view = $this->build([self::command('h1', 'app:a', 1000)], other: self::command('ho', Aggregator::OTHER, 234));

        static::assertSame(
            [
                ['Runs', '1,234', 'Runs of bin/console. Those of a scheduled task count under Scheduled tasks, and internal ones such as cache:clear are not recorded.', null, null, null],
                ['Failed', '0', 'Runs that ended with an exit code other than 0.', null, null, null],
            ],
            array_map(static fn(Tile $tile): array => [$tile->label, $tile->value, $tile->definition, $tile->tag, $tile->sort, $tile->table], $view->tiles),
        );
        static::assertSame([false, true], array_map(static fn(Tile $tile): bool => $tile->isMuted(), $view->tiles));
    }

    public function testTheTilesReadTheTotalsRatherThanTheRowsListed(): void
    {
        $report = new Report([self::command('h1', 'app:a', 3, failed: 1)], null, 1, null, [
            Metric::COMMAND_DURATION => new MetricValue(60, 600.0, 10.0),
            Metric::COMMAND_FAILED => new MetricValue(5, 5.0, 1.0),
        ]);

        $view = self::section()->build(new FixedReader($report), Period::OneHour, self::NOW, 'last', 'desc', self::raised());

        static::assertSame(['60', '5'], array_map(static fn(Tile $tile): string => $tile->value, $view->tiles));
    }

    public function testAFailedRunRaisesItsTileWithTheSeverityOfTheCheckTheOtherCommandsCounted(): void
    {
        foreach ([[1, 0, '1'], [1, 1, '2'], [0, 1200, '1,200']] as [$listed, $others, $value]) {
            $failed = $this->build([self::command('h1', 'app:a', 5, failed: $listed)], other: self::command('ho', Aggregator::OTHER, 2000, failed: $others))->tiles[1];

            static::assertSame(['Failed', $value, 'commands.problems', 'commands'], [$failed->label, $failed->value, $failed->sort, $failed->table]);
            static::assertEquals(new Tag('Critical', 'bad'), $failed->tag);
            static::assertFalse($failed->isMuted());
        }
        static::assertNull($this->build([self::command('h1', 'app:a', 5, failed: 3)])->tiles[0]->tag);
    }

    public function testWithoutTheCheckAFailedRunRaisesNothing(): void
    {
        $section = new CommandsSection(true, new ApplicationChecks([]));

        $failed = $section->build($this->reader([self::command('h1', 'app:a', 5, failed: 2)]), Period::OneHour, self::NOW, 'last', 'desc', self::raised())->tiles[1];

        static::assertSame(['2', null, null, null], [$failed->value, $failed->tag, $failed->sort, $failed->table]);
    }

    public function testNoCulpritIsReadEvenWithTheCheckRaised(): void
    {
        $reader = $this->reader([self::command('h1', 'app:import', 4, failed: 3), self::command('h2', 'app:purge', 1, failed: 1)]);
        $check = new FailedCommandsCheck();
        $raised = new RaisedChecks([$check->id() => $check], [Metric::COMMAND_FAILED => new MetricValue(4, 4.0, 1.0)]);

        $view = self::section()->build($reader, Period::OneHour, self::NOW, 'last', 'desc', $raised);

        static::assertCount(2, $reader->queries);
        static::assertSame([], $reader->totalRequests);
        static::assertSame([], $reader->labelRequests);
    }

    public function testAnEmptyPeriodShowsItsTilesAtZeroAndATableWithoutRow(): void
    {
        $view = $this->build([]);

        static::assertTrue($view->isEmpty());
        static::assertCount(1, $view->tables);
        static::assertSame([], $view->tables[0]->rows);
        static::assertSame([['Runs', '0'], ['Failed', '0']], array_map(static fn(Tile $tile): array => [$tile->label, $tile->value], $view->tiles));
        static::assertSame([null, null, null], [$view->tiles[1]->tag, $view->tiles[1]->sort, $view->tiles[1]->table]);
        static::assertFalse($this->build([], other: self::command('ho', Aggregator::OTHER))->isEmpty());
    }

    public function testACommandThatDidNotRunInThePeriodStaysListedWithItsLastRun(): void
    {
        $report = new Report([self::command('h1', 'app:often', 4, lastRun: self::NOW - 20)], null, 1);
        $kept = new Report([new ReportRow('h1', 'app:often', 'app:often', [Metric::COMMAND_LAST_RUN => new MetricValue(4, 0.0, (float) (self::NOW - 20))]), new ReportRow('h2', 'app:rare', 'app:rare', [Metric::COMMAND_LAST_RUN => new MetricValue(1, 0.0, (float) (self::NOW - 7200))])], null, 2);
        $reader = new FixedReader(static fn(ReportQuery $query): Report => $query->period === Period::OneHour ? $report : $kept);

        $view = self::section()->build($reader, Period::OneHour, self::NOW, 'last', 'desc', self::raised());

        static::assertSame(['app:often', 'app:rare'], $this->names($view));
        static::assertSame(['0', '—', '—', '2 h ago', ''], array_map(fn(string $id): string => $this->table($view)->rows[1]->cells[$id]->text, ['runs', 'avg', 'max', 'last', 'split']));

        $alone = new FixedReader(static fn(): Report => $report);
        (new CommandsSection(true, self::checks(), new LastRuns(3600)))->build($alone, Period::OneHour, self::NOW, 'last', 'desc', self::raised());
        static::assertCount(1, $alone->queries, 'the period shown is all that is kept');
    }

    private static function section(): CommandsSection
    {
        return new CommandsSection(true, self::checks());
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([new FailedCommandsCheck()]);
    }

    private static function raised(): RaisedChecks
    {
        return new RaisedChecks([], []);
    }

    /**
     * @param list<ReportRow> $rows
     */
    private function build(array $rows, string $sort = 'last', string $direction = 'desc', ?ReportRow $other = null): ScreenView
    {
        return self::section()->build($this->reader($rows, $other), Period::OneHour, self::NOW, $sort, $direction, self::raised());
    }

    /**
     * @param list<ReportRow> $rows
     */
    private function reader(array $rows, ?ReportRow $other = null): FixedReader
    {
        $totals = [];
        foreach ([...$rows, ...($other === null ? [] : [$other])] as $row) {
            foreach ([Metric::COMMAND_DURATION, Metric::COMMAND_FAILED] as $metric) {
                $count = ($totals[$metric]->count ?? 0) + $row->count($metric);
                $totals[$metric] = new MetricValue($count, 0.0, 0.0);
            }
        }

        return new FixedReader(static fn(ReportQuery $query): Report => new Report($rows, $other, \count($rows), null, $totals));
    }

    private function table(ScreenView $view): Table
    {
        return $view->tables[0];
    }

    /** @return list<string> */
    private function names(ScreenView $view): array
    {
        return array_map(static fn(Row $row): string => $row->cells['command']->text, $this->table($view)->rows);
    }

    /** @return list<array{string, string}> */
    private static function tags(Row $row): array
    {
        return array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $row->cells['problems']->tags);
    }

    private static function command(
        string $hash,
        string $name,
        int $runs = 1,
        float $totalMs = 100.0,
        float $maxMs = 100.0,
        int $failed = 0,
        int $memory = 1024,
        int $lastRun = self::NOW,
        int $sqlRuns = 0,
        float $sqlTime = 0.0,
        float $sqlCount = 0.0,
        int $httpRuns = 0,
        float $httpTime = 0.0,
    ): ReportRow {
        $metrics = [
            Metric::COMMAND_DURATION => new MetricValue($runs, $totalMs, $maxMs),
            Metric::COMMAND_LAST_RUN => new MetricValue($runs, 0.0, (float) $lastRun),
            Metric::COMMAND_MEMORY => new MetricValue($runs, (float) ($memory * $runs), (float) $memory),
        ];
        if ($failed > 0) {
            $metrics[Metric::COMMAND_FAILED] = new MetricValue($failed, (float) $failed, 1.0);
        }
        if ($sqlRuns > 0) {
            $metrics[Metric::COMMAND_SQL_TIME] = new MetricValue($sqlRuns, $sqlTime, $sqlTime);
            $metrics[Metric::COMMAND_SQL_COUNT] = new MetricValue($sqlRuns, $sqlCount, $sqlCount);
        }
        if ($httpRuns > 0) {
            $metrics[Metric::COMMAND_HTTP_TIME] = new MetricValue($httpRuns, $httpTime, $httpTime);
        }

        return new ReportRow($hash, $name, $name, $metrics);
    }
}
