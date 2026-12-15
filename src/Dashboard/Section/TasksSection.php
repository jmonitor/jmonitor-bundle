<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTask;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * The average duration is -1 for a task that never ran, which sorts it below every task that did.
 *
 * @phpstan-type Task array{key: string, label: string, trigger: ?string, next: ?int, runs: int, total: float, avg: float, failed: int, last: int, lastFailed: int}
 */
final class TasksSection implements SectionInterface, DigestPartInterface
{
    private const LIMIT = 50;
    private const NONE = '—';
    private const OTHER_TASKS = 'Other tasks';
    private const CHECK = 'tasks.failed';

    /** @var array<string, string> the label of a tile => the one of its figure on the card */
    private const FIGURES = ['Runs' => 'Task runs', 'Failed' => 'Failed'];

    public function __construct(
        private readonly bool $available,
        private readonly DeclaredTasks $declared,
        private readonly ApplicationChecks $checks,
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
        ];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, RaisedChecks $raised): ScreenView
    {
        $report = $reader->read(new ReportQuery($period, $now, Family::Task));

        $tasks = [];
        foreach ($this->declared->all($now) as $task) {
            $identity = (new TaskKey($task->schedule, $task->id, $task->label, $task->trigger))->identity();
            $tasks[$identity] = self::declaredTask($identity, $task);
        }

        $tasks = self::sorted(array_values(self::withRows($tasks, $report->rows)), $sort, $direction);
        $rows = array_map(static fn(array $task): Row => self::row($task, $now), \array_slice($tasks, 0, self::LIMIT));
        if ($report->other !== null) {
            $rows[] = self::row(self::ranTask($report->other->hash, $report->other, null), $now, true);
        }

        return new ScreenView(
            tables: [new Table('tasks', 'Tasks', [
                new Column('task', 'Task', false, 'task'),
                new Column('schedule', 'Schedule', false),
                new Column('next', 'Next run', sort: 'next'),
                new Column('last', 'Last run', sort: 'last'),
                new Column('runs', 'Runs', sort: 'runs', definition: 'Runs in the period. A daily task can show 0 over one hour.'),
                new Column('avg', 'Avg', sort: 'avg'),
                new Column('problems', 'Problems', false, 'problems'),
            ], $rows, max(0, \count($tasks) - self::LIMIT), 'task', titled: false, wide: true)],
            tiles: $this->tiles($report),
        );
    }

    public function digestFigures(): array
    {
        return array_values(self::FIGURES);
    }

    public function digestPart(DigestContext $context): DigestPart
    {
        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::Task));
        $tiles = $this->tiles($report);

        return new DigestPart(
            array_map(static fn(string $tile, string $label): DigestFigure => DigestFigure::ofTile($tiles, $tile, $label), array_keys(self::FIGURES), array_values(self::FIGURES)),
            array_map(static fn(array $task): DigestRun => self::run($task), array_values(self::withRows([], $report->rows))),
            $report->other === null ? null : self::run(self::ranTask($report->other->hash, $report->other, null), true),
            $report->rows === [] && $report->other === null,
            $tiles,
        );
    }

    /** @param Task $task */
    private static function run(array $task, bool $other = false): DigestRun
    {
        return new DigestRun(
            $task['key'],
            $other ? new Cell(self::OTHER_TASKS) : new Cell($task['label'], kind: 'route', data: ['method' => 'TASK']),
            $task['runs'],
            $task['avg'],
            self::tags($task['failed']),
            $task['failed'],
        );
    }

    /** @return list<Tag> */
    private static function tags(int $failed): array
    {
        return $failed > 0 ? [new Tag(Format::number($failed) . ' failed', 'bad', 'exceptions')] : [];
    }

    /** @return list<Tile> */
    private function tiles(Report $report): array
    {
        $failed = $report->totals[Metric::TASK_FAILED]->count ?? 0;
        $severity = $failed > 0 ? $this->checks->severity(self::CHECK) : null;

        return [
            new Tile('Runs', Format::number($report->totals[Metric::TASK_DURATION]->count ?? 0), 'Runs started by the schedule.'),
            new Tile(
                'Failed',
                Format::number($failed),
                'Runs whose task threw.',
                $severity === null ? null : new Tag($severity->label(), $severity->tone()),
                sort: $severity === null ? null : $this->id() . '.problems',
                table: $severity === null ? null : 'tasks',
                check: $this->checks->line(self::CHECK, $failed),
            ),
        ];
    }

    /** @return Task */
    private static function declaredTask(string $identity, DeclaredTask $task): array
    {
        return [
            'key' => hash('xxh128', $identity),
            'label' => $task->label,
            'trigger' => $task->trigger,
            'next' => $task->nextRun,
            'runs' => 0,
            'total' => 0.0,
            'avg' => -1.0,
            'failed' => 0,
            'last' => 0,
            'lastFailed' => 0,
        ];
    }

    /**
     * @param array<string, Task> $tasks
     * @param list<ReportRow>     $rows
     *
     * @return array<string, Task> by identity, the rows of one task merged
     */
    private static function withRows(array $tasks, array $rows): array
    {
        foreach ($rows as $row) {
            $key = TaskKey::parse($row->key);
            $identity = $key?->identity() ?? $row->key;
            $ran = self::ranTask($key === null ? $row->hash : hash('xxh128', $identity), $row, $key);
            $tasks[$identity] = isset($tasks[$identity]) ? self::withRuns($tasks[$identity], $ran) : $ran;
        }

        return $tasks;
    }

    /** @return Task */
    private static function ranTask(string $rowKey, ReportRow $row, ?TaskKey $key): array
    {
        $runs = $row->count(Metric::TASK_DURATION);
        $total = $row->sum(Metric::TASK_DURATION);

        return [
            'key' => $rowKey,
            'label' => $key->label ?? $row->key,
            'trigger' => $key?->trigger,
            'next' => null,
            'runs' => $runs,
            'total' => $total,
            'avg' => $runs === 0 ? -1.0 : $total / $runs,
            'failed' => $row->count(Metric::TASK_FAILED),
            'last' => (int) $row->max(Metric::TASK_LAST_RUN),
            'lastFailed' => (int) $row->max(Metric::TASK_FAILED),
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
        ] + $task;
    }

    /** @param Task $task */
    private static function row(array $task, int $now, bool $other = false): Row
    {
        $ran = $task['runs'] > 0;
        $none = new Cell(self::NONE, 'zero');
        $lastFailed = $task['failed'] > 0 && $task['lastFailed'] >= $task['last'];

        return new Row($task['key'], [
            'task' => $other ? new Cell(self::OTHER_TASKS) : new Cell($task['label'], kind: 'code'),
            'schedule' => $task['trigger'] === null ? $none : new Cell($task['trigger']),
            'next' => $task['next'] === null ? $none : new Cell(Format::in($task['next'], $now)),
            'last' => match (true) {
                !$ran => $none,
                $lastFailed => new Cell(Format::ago($task['last'], $now) . ' · failed', 'bad'),
                default => new Cell(Format::ago($task['last'], $now)),
            },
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

        usort($tasks, static fn(array $a, array $b): int => $sign * match ($sort) {
            'task' => strcmp($a['label'], $b['label']),
            'last', 'runs', 'avg' => $a[$sort] <=> $b[$sort],
            'problems' => $a['failed'] <=> $b['failed'],
            default => ($a['next'] ?? \PHP_INT_MAX) <=> ($b['next'] ?? \PHP_INT_MAX),
        } ?: strcmp($a['label'], $b['label']) ?: strcmp($a['key'], $b['key']));

        return $tasks;
    }
}
