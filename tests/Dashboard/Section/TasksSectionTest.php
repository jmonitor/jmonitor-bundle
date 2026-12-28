<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\LateTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Dashboard\Section\TasksSection;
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
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedSchedules;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

final class TasksSectionTest extends TestCase
{
    private const NOW = 1800000000;

    public function testTheSectionDeclaresItself(): void
    {
        $screen = self::section(new DeclaredTasks());

        static::assertSame('tasks', $screen->id());
        static::assertSame('Scheduled tasks', $screen->title());
        static::assertTrue($screen->isAvailable());
        static::assertSame(
            ['next' => 'asc', 'task' => 'asc', 'last' => 'desc', 'runs' => 'desc', 'avg' => 'desc', 'problems' => 'desc', 'late' => 'desc'],
            $screen->sorts(),
        );
    }

    public function testTheScreenFollowsItsAvailability(): void
    {
        static::assertFalse((new TasksSection(false, new DeclaredTasks(), self::checks()))->isAvailable());
        static::assertTrue((new TasksSection(true, new DeclaredTasks(), self::checks()))->isAvailable());
    }

    public function testTheScreenReadsTheTaskFamilyOfThePeriodThenWhenEachLastRanOverAllThatIsKept(): void
    {
        $screen = self::section(new DeclaredTasks());

        foreach (array_keys($screen->sorts()) as $sort) {
            $reader = new FixedReader();
            $screen->build($reader, Period::SixHours, self::NOW, $sort, 'asc', self::raised());

            static::assertCount(2, $reader->queries, $sort);
            [$query, $last] = $reader->queries;
            static::assertSame([Family::Task, Period::SixHours, self::NOW, null], [$query->family, $query->period, $query->now, $query->seriesMetric]);
            static::assertSame([Family::Task, Period::SevenDays, self::NOW, null, [Metric::TASK_LAST_RUN, Metric::TASK_FAILED, Metric::TASK_DURATION]], [$last->family, $last->period, $last->now, $last->seriesMetric, $last->metrics]);
            static::assertSame([], $reader->labelRequests);
            static::assertSame([], $reader->totalRequests);
        }
    }

    public function testADeclaredTaskThatNeverRan(): void
    {
        $work = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . (self::NOW - 600));

        $view = $this->build([], ['default' => [$work]]);
        $table = $view->tables[0];
        $row = $table->rows[0];

