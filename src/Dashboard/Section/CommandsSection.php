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
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * @phpstan-type Command array{row: ReportRow, runs: int, avg: float, max: float, failed: int, last: int}
 */
final class CommandsSection implements SectionInterface, DigestPartInterface
{
    private const LIMIT = 50;
    private const OTHER_COMMANDS = 'Other commands';
    private const CHECK = 'commands.failed';

    /** @var array<string, string> the label of a tile => the one of its figure on the card */
    private const FIGURES = ['Runs' => 'Command runs', 'Failed' => 'Failed'];

    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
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

        $commands = self::sorted(array_map(self::command(...), $report->rows), $sort, $direction);
        $rows = array_map(static fn(array $command): Row => self::row($command, $now), \array_slice($commands, 0, self::LIMIT));
        if ($report->other !== null) {
            $rows[] = self::row(self::command($report->other), $now, true);
        }

        return new ScreenView(
            tables: [new Table('commands', 'Commands', [
                new Column('command', 'Command', false, 'command'),
                new Column('runs', 'Runs', sort: 'runs'),
                new Column('avg', 'Avg', sort: 'avg'),
                new Column('max', 'Max', sort: 'max', definition: 'The longest run.'),
                new Column('last', 'Last run', sort: 'last'),
                new Column('split', 'Where the average goes', false, legend: true),
                new Column('problems', 'Problems', false, 'problems'),
            ], $rows, max(0, \count($commands) - self::LIMIT), 'command', titled: false, wide: true)],
            tiles: $this->tiles($report),
        );
    }

    public function digestFigures(): array
    {
        return array_values(self::FIGURES);
    }

    public function digestPart(DigestContext $context): DigestPart
    {
        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::Command));
        $tiles = $this->tiles($report);

        return new DigestPart(
            array_map(static fn(string $tile, string $label): DigestFigure => DigestFigure::ofTile($tiles, $tile, $label), array_keys(self::FIGURES), array_values(self::FIGURES)),
            array_map(static fn(ReportRow $row): DigestRun => self::run($row), $report->rows),
            $report->other === null ? null : self::run($report->other, true),
            $report->rows === [] && $report->other === null,
            $tiles,
        );
    }

    private static function run(ReportRow $row, bool $other = false): DigestRun
    {
        $command = self::command($row);

        return new DigestRun(
            $row->hash,
            $other ? new Cell(self::OTHER_COMMANDS) : Cell::entryPoint(Entry::TYPE_COMMAND, $row->key),
            $command['runs'],
            $command['avg'],
            self::tags($command['failed']),
            $command['failed'],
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
        $failed = $report->totals[Metric::COMMAND_FAILED]->count ?? 0;
        $severity = $failed > 0 ? $this->checks->severity(self::CHECK) : null;

        return [
            new Tile('Runs', Format::number($report->totals[Metric::COMMAND_DURATION]->count ?? 0), 'Runs of bin/console. Internal commands such as cache:clear and messenger:consume are not recorded.'),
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
    private static function command(ReportRow $row): array
    {
        $runs = $row->count(Metric::COMMAND_DURATION);

        return [
            'row' => $row,
            'runs' => $runs,
            'avg' => $runs === 0 ? 0.0 : $row->sum(Metric::COMMAND_DURATION) / $runs,
            'max' => $row->max(Metric::COMMAND_DURATION),
            'failed' => $row->count(Metric::COMMAND_FAILED),
            'last' => (int) $row->max(Metric::COMMAND_LAST_RUN),
        ];
    }

    /** @param Command $command */
    private static function row(array $command, int $now, bool $other = false): Row
    {
        $row = $command['row'];
        $runs = $command['runs'];

        return new Row($row->hash, [
            'command' => $other ? new Cell(self::OTHER_COMMANDS) : new Cell($row->key, kind: 'code'),
            'runs' => new Cell(Format::number($runs)),
            'avg' => new Cell(Format::duration($command['avg'])),
            'max' => new Cell(Format::duration($command['max'])),
            'last' => new Cell(Format::ago($command['last'], $now)),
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
        } ?: strcmp($a['row']->key, $b['row']->key));

        return $commands;
    }
}
