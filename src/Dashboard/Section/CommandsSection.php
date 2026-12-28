<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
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
 * The average duration is -1 for a command that did not run in the period, which sorts it below every one that did.
 *
 * @phpstan-type Command array{row: ReportRow, runs: int, avg: float, max: float, failed: int, last: int}
 */
final class CommandsSection implements SectionInterface, DigestPartInterface
{
    private const LIMIT = 50;
    private const NONE = '—';
    private const OTHER_COMMANDS = 'Other commands';
    private const CHECK = 'commands.failed';
    private const RUNS = 'Runs of bin/console. Those of a scheduled task count under Scheduled tasks, and internal ones such as cache:clear are not recorded.';

    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
        private readonly LastRuns $lastRuns = new LastRuns(),
    ) {}

    public function id(): string
    {
        return 'commands';
    }

    public function title(): string
    {
        return 'Commands';
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function sorts(): array
    {
        return [
            'last' => 'desc',
            'command' => 'asc',
            'runs' => 'desc',
            'avg' => 'desc',
            'max' => 'desc',
            'problems' => 'desc',
        ];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, RaisedChecks $raised): ScreenView
    {
        $report = $reader->read(new ReportQuery($period, $now, Family::Command));

        $commands = self::sorted($this->commands($reader, $period, $now, $report), $sort, $direction);
        $shown = \array_slice($commands, 0, self::LIMIT);
        $other = $report->other === null ? [] : [$this->command($report->other)];
        $failed = $this->checks->isIgnored(self::CHECK) ? [] : [Metric::COMMAND_FAILED => ['bad', 'failed']];
        $pulses = Pulses::read($reader, $period, $now, [Metric::COMMAND_DURATION, ...array_keys($failed)], array_map(static fn(array $command): string => $command['row']->hash, [...$shown, ...$other]));
        $pulse = static fn(array $command): Pulse => $pulses->of([$command['row']->hash], Metric::COMMAND_DURATION, true, ['run', 'runs'], $failed, 'Ran');
        $rows = [
            ...array_map(static fn(array $command): Row => self::row($command, $now, pulse: $pulse($command)), $shown),
            ...array_map(static fn(array $command): Row => self::row($command, $now, true, $pulse($command)), $other),
        ];
        $runs = $report->totals[Metric::COMMAND_DURATION]->count ?? 0;
        $failures = $report->totals[Metric::COMMAND_FAILED]->count ?? 0;

        return new ScreenView(
            tables: [new Table('commands', 'Commands', [
                new Column('command', 'Command', false, 'command'),
                new Column('track', 'Activity', false, scale: $pulses->scale(['bar' => 'Run, by duration', ...($failed === [] ? [] : ['bad' => 'Failed run'])])),
                new Column('runs', 'Runs', sort: 'runs'),
                new Column('avg', 'Avg', sort: 'avg'),
                new Column('max', 'Max', sort: 'max', definition: 'The longest run.'),
                new Column('last', 'Last run', sort: 'last'),
                new Column('split', 'Where the average goes', false, legend: true),
                new Column('problems', 'Problems', false, 'problems'),
            ], $rows, max(0, \count($commands) - self::LIMIT), 'command', titled: false, badge: $runs + $failures === 0 ? null : new ValueBadge(Format::count($runs, 'run') . ($failures > 0 ? ' · ' . Format::number($failures) . ' failed' : ''), hint: self::RUNS), wide: true)],
            tiles: $this->tiles($report),
        );
    }

    public function hasDigest(): bool
    {
        return true;
    }

    public function digestFace(): string
    {
        return DigestFace::LINES;
    }

    public function digestPart(DigestContext $context, string $card): DigestPart
    {
        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::Command));
        $columns = [
            new Column('name', $this->title(), false),
            new Column('last', 'Last run', sort: 'last'),
            new Column('runs', 'Runs', sort: 'runs'),
            new Column('avg', 'Avg', sort: 'avg'),
            new Column('problems', 'Problems', false, 'problems'),
        ];
        $sort = $context->sort($card, $columns, 'problems');
        $commands = self::sorted($this->commands($context->reader, $context->period, $context->now, $report), $sort->sort, $sort->direction);
        $table = DigestTable::of(
            $columns,
            array_map(static fn(array $command): Row => self::digestRow($command, $context->now), $commands),
            $report->other === null ? [] : [self::digestRow($this->command($report->other), $context->now, true)],
            $sort,
            'last',
            followed: false,
        );

        return new DigestPart(
            $table,
            $report->rows === [] && $report->other === null,
            $this->tiles($report),
            new DigestFace($this->digestFace(), array_map(static fn(Row $row): FaceItem => match ($sort->sort) {
                'runs' => FaceItem::of($row, 'name', 'runs', $row->cells['runs']->text === '1' ? 'run' : 'runs'),
                'avg' => FaceItem::of($row, 'name', 'avg'),
                default => FaceItem::of($row, 'name', 'last'),
            }, $table->rows ?? [])),
        );
    }

    /** @param Command $command */
    private static function digestRow(array $command, int $now, bool $other = false): Row
    {
        $cells = self::row($command, $now, $other)->cells;

        return new Row($command['row']->hash, ['name' => $cells['command']] + $cells, muted: $other);
    }

    /** @return list<Command> those of the period, then those that ran before it */
    private function commands(ReaderInterface $reader, Period $period, int $now, Report $report): array
    {
        $commands = [];
        foreach ([...$report->rows, ...$this->lastRuns->read($reader, $period, $now, Family::Command, $report, [Metric::COMMAND_LAST_RUN])->rows] as $row) {
            $commands[$row->hash] ??= $this->command($row);
        }

        return array_values($commands);
    }

    /** @return list<Tag> */
    private static function tags(int $failed): array
    {
        return $failed > 0 ? [new Tag(Format::number($failed) . ' failed', 'bad', 'exceptions')] : [];
    }

    /** @return list<Tile> */
    private function tiles(Report $report): array
    {
        $failed = $report->totals[Metric::COMMAND_FAILED]->count ?? 0;
        $severity = $failed > 0 ? $this->checks->severity(self::CHECK) : null;

        return [
            new Tile('Runs', Format::number($report->totals[Metric::COMMAND_DURATION]->count ?? 0), self::RUNS),
            new Tile(
                'Failed',
                Format::number($failed),
                'Runs that ended with an exit code other than 0.',
                $severity === null ? null : new Tag($severity->label(), $severity->tone()),
                sort: $severity === null ? null : $this->id() . '.problems',
                table: $severity === null ? null : 'commands',
                check: $this->checks->line(self::CHECK, $failed),
            ),
        ];
    }

    /** @return Command */
    private function command(ReportRow $row): array
    {
        $runs = $row->count(Metric::COMMAND_DURATION);

        return [
            'row' => $row,
            'runs' => $runs,
            'avg' => $runs === 0 ? -1.0 : $row->sum(Metric::COMMAND_DURATION) / $runs,
            'max' => $row->max(Metric::COMMAND_DURATION),
            'failed' => $this->checks->isIgnored(self::CHECK) ? 0 : $row->count(Metric::COMMAND_FAILED),
            'last' => (int) $row->max(Metric::COMMAND_LAST_RUN),
        ];
    }

    /** @param Command $command */
    private static function row(array $command, int $now, bool $other = false, ?Pulse $pulse = null): Row
    {
        $row = $command['row'];
        $runs = $command['runs'];
        $none = new Cell(self::NONE, 'zero');

        return new Row($row->hash, [
            'command' => $other ? new Cell(self::OTHER_COMMANDS) : new Cell($row->key, kind: 'code'),
            ...($pulse === null ? [] : ['track' => Cell::pulse($pulse)]),
            'runs' => new Cell(Format::number($runs), $runs === 0 ? 'zero' : null),
            'avg' => $runs === 0 ? $none : new Cell(Format::duration($command['avg'])),
            'max' => $runs === 0 ? $none : new Cell(Format::duration($command['max'])),
            'last' => $command['last'] === 0 ? $none : new Cell(Format::ago($command['last'], $now)),
            'split' => $runs === 0 ? new Cell('') : Cell::averageSplit($command['avg'], $row->sum(Metric::COMMAND_SQL_TIME) / $runs, $row->sum(Metric::COMMAND_HTTP_TIME) / $runs),
            'problems' => Cell::tags(self::tags($command['failed'])),
        ], [
            'data-jm-command' => $row->key,
            'data-jm-runs' => (string) $runs,
        ], $other);
    }

    /**
     * @param list<Command> $commands
     *
     * @return list<Command>
     */
    private static function sorted(array $commands, string $sort, string $direction): array
    {
        $sign = $direction === 'asc' ? 1 : -1;

        usort($commands, static fn(array $a, array $b): int => $sign * match ($sort) {
            'command' => strcmp($a['row']->key, $b['row']->key),
            'runs', 'avg', 'max' => $a[$sort] <=> $b[$sort],
            'problems' => $a['failed'] <=> $b['failed'],
            default => $a['last'] <=> $b['last'],
        } ?: $b['last'] <=> $a['last'] ?: strcmp($a['row']->key, $b['row']->key));

        return $commands;
    }
}