        static::assertFalse($view->isEmpty());
        static::assertSame('tasks', $table->id);
        static::assertSame('Tasks', $table->title);
        static::assertSame('task', $table->noun);
        static::assertFalse($table->titled);
        static::assertSame(
            [
                ['task', 'Task', false, 'task', null],
                ['track', 'Activity', false, null, null],
                ['last', 'Last run', true, 'last', null],
                ['next', 'Next run', true, 'next', null],
                ['runs', 'Runs', true, 'runs', 'Runs in the period. A daily task can show 0 over one hour.'],
                ['avg', 'Avg', true, 'avg', null],
                ['problems', 'Problems', false, 'problems', null],
            ],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort, $column->definition], $table->columns),
        );
        static::assertSame([['Runs', '0'], ['Failed', '0'], ['Late', '0']], array_map(static fn(Tile $tile): array => [$tile->label, $tile->value], $view->tiles));
        static::assertCount(1, $table->rows);
        static::assertFalse($row->muted);
        static::assertSame(['data-jm-task' => 'app:work', 'data-jm-runs' => '0'], $row->attributes);
        static::assertSame(
            ['task' => 'app:work', 'track' => 'Ran in 0 of 60 intervals', 'schedule' => 'every 1 hour', 'next' => 'in 50 min', 'last' => '—', 'runs' => '0', 'avg' => '—', 'problems' => ''],
            self::texts($row),
        );
        static::assertSame('code', $row->cells['task']->kind);
        static::assertSame(['zero', 'zero', 'zero'], array_map(static fn(string $id): ?string => $row->cells[$id]->tone, ['last', 'runs', 'avg']));
        static::assertNull($row->cells['next']->tone);
        static::assertNull($row->cells['schedule']->tone);
        static::assertSame([], self::tags($row));
    }

    public function testATaskThatRanButIsNoLongerDeclared(): void
    {
        $row = $this->table($this->build([
            self::task('h1', new TaskKey('default', 'gone', 'app:old', 'every 1 day'), runs: 4, totalMs: 200.0, maxMs: 90.0, last: self::NOW - 600),
        ]))->rows[0];

        static::assertSame(['data-jm-task' => 'app:old', 'data-jm-runs' => '4'], $row->attributes);
        static::assertSame(
            ['task' => 'app:old', 'track' => 'Ran in 0 of 60 intervals', 'schedule' => 'every 1 day', 'next' => '—', 'last' => '10 min ago', 'runs' => '4', 'avg' => '50 ms', 'problems' => ''],
            self::texts($row),
        );
        static::assertSame('zero', $row->cells['next']->tone);
        static::assertNull($row->cells['last']->tone);
        static::assertNull($row->cells['runs']->tone);
    }

    public function testAScheduleThatIsNotKnownIsADash(): void
    {
        $row = $this->table($this->build([self::task('h1', null, runs: 2, last: self::NOW - 60, storedKey: 'app:unparsed')]))->rows[0];

        static::assertSame(['app:unparsed', '—', 'zero'], [$row->cells['task']->text, $row->cells['schedule']->text, $row->cells['schedule']->tone]);
    }

    public function testADeclaredTaskAndItsRunsShareOneRowEvenWhenTheirLabelsDiffer(): void
    {
        $work = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . (self::NOW - 600));
        $stored = self::task('h1', new TaskKey('default', $work->getId(), 'app:work --before-rename', 'every 1 hour'), runs: 2, totalMs: 30.0, maxMs: 20.0, last: self::NOW - 120);

        $rows = $this->table($this->build([$stored], ['default' => [$work]]))->rows;

        static::assertCount(1, $rows);
        static::assertSame(['data-jm-task' => 'app:work', 'data-jm-runs' => '2'], $rows[0]->attributes);
        static::assertSame(
            ['task' => 'app:work', 'track' => 'Ran in 0 of 60 intervals', 'schedule' => 'every 1 hour', 'next' => 'in 50 min', 'last' => '2 min ago', 'runs' => '2', 'avg' => '15 ms', 'problems' => ''],
            self::texts($rows[0]),
        );
    }

    public function testTheBarsOfATaskAreItsRunsByDurationUnderEveryKeyItWasStoredWithAndItsScheduleStandsUnderItsName(): void
    {
        $work = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . (self::NOW - 600));
        $idle = RecurringMessage::every('1 day', new RunCommandMessage('app:idle'), '@' . (self::NOW - 600));
        $reader = $this->reader([
            self::task('h1', new TaskKey('default', $work->getId(), 'app:work --before-rename', 'every 1 hour'), runs: 2, totalMs: 300.0, last: self::NOW - 3000),
            self::task('h2', new TaskKey('default', $work->getId(), 'app:work', 'every 1 hour'), runs: 1, totalMs: 500.0, last: self::NOW - 120, failed: 1, lastFailed: self::NOW - 120),
        ], self::task('ho', null, runs: 4));
        $reader->keyTimelines = [
            Metric::TASK_DURATION => [new KeyTimeline('h1', 'a', [9 => 2], 0.0, [9 => 300.0]), new KeyTimeline('h2', 'b', [57 => 1], 0.0, [57 => 500.0]), new KeyTimeline('ho', Aggregator::OTHER, [30 => 4], 0.0, [30 => 80.0])],
            Metric::TASK_FAILED => [new KeyTimeline('h2', 'b', [57 => 1], 0.0)],
        ];
        $declared = new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($work, $idle)]));

        $table = $this->table(self::section($declared)->build($reader, Period::OneHour, self::NOW, 'task', 'desc', self::raised()));

        static::assertSame(['app:work', 'app:idle', 'Other tasks'], array_map(static fn(Row $row): string => $row->cells['task']->text, $table->rows));
        static::assertSame([['code', ['detail' => 'every 1 hour']], ['code', ['detail' => 'every 1 day']], ['text', []]], array_map(static fn(Row $row): array => [$row->cells['task']->kind, $row->cells['task']->data], $table->rows));
        static::assertSame([Metric::TASK_DURATION, Metric::TASK_FAILED], $reader->keyTimelineRequests[0][2]);
        static::assertEqualsCanonicalizing(['h1', 'h2', 'ho'], $reader->keyTimelineRequests[0][3]);
        static::assertSame(
            [[[9 => 150.0, 57 => 500.0], [57 => 'bad'], 'Ran in 2 of 60 intervals'], [[], [], 'Ran in 0 of 60 intervals'], [[30 => 20.0], [], 'Ran in 1 of 60 intervals']],
            array_map(static fn(Row $row): array => [array_filter($row->cells['track']->pulse->values ?? []), $row->cells['track']->pulse?->tones, $row->cells['track']->text], $table->rows),
        );
        static::assertSame('1 run · 500 ms · 1 failed · 2 min ago', $table->rows[0]->cells['track']->pulse?->texts[57]);
        static::assertSame(['bar' => 'Run, by duration', 'bad' => 'Failed run'], $table->columns[1]->scale?->keys);
        static::assertSame(['7 runs · 1 failed', 'Runs started by the schedule.'], [$table->badge?->text, $table->badge?->hint]);
    }

    public function testWithoutTheCheckOfTheFailuresABarMarksNoneAndNoneIsRead(): void
    {
        $reader = $this->reader([self::task('h1', new TaskKey('default', 'a', 'app:a', 'every 1 day'), failed: 1, last: self::NOW - 60, lastFailed: self::NOW - 60)]);
        $reader->keyTimelines = [Metric::TASK_DURATION => [new KeyTimeline('h1', 'a', [58 => 1], 0.0, [58 => 10.0])], Metric::TASK_FAILED => [new KeyTimeline('h1', 'a', [58 => 1], 0.0)]];

        $table = $this->table((new TasksSection(true, new DeclaredTasks(), new ApplicationChecks([new FailedTasksCheck(), new LateTasksCheck()], ['tasks.failed'])))->build($reader, Period::OneHour, self::NOW, 'next', 'asc', self::raised()));

        static::assertSame([Metric::TASK_DURATION], $reader->keyTimelineRequests[0][2]);
        static::assertSame([], $table->rows[0]->cells['track']->pulse?->tones);
        static::assertSame(['bar' => 'Run, by duration'], $table->columns[1]->scale?->keys);
        static::assertStringEndsWith(' · 1 failed', (string) $table->badge?->text, 'the count stays');
    }

    public function testATableWithoutARunInThePeriodHasNoCountBesideItsTitle(): void
    {
        $work = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . (self::NOW - 600));

        static::assertNull($this->table($this->build([], ['default' => [$work]]))->badge);
    }

    public function testTheSameIdInAnotherScheduleIsAnotherTask(): void
    {
        $work = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . self::NOW);

        $rows = $this->table($this->build([
            self::task('h1', new TaskKey('reports', $work->getId(), 'app:work', 'every 1 hour'), runs: 1, last: self::NOW - 60),
        ], ['default' => [$work]]))->rows;

        static::assertSame([['app:work', '0'], ['app:work', '1']], array_map(static fn(Row $row): array => [$row->cells['task']->text, $row->attributes['data-jm-runs']], $rows));
        static::assertNotSame($rows[0]->key, $rows[1]->key);
    }

    public function testALastRunThatFailedSaysSo(): void
    {
        $rows = $this->table($this->build([
            self::task('h1', new TaskKey('default', 'a', 'app:failing', 'every 1 hour'), runs: 3, last: self::NOW - 300, failed: 1, lastFailed: self::NOW - 300),
            self::task('h2', new TaskKey('default', 'b', 'app:recovered', 'every 1 hour'), runs: 3, last: self::NOW - 60, failed: 2, lastFailed: self::NOW - 300),
        ], sort: 'task', direction: 'asc'))->rows;

        static::assertSame(['app:failing', 'app:recovered'], array_map(static fn(Row $row): string => $row->cells['task']->text, $rows));
        static::assertSame(['5 min ago · failed', 'bad'], [$rows[0]->cells['last']->text, $rows[0]->cells['last']->tone]);
        static::assertSame(['1 min ago', null], [$rows[1]->cells['last']->text, $rows[1]->cells['last']->tone]);
        static::assertSame([['1 failed', 'bad']], self::tags($rows[0]));
        static::assertSame([['2 failed', 'bad']], self::tags($rows[1]));
        foreach ($rows as $row) {
            static::assertSame(['exceptions', null], [$row->cells['problems']->tags[0]->path, $row->cells['problems']->tags[0]->table]);
        }
    }

    public function testTheDefaultSortPutsTheNextRunFirstAndTasksWithoutOneLast(): void
    {
        $hourly = RecurringMessage::every('1 hour', new RunCommandMessage('app:hourly'), '@' . (self::NOW - 600));
        $minutely = RecurringMessage::every('1 minute', new RunCommandMessage('app:minutely'), '@' . (self::NOW - 30));
        $ended = RecurringMessage::every('1 hour', new RunCommandMessage('app:ended'), '@' . (self::NOW - 7200), '@' . (self::NOW - 3600));

        $view = $this->build([
            self::task('h1', new TaskKey('default', 'gone', 'app:gone', 'every 1 day'), runs: 1, last: self::NOW - 60),
        ], ['default' => [$hourly, $ended, $minutely]]);

        static::assertSame(['app:minutely', 'app:hourly', 'app:ended', 'app:gone'], $this->labels($view));
        static::assertSame(['in 30 s', 'in 50 min', '—', '—'], array_map(static fn(Row $row): string => $row->cells['next']->text, $this->table($view)->rows));
    }

    public function testEverySortKey(): void
    {
        $alpha = RecurringMessage::every('1 hour', new RunCommandMessage('app:alpha'), '@' . (self::NOW - 600));
        $beta = RecurringMessage::every('1 minute', new RunCommandMessage('app:beta'), '@' . (self::NOW - 30));
        $stored = [
            self::task('h1', new TaskKey('default', $alpha->getId(), 'app:alpha', 'every 1 hour'), runs: 10, totalMs: 100.0, maxMs: 30.0, last: self::NOW - 600, failed: 1, lastFailed: self::NOW - 3000),
            self::task('h2', new TaskKey('default', 'gone', 'app:gamma', 'every 1 day'), runs: 2, totalMs: 400.0, maxMs: 300.0, last: self::NOW - 60, failed: 2, lastFailed: self::NOW - 60),
        ];
        $schedules = ['default' => [$alpha, $beta]];
        $ascending = [
            'next' => ['app:beta', 'app:alpha', 'app:gamma'],
            'task' => ['app:alpha', 'app:beta', 'app:gamma'],
            'last' => ['app:beta', 'app:alpha', 'app:gamma'],
            'runs' => ['app:beta', 'app:gamma', 'app:alpha'],
            'avg' => ['app:beta', 'app:alpha', 'app:gamma'],
            'problems' => ['app:beta', 'app:alpha', 'app:gamma'],
            'late' => ['app:beta', 'app:alpha', 'app:gamma'],
        ];

        static::assertSame(array_keys(self::section(new DeclaredTasks())->sorts()), array_keys($ascending));

        foreach ($ascending as $sort => $expected) {
            static::assertSame($expected, $this->labels($this->build($stored, $schedules, $sort, 'asc')), $sort . ' asc');
            static::assertSame(match ($sort) {
                'next' => ['app:alpha', 'app:beta', 'app:gamma'],
                'late' => $expected,
                default => array_reverse($expected),
            }, $this->labels($this->build($stored, $schedules, $sort, 'desc')), $sort . ' desc');
        }
    }

    public function testARemovedSortFallsBackToTheDefault(): void
    {
        $alpha = RecurringMessage::every('1 hour', new RunCommandMessage('app:alpha'), '@' . (self::NOW - 600));
        $beta = RecurringMessage::every('1 minute', new RunCommandMessage('app:beta'), '@' . (self::NOW - 30));
        $stored = [self::task('h1', new TaskKey('default', $alpha->getId(), 'app:alpha', 'every 1 hour'), runs: 3, maxMs: 900.0, failed: 3, lastFailed: self::NOW - 60)];

        foreach (['max', 'failed', 'unknown'] as $sort) {
            static::assertSame(['app:beta', 'app:alpha'], $this->labels($this->build($stored, ['default' => [$alpha, $beta]], $sort, 'asc')), $sort);
        }
    }

    public function testOtherTasksComeLastMutedWithTheirCells(): void
    {
        $work = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . self::NOW);
        $other = self::task('ho', null, runs: 9, totalMs: 90.0, maxMs: 20.0, last: self::NOW - 30, failed: 2, lastFailed: self::NOW - 30);

        foreach ([['next', 'asc'], ['next', 'desc'], ['task', 'asc'], ['runs', 'desc'], ['problems', 'desc']] as [$sort, $direction]) {
            $table = $this->table($this->build([
                self::task('h1', new TaskKey('default', 'a', 'app:a', 'every 1 day'), runs: 1, last: self::NOW - 60),
            ], ['default' => [$work]], $sort, $direction, $other));
            $last = $table->rows[2];

            static::assertCount(3, $table->rows);
            static::assertTrue($last->muted);
            static::assertSame('ho', $last->key);
            static::assertSame(['data-jm-task' => Aggregator::OTHER, 'data-jm-runs' => '9'], $last->attributes);
            static::assertSame(
                ['task' => 'Other tasks', 'track' => 'Ran in 0 of 60 intervals', 'schedule' => '—', 'next' => '—', 'last' => '30 s ago · failed', 'runs' => '9', 'avg' => '10 ms', 'problems' => ''],
                self::texts($last),
            );
            static::assertSame('text', $last->cells['task']->kind);
            static::assertSame([['2 failed', 'bad']], self::tags($last));
        }
    }

    public function testTheTableShowsFiftyTasksAndCountsTheOthers(): void
    {
        $rows = [];
        for ($i = 1; $i <= 55; ++$i) {
            $rows[] = self::task('h' . $i, new TaskKey('default', 'id' . $i, sprintf('app:t%03d', $i), 'every 1 day'), runs: $i, last: self::NOW - 60);
        }

        $table = $this->table($this->build($rows, sort: 'runs', direction: 'desc'));

        static::assertCount(50, $table->rows);
        static::assertSame(5, $table->remaining);
        static::assertSame('app:t055', $table->rows[0]->attributes['data-jm-task']);
        static::assertSame('app:t006', $table->rows[49]->attributes['data-jm-task']);
    }

    public function testStoredTasksShowWhenEveryScheduleFails(): void
    {
        $declared = new DeclaredTasks(FixedSchedules::locator([
            'default' => static fn(): Schedule => throw new \RuntimeException('No schedule today'),
        ]));

        $view = self::section($declared)->build(
            new FixedReader(new Report([self::task('h1', new TaskKey('default', 'a', 'app:work', 'every 1 hour'), runs: 1, last: self::NOW - 60)], keyCount: 1)),
            Period::OneHour,
            self::NOW,
            'next',
            'asc',
            self::raised(),
        );

        static::assertSame(['app:work'], $this->labels($view));
        static::assertFalse($view->isEmpty());
    }

    public function testTheViewIsTilesAndOneTable(): void
    {
        $hourly = RecurringMessage::every('1 hour', new RunCommandMessage('app:hourly'), '@' . (self::NOW - 600));

        $view = $this->build([
            self::task('h1', new TaskKey('default', $hourly->getId(), 'app:hourly', 'every 1 hour'), runs: 4, last: self::NOW - 600, failed: 1, lastFailed: self::NOW - 600),
        ], ['default' => [$hourly]]);

        static::assertNull($view->raised);
        static::assertCount(1, $view->tables);
        static::assertCount(3, $view->tiles);
    }

    public function testTheTilesCountTheRunsOfThePeriodTheOtherTasksIncluded(): void
    {
        $ran = self::task('h1', new TaskKey('default', 'a', 'app:import', 'every 1 day'), runs: 1000, last: self::NOW - 60);

        $view = $this->build([$ran], other: self::task('ho', null, runs: 234, last: self::NOW - 30));

        static::assertSame(
            [
                ['Runs', '1,234', 'Runs started by the schedule.', null, null, null],
                ['Failed', '0', 'Runs whose task threw.', null, null, null],
                ['Late', '0', 'Tasks that should have run by now, whatever the period.', null, null, null],
            ],
            array_map(static fn(Tile $tile): array => [$tile->label, $tile->value, $tile->definition, $tile->tag, $tile->sort, $tile->table], $view->tiles),
        );
        static::assertSame([false, true, true], array_map(static fn(Tile $tile): bool => $tile->isMuted(), $view->tiles));
    }

    public function testTheTilesReadTheTotalsRatherThanTheRowsListed(): void
    {
        $report = new Report([self::task('h1', new TaskKey('default', 'a', 'app:import', 'every 1 day'), runs: 3, last: self::NOW - 60, failed: 1, lastFailed: self::NOW - 60)], null, 1, null, [
            Metric::TASK_DURATION => new MetricValue(60, 600.0, 10.0),
            Metric::TASK_FAILED => new MetricValue(5, 0.0, (float) self::NOW),
        ]);

        $view = self::section(new DeclaredTasks())->build(new FixedReader($report), Period::OneHour, self::NOW, 'next', 'asc', self::raised());

        static::assertSame(['60', '5', '0'], array_map(static fn(Tile $tile): string => $tile->value, $view->tiles));
    }

    public function testAFailedRunRaisesItsTileWithTheSeverityOfTheCheckTheOtherTasksCounted(): void
    {
        $ran = static fn(int $failed): ReportRow => self::task('h1', new TaskKey('default', 'a', 'app:import', 'every 1 day'), runs: 5, last: self::NOW - 60, failed: $failed, lastFailed: self::NOW - 60);

        foreach ([[1, 0, '1'], [1, 1, '2'], [0, 1200, '1,200']] as [$listed, $others, $value]) {
            $failed = $this->build([$ran($listed)], other: self::task('ho', null, runs: 2000, last: self::NOW - 30, failed: $others, lastFailed: self::NOW - 30))->tiles[1];

            static::assertSame(['Failed', $value, 'tasks.problems', 'tasks'], [$failed->label, $failed->value, $failed->sort, $failed->table]);
            static::assertEquals(new Tag('Critical', 'bad'), $failed->tag);
            static::assertFalse($failed->isMuted());
        }
        static::assertNull($this->build([$ran(3)])->tiles[0]->tag);
    }

    public function testWithoutTheCheckAFailedRunRaisesNothing(): void
    {
        $section = new TasksSection(true, new DeclaredTasks(), new ApplicationChecks([]));
        $reader = $this->reader([self::task('h1', new TaskKey('default', 'a', 'app:import', 'every 1 day'), runs: 5, last: self::NOW - 60, failed: 2, lastFailed: self::NOW - 60)]);

        $failed = $section->build($reader, Period::OneHour, self::NOW, 'next', 'asc', self::raised())->tiles[1];

        static::assertSame(['2', null, null, null], [$failed->value, $failed->tag, $failed->sort, $failed->table]);
    }

    public function testNoCulpritIsReadEvenWithTheCheckRaised(): void
    {
        $reader = $this->reader([
            self::task('h1', new TaskKey('default', 'a', 'app:import', 'every 1 hour'), runs: 4, last: self::NOW - 60, failed: 3, lastFailed: self::NOW - 60),
            self::task('h2', new TaskKey('default', 'b', 'app:purge', 'every 1 day'), runs: 1, last: self::NOW - 60, failed: 1, lastFailed: self::NOW - 60),
        ]);
        $check = new FailedTasksCheck();
        $raised = new RaisedChecks([$check->id() => $check], [Metric::TASK_FAILED => new MetricValue(4, 0.0, (float) (self::NOW - 60))]);

        $view = self::section(new DeclaredTasks())->build($reader, Period::OneHour, self::NOW, 'next', 'asc', $raised);

        static::assertCount(2, $reader->queries);
        static::assertSame([], $reader->totalRequests);
        static::assertSame([], $reader->labelRequests);
    }

    public function testADeclaredTaskWithoutRunStaysListedUnderTilesAtZero(): void
    {
        $work = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . self::NOW);

        $view = $this->build([], ['default' => [$work]]);

        static::assertFalse($view->isEmpty());
        static::assertSame(['app:work'], $this->labels($view));
        static::assertSame(['0', '0', '0'], array_map(static fn(Tile $tile): string => $tile->value, $view->tiles));
        static::assertSame([null, null, null], array_map(static fn(Tile $tile): ?Tag => $tile->tag, $view->tiles));
    }

    public function testTheScreenIsEmptyOnlyWithoutDeclaredNorStoredTasksAndThenKeepsItsTilesAtZero(): void
    {
        $work = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . self::NOW);

        $empty = $this->build([]);
        static::assertTrue($empty->isEmpty());
        static::assertCount(1, $empty->tables);
        static::assertSame([], $empty->tables[0]->rows);
        static::assertSame([['Runs', '0'], ['Failed', '0'], ['Late', '0']], array_map(static fn(Tile $tile): array => [$tile->label, $tile->value], $empty->tiles));
        static::assertSame([null, null], [$empty->tiles[1]->sort, $empty->tiles[1]->table]);
        static::assertFalse($this->build([], ['default' => [$work]])->isEmpty());
        static::assertFalse($this->build([], other: self::task('ho', null, runs: 1, last: self::NOW - 60))->isEmpty());
    }

    public function testTheLastRunBeforeThePeriodTellsTheLastAndTheNextOnes(): void
    {
        $nightly = RecurringMessage::every('1 day', new RunCommandMessage('app:nightly'));
        $key = new TaskKey('default', $nightly->getId(), 'app:nightly', 'every 1 day');
        $gone = new TaskKey('default', 'gone', 'app:gone', 'every 1 day');
        $kept = new Report([
            self::task('h1', $key, last: self::NOW - 36000, failed: 1, lastFailed: self::NOW - 36000),
            self::task('h2', $gone, last: self::NOW - 40000),
        ], null, 2);
        $reader = new FixedReader(static fn(ReportQuery $query): Report => $query->period === Period::OneHour ? new Report() : $kept);
        $declared = new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($nightly)]));

        $view = self::section($declared)->build($reader, Period::OneHour, self::NOW, 'next', 'asc', self::raised());

        static::assertSame(['app:nightly'], $this->labels($view), 'a task that is not declared any more only shows in the periods it ran in');
        static::assertSame(
            ['task' => 'app:nightly', 'track' => 'Ran in 0 of 60 intervals', 'schedule' => 'every 1 day', 'next' => 'in 14 h', 'last' => '10 h ago · failed', 'runs' => '0', 'avg' => '—', 'problems' => ''],
            self::texts($this->table($view)->rows[0]),
        );
        static::assertSame(['when', (string) (self::NOW + 50400)], [$this->table($view)->rows[0]->cells['next']->kind, $this->table($view)->rows[0]->cells['next']->data['at']]);
    }

    public function testALateTaskSaysHowLateItIsInPlaceOfItsNextRunAndComesFirst(): void
    {
        [$hourly, $nightly, $fine] = $messages = [
            RecurringMessage::every('1 hour', new RunCommandMessage('app:hourly'), '@' . (self::NOW - 90600)),
            RecurringMessage::every('1 day', new RunCommandMessage('app:nightly'), '@' . (self::NOW - 93600)),
            RecurringMessage::every('1 minute', new RunCommandMessage('app:fine'), '@' . (self::NOW - 30)),
        ];
        $stored = [
            self::ran($hourly, self::NOW - 4200),
            self::ran($nightly, self::NOW - 93600),
            self::ran($fine, self::NOW - 30),
        ];

        $view = $this->build($stored, ['default' => $messages]);

        static::assertSame(['app:nightly', 'app:hourly', 'app:fine'], $this->labels($view));
        static::assertSame(['2 h late', '10 min late', 'in 30 s'], array_map(static fn(Row $row): string => $row->cells['next']->text, $this->table($view)->rows));
        static::assertSame(['app:nightly', 'app:hourly', 'app:fine'], $this->labels($this->build($stored, ['default' => $messages], 'late', 'desc')));

        $cell = $this->table($view)->rows[0]->cells['next'];
        static::assertSame(['when', ['at' => (string) (self::NOW - 7200)]], [$cell->kind, $cell->data]);
        static::assertEquals([new Tag('2 h late', 'bad', hint: 'Next one due in 22 h')], $cell->tags);

        $late = $view->tiles[2];
        static::assertSame(['Late', '2', 'tasks.late', 'tasks', '2 late tasks'], [$late->label, $late->value, $late->sort, $late->table, $late->check?->headline]);
        static::assertEquals(new Tag('Critical', 'bad'), $late->tag);
        static::assertSame('0', $view->tiles[1]->value, 'a late task did not fail');
    }

    public function testTheLongestRunAndTheFlushPutOffTheLateness(): void
    {
        $hourly = RecurringMessage::every('1 hour', new RunCommandMessage('app:hourly'), '@' . (self::NOW - 90600));
        $declared = new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($hourly)]));
        $late = fn(float $longestMs, int $flushInterval, bool $recording = true): string => (new TasksSection(true, $declared, self::checks(), recording: $recording, flushInterval: $flushInterval))
            ->build($this->reader([self::ran($hourly, self::NOW - 4200, $longestMs)]), Period::OneHour, self::NOW, 'next', 'asc', self::raised())->tiles[2]->value;

        static::assertSame('1', $late(10.0, 10));
        static::assertSame('1', $late(289000.0, 10));
        static::assertSame('0', $late(289001.0, 10));
        static::assertSame('0', $late(10.0, 299));
        static::assertSame('0', $late(10.0, 10, false), 'nothing tells a run when nothing is recorded');
    }

    public function testTheLatenessIsReadOverAllThatIsKept(): void
    {
        $nightly = RecurringMessage::every('1 day', new RunCommandMessage('app:nightly'), '@' . (self::NOW - 180000));
        $kept = new Report([self::ran($nightly, self::NOW - 180000, 60000.0)], null, 1);
        $declared = new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($nightly)]));

        $view = self::section($declared)->build(new FixedReader(static fn(ReportQuery $query): Report => $query->period === Period::OneHour ? new Report() : $kept), Period::OneHour, self::NOW, 'next', 'asc', self::raised());

        static::assertSame(['1 d late', '0'], [$this->table($view)->rows[0]->cells['next']->text, $this->table($view)->rows[0]->cells['runs']->text]);
    }

    public function testWithoutTheCheckNoTaskIsLate(): void
    {
        $hourly = RecurringMessage::every('1 hour', new RunCommandMessage('app:hourly'), '@' . (self::NOW - 90600));
        $declared = new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($hourly)]));

        $view = (new TasksSection(true, $declared, new ApplicationChecks([])))->build($this->reader([self::ran($hourly, self::NOW - 8000)]), Period::OneHour, self::NOW, 'next', 'asc', self::raised());

        static::assertSame(['0', 'in 50 min'], [$view->tiles[2]->value, $this->table($view)->rows[0]->cells['next']->text]);
    }

    private static function ran(RecurringMessage $message, int $last, float $longestMs = 10.0): ReportRow
    {
        return self::task($message->getId(), new TaskKey('default', $message->getId(), 'app:ran', (string) $message->getTrigger()), maxMs: $longestMs, last: $last);
    }

    private static function section(DeclaredTasks $declared): TasksSection
    {
        return new TasksSection(true, $declared, self::checks());
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([new FailedTasksCheck(), new LateTasksCheck()]);
    }

    private static function raised(): RaisedChecks
    {
        return new RaisedChecks([], []);
    }

    /**
     * @param list<ReportRow>                        $rows
     * @param array<string, list<RecurringMessage>> $schedules
     */
    private function build(array $rows, array $schedules = [], string $sort = 'next', string $direction = 'asc', ?ReportRow $other = null): ScreenView
    {
        $declared = new DeclaredTasks(FixedSchedules::locator(array_map(
            static fn(array $messages): \Closure => static fn(): Schedule => (new Schedule())->add(...$messages),
            $schedules,
        )));

        return self::section($declared)->build($this->reader($rows, $other), Period::OneHour, self::NOW, $sort, $direction, self::raised());
    }

    /**
     * @param list<ReportRow> $rows
     */
    private function reader(array $rows, ?ReportRow $other = null): FixedReader
    {
        $totals = [];
        foreach ([...$rows, ...($other === null ? [] : [$other])] as $row) {
            foreach ([Metric::TASK_DURATION, Metric::TASK_FAILED] as $metric) {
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
    private function labels(ScreenView $view): array
    {
        return array_map(static fn(Row $row): string => $row->cells['task']->text, $this->table($view)->rows);
    }

    /** @return array<string, string> */
    private static function texts(Row $row): array
    {
        return array_map(static fn(Cell $cell): string => $cell->text, $row->cells);
    }

    /** @return list<array{string, string}> */
    private static function tags(Row $row): array
    {
        return array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $row->cells['problems']->tags);
    }

    private static function task(
        string $hash,
        ?TaskKey $key,
        int $runs = 1,
        float $totalMs = 10.0,
        float $maxMs = 10.0,
        int $last = 0,
        int $failed = 0,
        int $lastFailed = 0,
        ?string $storedKey = null,
    ): ReportRow {
        $metrics = [
            Metric::TASK_DURATION => new MetricValue($runs, $totalMs, $maxMs),
            Metric::TASK_LAST_RUN => new MetricValue($runs, 0.0, (float) $last),
        ];
        if ($failed > 0) {
            $metrics[Metric::TASK_FAILED] = new MetricValue($failed, 0.0, (float) $lastFailed);
        }

        return new ReportRow($hash, $storedKey ?? $key?->toString() ?? Aggregator::OTHER, null, $metrics);
    }
}
