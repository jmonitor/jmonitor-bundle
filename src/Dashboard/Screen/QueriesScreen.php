<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\EntryPointKey;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\ActivitySourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\StorageScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestLine;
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

final class QueriesScreen implements StorageScreenInterface, ActivitySourceInterface
{
    private const LIMIT = 50;
    private const UNAVAILABLE_TEXT = '(query text unavailable)';
    private const NONE = 'No query';
    private const OTHER_QUERIES = 'Other queries';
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

    public function digestTitle(): string
    {
        return $this->label();
    }

    public function heading(): string
    {
        return 'SQL queries run through Doctrine DBAL';
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function sorts(): array
    {
        return array_fill_keys(array_keys(self::SORTS), 'desc');
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction): ScreenView
    {
        [$metric, $field] = self::SORTS[$sort] ?? self::SORTS['total'];
        $descending = $direction !== 'asc';
        $report = $reader->read(new ReportQuery($period, $now, Family::Query, $metric, $field, $descending, self::LIMIT, Metric::QUERY_DURATION));

        if ($report->rows === [] && $report->other === null) {
            return new ScreenView([self::queriesTable([], 0)], emptyState: [
                'title' => 'No queries recorded yet',
                'text' => 'SQL queries run through Doctrine DBAL show up here within a few seconds.',
            ]);
        }

        $raised = $this->checks->raised($reader, $period, $now);
        $repeats = null;
        $texts = [];

        if ($raised->has(self::REPEATED)) {
            $repeats = $reader->read(RepeatedQueriesCheck::query($period, $now));
            $texts = self::sqlTexts($reader, $repeats);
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

    public function digest(DigestContext $context): Digest
    {
        $report = self::digestReport($context);

        if ($report->rows === [] && $report->other === null) {
            return new Digest($this->id(), $this->digestTitle(), $context->tone($this->id()), [], empty: true, none: self::NONE);
        }

        $repeats = $context->repeats();
        $repeated = $repeats === null ? [] : array_fill_keys(array_values(self::sqlTexts($context->reader, $repeats)), true);
        $queries = array_map(static fn(ReportRow $row): array => [
            'row' => $row,
            'slow' => $row->count(Metric::QUERY_SLOW),
            'nPlusOne' => $row->label !== null && isset($repeated[$row->label]),
            'total' => $row->sum(Metric::QUERY_DURATION),
        ], $report->rows);

        usort($queries, static fn(array $a, array $b): int
            => [$b['slow'], $b['nPlusOne'], $b['total']] <=> [$a['slow'], $a['nPlusOne'], $a['total']] ?: strcmp($a['row']->hash, $b['row']->hash));

        $line = static fn(Cell $name, array $query): DigestLine => DigestLine::of($name, self::tags($query['slow'], $query['nPlusOne']), Format::duration($query['total']), 'total');
        $lines = array_map(static fn(array $query): DigestLine => $line(self::sqlCell($query['row']->label), $query), \array_slice($queries, 0, Digest::MAX_LINES));

        if ($lines === [] && $report->other !== null) {
            $lines = [$line(new Cell(self::OTHER_QUERIES), ['slow' => $report->other->count(Metric::QUERY_SLOW), 'nPlusOne' => false, 'total' => $report->other->sum(Metric::QUERY_DURATION)])];
        }

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            $context->tone($this->id()),
            [],
            $lines,
            alerts: $context->alerts($this->id(), $this->label(), $this->tiles($report, $repeats === null ? 0 : RepeatedQueriesCheck::count($repeats))),
            none: self::NONE,
        );
    }

    public function activity(DigestContext $context): DigestFigure
    {
        $report = self::digestReport($context);

        return new DigestFigure($this->digestTitle(), Format::number($report->totals[Metric::QUERY_DURATION]->count ?? 0), series: $report->series);
    }

    private static function digestReport(DigestContext $context): Report
    {
        return $context->reader->read(new ReportQuery($context->period, $context->now, Family::Query, Metric::QUERY_DURATION, 'sum', true, Family::Query->cap(), Metric::QUERY_DURATION));
    }

    /** @return list<Tile> */
    private function tiles(Report $report, int $repeated): array
    {
        return [
            new Tile('Queries', Format::number($report->totals[Metric::QUERY_DURATION]->count ?? 0), series: $report->series),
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
            check: $this->checks->line($check, $count),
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
        ], $rows, $remaining, 'query', 'queries', wide: true);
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

        return new Row($row->hash, [
            'sql' => $other ? new Cell(self::OTHER_QUERIES) : self::sqlCell($row->label),
            'executions' => new Cell(Format::number($executions)),
            'total' => Cell::bar(Format::duration($total), $largest > 0 ? $total / $largest : 0.0),
            'avg' => new Cell(Format::duration($executions === 0 ? 0 : $total / $executions)),
            'max' => new Cell(Format::duration($row->max(Metric::QUERY_DURATION)), $slow > 0 ? 'warn' : null),
            'problems' => Cell::tags(self::tags($slow, $nPlusOne)),
        ], [
            'data-jm-query' => $row->hash,
            'data-jm-executions' => (string) $executions,
        ], $other);
    }

    /** @return list<Tag> */
    private static function tags(int $slow, bool $nPlusOne): array
    {
        $tags = [];
        if ($slow > 0) {
            $tags[] = new Tag(Format::number($slow) . ' slow', 'warn');
        }
        if ($nPlusOne) {
            $tags[] = new Tag('N+1', 'warn', table: self::REPEATED_TABLE);
        }

        return $tags;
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
        ], $rows, max(0, $report->keyCount - \count($report->rows)), 'query', 'queries', wide: true);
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
