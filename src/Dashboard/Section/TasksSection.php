<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\LateTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTask;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\FaceItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Pulse;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * The average duration is -1 for a task that did not run in the period, which sorts it below every task that did.
 *
 * @phpstan-type Task array{key: string, label: string, trigger: ?string, next: ?int, late: ?int, runs: int, total: float, avg: float, failed: int, last: int, lastFailed: int, longest: int, hashes: list<string>}
 */
final class TasksSection implements SectionInterface, DigestPartInterface
{
    private const LIMIT = 50;
    private const NONE = '—';
    private const OTHER_TASKS = 'Other tasks';
    private const FAILED = 'tasks.failed';
    private const LATE = 'tasks.late';
    private const FACED = 4;
    private const RUNS = 'Runs started by the schedule.';

    /**
     * @param bool $recording     whether the runs are recorded: without it, every task would end up late
     * @param int  $flushInterval in seconds
     */
    public function __construct(
        private readonly bool $available,
        private readonly DeclaredTasks $declared,
        private readonly ApplicationChecks $checks,
        private readonly LastRuns $lastRuns = new LastRuns(),
        private readonly bool $recording = true,
        private readonly int $flushInterval = 0,
    ) {}

    public function id(): string
    {
        return 'tasks';
    }

    public function title(): string
    {
        return 'Scheduled tasks';
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function sorts(): array
    {
        return [
            'next' => 'asc',
            'task' => 'asc',
            'last' => 'desc',
            'runs' => 'desc',
            'avg' => 'desc',
            'problems' => 'desc',
            'late' => 'desc',
        ];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, RaisedChecks $raised): ScreenView
    {
        $report = $reader->read(new ReportQuery($period, $now, Family::Task));

        $tasks = self::sorted($this->tasks($reader, $period, $now, $report), $sort, $direction);
        $shown = \array_slice($tasks, 0, self::LIMIT);
        $other = $report->other === null ? [] : [$this->ranTask($report->other->hash, $report->other, null)];
        $failed = $this->checks->isIgnored(self::FAILED) ? [] : [Metric::TASK_FAILED => ['bad', 'failed']];
        $pulses = Pulses::read($reader, $period, $now, [Metric::TASK_DURATION, ...array_keys($failed)], array_merge(...array_column([...$shown, ...$other], 'hashes')));
        $pulse = static fn(array $task): Pulse => $pulses->of($task['hashes'], Metric::TASK_DURATION, true, ['run', 'runs'], $failed, 'Ran');
        $rows = [
            ...array_map(fn(array $task): Row => $this->row($task, $now, pulse: $pulse($task)), $shown),
            ...array_map(fn(array $task): Row => $this->row($task, $now, true, $pulse($task)), $other),
        ];
        $runs = $report->totals[Metric::TASK_DURATION]->count ?? 0;
        $failures = $report->totals[Metric::TASK_FAILED]->count ?? 0;

        return new ScreenView(
            tables: [new Table('tasks', 'Tasks', [
                new Column('task', 'Task', false, 'task'),
                new Column('track', 'Activity', false, scale: $pulses->scale(['bar' => 'Run, by duration', ...($failed === [] ? [] : ['bad' => 'Failed run'])])),
                new Column('last', 'Last run', sort: 'last'),
                new Column('next', 'Next run', sort: 'next'),
                new Column('runs', 'Runs', sort: 'runs', definition: 'Runs in the period. A daily task can show 0 over one hour.'),
                new Column('avg', 'Avg', sort: 'avg'),
                new Column('problems', 'Problems', false, 'problems'),
            ], $rows, max(0, \count($tasks) - self::LIMIT), 'task', titled: false, badge: $runs + $failures === 0 ? null : new ValueBadge(Format::count($runs, 'run') . ($failures > 0 ? ' · ' . Format::number($failures) . ' failed' : ''), hint: self::RUNS), wide: true)],
            tiles: $this->tiles($report, self::late($tasks)),
        );
    }

    public function hasDigest(): bool
    {
        return true;
    }

    public function digestFace(): string
    {
        return DigestFace::NEXT;
    }

    public function digestPart(DigestContext $context, string $card): DigestPart
    {
        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::Task));
        $columns = [
            new Column('name', $this->title(), false),
            new Column('next', 'Next run', sort: 'next', ascending: true),
            new Column('last', 'Last run', sort: 'last'),
            new Column('problems', 'Problems', false, 'problems'),
        ];
        $sort = $context->sort($card, $columns, 'next', 'asc');
        $tasks = self::sorted($this->tasks($context->reader, $context->period, $context->now, $report), $sort->sort, $sort->direction);
        $late = self::late($tasks);
        $other = $report->other === null ? [] : [$this->digestRow($this->ranTask($report->other->hash, $report->other, null), $context->now, true)];
        $coming = array_map(fn(array $task): Row => $this->digestRow($task, $context->now), self::sorted($tasks, 'next', 'asc'));
        $counted = \count($tasks) + \count($other);

