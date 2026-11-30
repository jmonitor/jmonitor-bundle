<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\EntryPointKey;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\Space;
use Jmonitor\JmonitorBundle\Dashboard\StorageScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;

final class QueriesScreen implements StorageScreenInterface
{
    private const LIMIT = 100;
    private const UNAVAILABLE_TEXT = '(query text unavailable)';
    private const SLOW = 'queries.slow';
    private const REPEATED = 'queries.repeated';
    private const REPEATED_TABLE = 'nplus1';

    /** @var array<string, array{string, 'count'|'sum'|'max'|'avg'}> sort id => sort metric and field */
    private const SORTS = [
        'total' => [Metric::QUERY_DURATION, 'sum'],
        'count' => [Metric::QUERY_DURATION, 'count'],
        'avg' => [Metric::QUERY_DURATION, 'avg'],
        'max' => [Metric::QUERY_DURATION, 'max'],
        'problems' => [Metric::QUERY_SLOW, 'count'],
    ];

    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
        private readonly int $slowThresholdMs,
        private readonly int $nPlusOneThreshold,
    ) {}

    public function id(): string
    {
        return 'queries';
    }

    public function label(): string
    {
        return 'Queries';
    }

    public function heading(): string
    {
        return 'SQL queries run through Doctrine DBAL';
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function space(): Space
    {
        return Space::Application;
    }

    public function sorts(): array
    {
        return array_fill_keys(array_keys(self::SORTS), 'desc');
    }

    public function emptyState(): array
    {
        return [
            'title' => 'No queries recorded yet',
            'text' => 'SQL queries run through Doctrine DBAL show up here within a few seconds.',
        ];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction): ScreenView
    {
        [$metric, $field] = self::SORTS[$sort] ?? self::SORTS['total'];
        $descending = $direction !== 'asc';
        $report = $reader->read(new ReportQuery($period, $now, Family::Query, $metric, $field, $descending, self::LIMIT, Metric::QUERY_DURATION));

        if ($report->rows === [] && $report->other === null) {
            return new ScreenView([], [self::queriesTable([], 0)]);
        }

        $raised = $this->checks->raised($reader, $period, $now);
        $repeats = null;
        $texts = [];

        if ($raised->has(self::REPEATED)) {
            $query = $this->checks->query(self::REPEATED, $period, $now);

            if ($query !== null) {
                $repeats = $reader->read($query);
                $texts = self::sqlTexts($reader, $repeats);
            }
        }

        $tables = [self::queriesTable(self::queryRows($report, array_fill_keys(array_values($texts), true)), max(0, $report->keyCount - \count($report->rows)))];
        $repeatedTable = $repeats === null ? null : self::repeatedQueries($repeats, $texts);
        if ($repeatedTable !== null && $repeatedTable->rows !== []) {
            $tables[] = $repeatedTable;
        }

        return new ScreenView(
            tables: $tables,
            raised: $raised,
            tiles: $this->tiles($report, $repeats === null ? 0 : RepeatedQueriesCheck::count($repeats)),
        );
    }

    /** @return list<Tile> */
    private function tiles(Report $report, int $repeated): array
    {
        return [
            new Tile('Queries', Format::number($report->totals[Metric::QUERY_DURATION]->count ?? 0), series: $report->series, namesPage: true),
            new Tile('SQL time', Format::duration($report->totals[Metric::QUERY_DURATION]->sum ?? 0), 'Time your code spent waiting for the database.'),
            $this->problem('Slow queries', $report->totals[Metric::QUERY_SLOW]->count ?? 0, Format::duration($this->slowThresholdMs) . ' or more.', self::SLOW, sort: 'problems'),
            $this->problem('Repeated queries', $repeated, 'The same SELECT ' . $this->nPlusOneThreshold . ' times or more in one request, command, message or task.', self::REPEATED, table: self::REPEATED_TABLE),
        ];
    }

    private function problem(string $label, int $count, string $definition, string $check, ?string $sort = null, ?string $table = null): Tile
    {
        $severity = $count > 0 ? $this->checks->severity($check) : null;

        return new Tile(
            $label,
            Format::number($count),
            $definition,
            $severity === null ? null : new Tag($severity->label(), $severity->tone()),
            sort: $severity === null ? null : $sort,
            table: $severity === null ? null : $table,
        );
    }

    /** @param list<Row> $rows */
    private static function queriesTable(array $rows, int $remaining): Table
    {
        return new Table('queries', 'Queries', [
            new Column('sql', 'Query', false),
            new Column('executions', 'Executions', sort: 'count'),
            new Column('total', 'Total time', sort: 'total', definition: 'Executions × average.'),
            new Column('avg', 'Avg', sort: 'avg'),
            new Column('max', 'Max', sort: 'max'),
            new Column('problems', 'Problems', false, 'problems'),
        ], $rows, $remaining, 'query', 'queries', titled: false);
    }

    /**
     * @param array<string, true> $repeated the SQL texts of the repeated queries
     *
     * @return list<Row>
     */
    private static function queryRows(Report $report, array $repeated): array
    {
        $shown = $report->other === null ? $report->rows : [...$report->rows, $report->other];
        $largest = max(array_map(static fn(ReportRow $row): float => $row->sum(Metric::QUERY_DURATION), $shown));

        $rows = array_map(static fn(ReportRow $row): Row => self::queryRow($row, $largest, false, $row->label !== null && isset($repeated[$row->label])), $report->rows);
        if ($report->other !== null) {
            $rows[] = self::queryRow($report->other, $largest, true, false);
        }

        return $rows;
    }

    private static function queryRow(ReportRow $row, float $largest, bool $other, bool $nPlusOne): Row
    {
        $executions = $row->count(Metric::QUERY_DURATION);
        $total = $row->sum(Metric::QUERY_DURATION);
        $slow = $row->count(Metric::QUERY_SLOW);

        $tags = [];
        if ($slow > 0) {
            $tags[] = new Tag(Format::number($slow) . ' slow', 'warn');
        }
        if ($nPlusOne) {
            $tags[] = new Tag('N+1', 'warn', table: self::REPEATED_TABLE);
        }

        return new Row($row->hash, [
            'sql' => $other ? new Cell('Other queries') : self::sqlCell($row->label),
            'executions' => new Cell(Format::number($executions)),
            'total' => Cell::bar(Format::duration($total), $largest > 0 ? $total / $largest : 0.0),
            'avg' => new Cell(Format::duration($executions === 0 ? 0 : $total / $executions)),
            'max' => new Cell(Format::duration($row->max(Metric::QUERY_DURATION)), $slow > 0 ? 'warn' : null),
            'problems' => Cell::tags($tags),
        ], [
            'data-jm-query' => $row->hash,
            'data-jm-executions' => (string) $executions,
        ], $other);
    }

    /** @return array<string, string> query id => SQL text, for the repeated queries whose text is stored */
    private static function sqlTexts(ReaderInterface $reader, Report $repeats): array
    {
        $ids = [];
        foreach ($repeats->rows as $row) {
            $key = EntryPointKey::parse($row->key);
            if ($key !== null) {
                $ids[] = $key->subject;
            }
        }

        return $ids === [] ? [] : $reader->labels(array_values(array_unique($ids)));
    }

    /** @param array<string, string> $texts query id => SQL text */
    private static function repeatedQueries(Report $report, array $texts): Table
    {
        $rows = [];
        foreach ($report->rows as $row) {
            $key = EntryPointKey::parse($row->key);
            if ($key === null) {
                continue;
            }

            $rows[] = self::repeatedRow($row, $key->unitType === Entry::TYPE_TASK ? (TaskKey::parse($key->unitKey)->label ?? $key->unitKey) : $key->unitKey, [
                'where' => Cell::entryPoint($key->unitType, $key->unitKey),
                'sql' => self::sqlCell($texts[$key->subject] ?? null),
            ]);
        }
        if ($report->other !== null) {
            $rows[] = self::repeatedRow($report->other, Aggregator::OTHER, ['where' => new Cell('Other repeated queries')], true);
        }

        return new Table(self::REPEATED_TABLE, 'Repeated queries (N+1)', [
            new Column('where', 'Where', false),
            new Column('sql', 'Query', false),
            new Column('calls', 'Calls', definition: 'Requests, commands, messages or tasks that repeated it.'),
            new Column('repeats', 'Repeats', definition: 'Executions in one call, on average.'),
            new Column('total', 'Total time'),
        ], $rows, max(0, $report->keyCount - \count($report->rows)), 'query', 'queries', counted: false);
    }

    /** @param array<string, Cell> $cells */
    private static function repeatedRow(ReportRow $row, string $entryPoint, array $cells, bool $other = false): Row
    {
        $calls = $row->count(Metric::NPLUS1_CALLS);

        return new Row($row->hash, $cells + [
            'calls' => new Cell(Format::number($calls)),
            'repeats' => new Cell(Format::number($calls === 0 ? 0 : $row->sum(Metric::NPLUS1_CALLS) / $calls, 1)),
            'total' => new Cell(Format::duration($row->sum(Metric::NPLUS1_DURATION))),
        ], [
            'data-jm-nplus1' => $entryPoint,
            'data-jm-repeats-max' => (string) (int) $row->max(Metric::NPLUS1_CALLS),
        ], $other);
    }

    private static function sqlCell(?string $sql): Cell
    {
        return $sql === null ? new Cell(self::UNAVAILABLE_TEXT, 'zero') : new Cell($sql, kind: 'sql');
    }
}