        return new DigestPart(
            DigestTable::of(
                $columns,
                array_map(fn(array $task): Row => $this->digestRow($task, $context->now), $tasks),
                $other,
                $sort,
                followed: false,
            ),
            $report->rows === [] && $report->other === null && $late === 0,
            $this->tiles($report, $late),
            new DigestFace($this->digestFace(), array_map(self::faceItem(...), \array_slice([...$coming, ...$other], 0, self::FACED))),
            $counted === 0 ? null : Format::counted(Format::number($counted) . ($other === [] ? '' : '+'), 'task'),
        );
    }

    /** @param Task $task */
    private function digestRow(array $task, int $now, bool $other = false): Row
    {
        $cells = $this->row($task, $now, $other)->cells;

        return new Row($task['key'], [
            'name' => $cells['task'],
            'last' => self::ranAt($task['last'], $now),
        ] + $cells, muted: $other);
    }

    private static function faceItem(Row $row): FaceItem
    {
        $schedule = $row->cells['schedule']->text;

        return FaceItem::of($row, 'name', 'next', detail: $schedule === self::NONE ? null : $schedule);
    }

    private static function ranAt(int $last, int $now): Cell
    {
        return $last === 0 ? new Cell(self::NONE, 'zero') : new Cell(Format::ago($last, $now));
    }

    /** @return list<Task> the declared ones, and those that ran in the period without being declared any more */
    private function tasks(ReaderInterface $reader, Period $period, int $now, Report $report): array
    {
        $kept = $this->withRows([], $this->lastRuns->read($reader, $period, $now, Family::Task, $report, [Metric::TASK_LAST_RUN, Metric::TASK_FAILED, Metric::TASK_DURATION])->rows);
        $lastRuns = array_filter(array_map(static fn(array $task): int => $task['last'], $kept));
        $tasks = [];

        foreach ($this->declared->all($now, $lastRuns) as $task) {
            $identity = $task->identity();
            $tasks[$identity] = self::declaredTask($identity, $task, $this->isLate($task->due, $now, $kept[$identity]['longest'] ?? 0));
        }

        $tasks = $this->withRows($tasks, $report->rows);

        foreach ($tasks as $identity => $task) {
            if (isset($kept[$identity])) {
                $tasks[$identity] = ['last' => $kept[$identity]['last'], 'lastFailed' => $kept[$identity]['lastFailed']] + $task;
            }
        }

        return array_values($tasks);
    }

    private function isLate(?int $due, int $now, int $longest): bool
    {
        return $due !== null && $this->recording && $this->checks->severity(self::LATE) !== null && LateTasksCheck::isLate($due, $now, $longest, $this->flushInterval);
    }

    /** @param list<Task> $tasks */
    private static function late(array $tasks): int
    {
        return \count(array_filter($tasks, static fn(array $task): bool => $task['late'] !== null));
    }

    /** @return list<Tag> */
    private static function tags(int $failed): array
    {
        return $failed > 0 ? [new Tag(Format::number($failed) . ' failed', 'bad', 'exceptions')] : [];
    }

    /** @return list<Tile> */
    private function tiles(Report $report, int $late): array
    {
        return [
            new Tile('Runs', Format::number($report->totals[Metric::TASK_DURATION]->count ?? 0), self::RUNS),
            $this->problem('Failed', $report->totals[Metric::TASK_FAILED]->count ?? 0, 'Runs whose task threw.', self::FAILED, 'problems'),
            ...($this->checks->isIgnored(self::LATE) ? [] : [$this->problem('Late', $late, 'Tasks that should have run by now, whatever the period.', self::LATE, 'late')]),
        ];
    }

    private function problem(string $label, int $count, string $definition, string $check, string $sort): Tile
    {
        $severity = $count > 0 ? $this->checks->severity($check) : null;

        return new Tile(
            $label,
            Format::number($count),
            $definition,
            $severity === null ? null : new Tag($severity->label(), $severity->tone()),
            sort: $severity === null ? null : $this->id() . '.' . $sort,
            table: $severity === null ? null : 'tasks',
            check: $this->checks->line($check, $count),
        );
    }

    /** @return Task */
    private static function declaredTask(string $identity, DeclaredTask $task, bool $late): array
    {
        return [
            'key' => hash('xxh128', $identity),
            'label' => $task->label,
            'trigger' => $task->trigger,
            'next' => $task->nextRun,
            'late' => $late ? $task->due : null,
            'runs' => 0,
            'total' => 0.0,
            'avg' => -1.0,
            'failed' => 0,
            'last' => 0,
            'lastFailed' => 0,
            'longest' => 0,
            'hashes' => [],
        ];
    }

    /**
     * @param array<string, Task> $tasks
     * @param list<ReportRow>     $rows
     *
     * @return array<string, Task> by identity, the rows of one task merged
     */
    private function withRows(array $tasks, array $rows): array
    {
        foreach ($rows as $row) {
            $key = TaskKey::parse($row->key);
            $identity = $key?->identity() ?? $row->key;
            $ran = $this->ranTask($key === null ? $row->hash : hash('xxh128', $identity), $row, $key);
            $tasks[$identity] = isset($tasks[$identity]) ? self::withRuns($tasks[$identity], $ran) : $ran;
        }

        return $tasks;
    }

    /** @return Task */
    private function ranTask(string $rowKey, ReportRow $row, ?TaskKey $key): array
    {
        $runs = $row->count(Metric::TASK_DURATION);
        $total = $row->sum(Metric::TASK_DURATION);

        return [
            'key' => $rowKey,
            'label' => $key->label ?? $row->key,
            'trigger' => $key?->trigger,
            'next' => null,
            'late' => null,
            'runs' => $runs,
            'total' => $total,
            'avg' => $runs === 0 ? -1.0 : $total / $runs,
            'failed' => $this->checks->isIgnored(self::FAILED) ? 0 : $row->count(Metric::TASK_FAILED),
            'last' => (int) $row->max(Metric::TASK_LAST_RUN),
            'lastFailed' => (int) $row->max(Metric::TASK_FAILED),
            'longest' => (int) ceil($row->max(Metric::TASK_DURATION) / 1000),
            'hashes' => [$row->hash],
        ];
    }

    /**
     * @param Task $task
     * @param Task $ran
     *
     * @return Task
     */
    private static function withRuns(array $task, array $ran): array
    {
        $runs = $task['runs'] + $ran['runs'];
        $total = $task['total'] + $ran['total'];

        return [
            'runs' => $runs,
            'total' => $total,
            'avg' => $runs === 0 ? -1.0 : $total / $runs,
            'failed' => $task['failed'] + $ran['failed'],
            'last' => max($task['last'], $ran['last']),
            'lastFailed' => max($task['lastFailed'], $ran['lastFailed']),
            'longest' => max($task['longest'], $ran['longest']),
            'hashes' => [...$task['hashes'], ...$ran['hashes']],
        ] + $task;
    }

    /** @param Task $task */
    private function row(array $task, int $now, bool $other = false, ?Pulse $pulse = null): Row
    {
        $ran = $task['runs'] > 0;
        $none = new Cell(self::NONE, 'zero');
        $lastFailed = $task['lastFailed'] > 0 && $task['lastFailed'] >= $task['last'];

        return new Row($task['key'], [
            'task' => $other ? new Cell(self::OTHER_TASKS) : Cell::named($task['label'], $task['trigger']),
            ...($pulse === null ? [] : ['track' => Cell::pulse($pulse)]),
            'schedule' => $task['trigger'] === null ? $none : new Cell($task['trigger']),
            'next' => match (true) {
                $task['late'] !== null => Cell::late($task['late'], $now, $task['next'], $this->checks->severity(self::LATE)?->tone() ?? 'bad'),
                $task['next'] !== null => Cell::when($task['next'], $now),
                default => $none,
            },
            'last' => $lastFailed ? new Cell(Format::ago($task['last'], $now) . ' · failed', $this->checks->isIgnored(self::FAILED) ? null : 'bad') : self::ranAt($task['last'], $now),
            'runs' => new Cell(Format::number($task['runs']), $ran ? null : 'zero'),
            'avg' => $ran ? new Cell(Format::duration($task['avg'])) : $none,
            'problems' => Cell::tags(self::tags($task['failed'])),
        ], [
            'data-jm-task' => $other ? Aggregator::OTHER : $task['label'],
            'data-jm-runs' => (string) $task['runs'],
        ], $other);
    }

    /**
     * @param list<Task> $tasks
     *
     * @return list<Task>
     */
    private static function sorted(array $tasks, string $sort, string $direction): array
    {
        $sign = $direction === 'asc' ? 1 : -1;
        $when = static fn(array $task): ?int => $task['late'] ?? $task['next'];

        usort($tasks, static fn(array $a, array $b): int => ($sort === 'next' ? ($when($a) === null) <=> ($when($b) === null) : 0) ?: $sign * match ($sort) {
            'task' => strcmp($a['label'], $b['label']),
            'last', 'runs', 'avg' => $a[$sort] <=> $b[$sort],
            'problems' => $a['failed'] <=> $b['failed'],
            'late' => ($b['late'] ?? \PHP_INT_MAX) <=> ($a['late'] ?? \PHP_INT_MAX),
            default => ($when($a) ?? 0) <=> ($when($b) ?? 0),
        } ?: ($when($a) ?? \PHP_INT_MAX) <=> ($when($b) ?? \PHP_INT_MAX) ?: strcmp($a['label'], $b['label']) ?: strcmp($a['key'], $b['key']));

        return $tasks;
    }
}
