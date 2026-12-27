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
use Jmonitor\JmonitorBundle\Dashboard\CurveSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\ExpandingScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\Fold;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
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

final class QueriesScreen implements ExpandingScreenInterface, CurveSourceInterface
{
    public const LIMIT = 50;
    private const FOLDED = 5;
    private const UNAVAILABLE_TEXT = '(query text unavailable)';
    private const OTHER_QUERIES = 'Other queries';
    private const SLOW = 'queries.slow';
    private const REPEATED = 'queries.repeated';
    private const REPEATED_TABLE = 'nplus1';
    private const SLOW_TABLE = 'slow';
    private const PROBLEMS = 'problems';
    private const RESTING = 'total';
    private const TOTAL = 'Runs × average.';

    /** @var array<string, array{string, 'count'|'sum'|'max'|'avg'}> sort id => sort metric and field */
    private const SORTS = [
        self::PROBLEMS => [Metric::QUERY_SLOW, 'count'],
        self::RESTING => [Metric::QUERY_DURATION, 'sum'],
        'count' => [Metric::QUERY_DURATION, 'count'],
        'avg' => [Metric::QUERY_DURATION, 'avg'],
        'max' => [Metric::QUERY_DURATION, 'max'],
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

    public function digestFigures(): array
    {
        return [[$this->digestTitle()]];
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

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, array $hidden = [], array $whole = []): ScreenView
    {
        $raised = $this->checks->raised($reader, $period, $now);
        $repeats = $raised->found(self::REPEATED) ? $reader->read(RepeatedQueriesCheck::query($period, $now)) : null;
        $texts = $repeats === null ? [] : RepeatedQueriesCheck::texts($reader, $repeats);
        $tagged = $raised->has(self::REPEATED) ? $texts : [];
        $report = $reader->read($this->query($period, $now, $sort, $direction !== 'asc', self::LIMIT, $tagged));

        if ($report->rows === [] && $report->other === null) {
            return new ScreenView([self::queriesTable([], 0)], raised: $raised, emptyState: [
                'title' => 'No queries recorded yet',
                'text' => 'SQL queries run through Doctrine DBAL show up here within a few seconds.',
            ]);
        }

        $largest = max(array_map(static fn(ReportRow $row): float => $row->sum(Metric::QUERY_DURATION), $report->other === null ? $report->rows : [...$report->rows, $report->other]));
        $listed = array_map(fn(ReportRow $row): Row => $this->queryRow($row, $largest, false, self::isRepeated($row, $tagged)), $report->rows);
        $repeated = $repeats === null ? 0 : RepeatedQueriesCheck::count($repeats);
        $hidden = array_values(array_intersect(QueriesDetail::statements(), $hidden));
        $whole = array_values(array_intersect([self::SLOW_TABLE, self::REPEATED_TABLE], $whole));
        [$slowest, $otherSlow] = $this->slowest($reader, $report, $period, $now, $sort, $direction);

        return new ScreenView(
            tables: [self::queriesTable($report->other === null ? $listed : [...$listed, $this->queryRow($report->other, $largest, true, false)], max(0, $report->keyCount - \count($report->rows)))],
            raised: $raised,
            tiles: $this->tiles($report, $repeated),
            sort: $sort === self::PROBLEMS && !Row::anyTagged($listed) ? self::RESTING : null,
            detail: (new QueriesDetail($this->slowThresholdMs, $this->nPlusOneThreshold))->rows(
                $reader,
                $report,
                $repeats,
                $reader->timeline($period, $now, QueriesDetail::metrics()),
                $period,
                $now,
                $hidden,
                $this->mark(self::SLOW, $report->totals[Metric::QUERY_SLOW]->count ?? 0),
                $this->mark(self::REPEATED, $repeated),
                Format::number(\count($slowest)) . ($otherSlow !== null || \count($slowest) >= self::LIMIT ? '+' : ''),
                $this->slowQueries($slowest, $otherSlow, $whole),
                $repeats === null ? null : self::repeatedQueries($repeats, $texts, $whole),
            ),
            query: array_filter([self::PARAMETER => implode(',', $hidden), self::WHOLE => implode(',', $whole)], static fn(string $listed): bool => $listed !== ''),
        );
    }

    public function digest(DigestContext $context): Digest
    {
        $sort = $context->sort($this->id(), self::cardColumns(), self::PROBLEMS);
        $report = $context->reader->read($this->query($context->period, $context->now, $sort->sort, $sort->isDescending(), Digest::MAX_LINES, $context->repeatedQueries()));
        $figures = [[DigestFigure::curved($this->digestTitle(), $report->totals[Metric::QUERY_DURATION]->count ?? 0, $report->series)]];

        if ($report->rows === [] && $report->other === null) {
            return new Digest($this->id(), $this->digestTitle(), $context->tone($this->id()), $figures, empty: true);
        }

        $repeats = $context->repeats();
        $tiles = $this->tiles($report, $repeats === null ? 0 : RepeatedQueriesCheck::count($repeats));

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            $context->tone($this->id()),
            $figures,
            alerts: $context->alerts($this->id(), $this->label(), $tiles),
            table: DigestTable::of(
                self::cardColumns(),
                array_map(fn(ReportRow $row): Row => $this->queryRow($row, 0.0, false, self::isRepeated($row, $context->repeatedQueries())), $report->rows),
                $report->other === null ? [] : [$this->queryRow($report->other, 0.0, true, false)],
                $sort,
                self::RESTING,
            ),
            far: DigestFigure::ofTile($tiles, 'SQL time')->value . ' in SQL',
        );
    }

    /** @param array<string, string> $repeated query id => SQL text of the repeated queries, after the slow ones in the order of the problems */
    private function query(Period $period, int $now, string $sort, bool $descending, int $limit, array $repeated): ReportQuery
    {
        $sort = isset(self::SORTS[$sort]) ? $sort : self::PROBLEMS;
        [$metric, $field] = self::SORTS[$sort];

        if ($sort === self::PROBLEMS && $this->checks->isIgnored(self::SLOW)) {
            // no query has this metric: the repeated ones come first, then the resting order
            $metric = Metric::NPLUS1_CALLS;
        }

        return new ReportQuery(
            $period,
            $now,
            Family::Query,
            $metric,
            $field,
            $descending,
            $limit,
            Metric::QUERY_DURATION,
            marked: $sort === self::PROBLEMS ? array_map('strval', array_keys($repeated)) : [],
            tie: self::SORTS[self::RESTING],
        );
    }

    /** @return list<Column> */
    private static function cardColumns(): array
    {
        return [
            new Column('sql', 'Query', false),
            new Column('executions', 'Runs', sort: 'count'),
            new Column('avg', 'Avg', sort: 'avg', yieldsTo: 'total'),
            new Column('total', 'Total', sort: 'total', definition: self::TOTAL),
            new Column('problems', 'Problems', false, self::PROBLEMS),
        ];
    }

    /** @return list<Tile> */
    private function tiles(Report $report, int $repeated): array
    {
        return [
            new Tile('Queries', Format::number($report->totals[Metric::QUERY_DURATION]->count ?? 0), series: $report->series),
            new Tile('SQL time', Format::duration($report->totals[Metric::QUERY_DURATION]->sum ?? 0), 'Time your code spent waiting for the database.'),
            $this->problem('Slow queries', $report->totals[Metric::QUERY_SLOW]->count ?? 0, Format::duration($this->slowThresholdMs) . ' or more.', self::SLOW, self::SLOW_TABLE),
            $this->problem('Repeated queries', $repeated, 'The same SELECT ' . $this->nPlusOneThreshold . ' times or more in one request, command, message or task.', self::REPEATED, self::REPEATED_TABLE),
        ];
    }

    private function problem(string $label, int $count, string $definition, string $check, string $table): Tile
    {
        $severity = $count > 0 ? $this->checks->severity($check) : null;

        return new Tile(
            $label,
            Format::number($count),
            $definition,
            $severity === null ? null : new Tag($severity->label(), $severity->tone()),
            table: $severity === null ? null : $table,
            check: $this->checks->line($check, $count),
        );
    }

    private function mark(string $check, int $count): ?Mark
    {
        $severity = $count > 0 ? $this->checks->severity($check) : null;

        return $severity === null ? null : new Mark($severity->tone(), $severity->label());
    }

    /**
     * @param Report $report the queries as the screen lists them
     *
     * @return array{list<ReportRow>, ?ReportRow} the queries that were slow at least once, the one slow the most often first, then the row of those not tracked one by one when it was
     */
    private function slowest(ReaderInterface $reader, Report $report, Period $period, int $now, string $sort, string $direction): array
    {
        if (($report->totals[Metric::QUERY_SLOW]->count ?? 0) <= 0) {
            return [[], null];
        }

        if ($sort !== self::PROBLEMS || $direction === 'asc' || $this->checks->isIgnored(self::SLOW)) {
            $report = $reader->read(new ReportQuery($period, $now, Family::Query, Metric::QUERY_SLOW, 'count', true, self::LIMIT, tie: self::SORTS[self::RESTING]));
        }

        return [
            array_values(array_filter($report->rows, static fn(ReportRow $row): bool => $row->count(Metric::QUERY_SLOW) > 0)),
            $report->other !== null && $report->other->count(Metric::QUERY_SLOW) > 0 ? $report->other : null,
        ];
    }

    /**
     * @param list<ReportRow> $slowest
     * @param ?ReportRow      $other   the queries not tracked one by one, when some were slow
     * @param list<string>    $whole   the tables shown whole
     */
    private function slowQueries(array $slowest, ?ReportRow $other, array $whole): ?Table
    {
        $listed = $other === null ? $slowest : [...$slowest, $other];
        if ($listed === []) {
            return null;
        }

        $most = max(array_map(static fn(ReportRow $row): int => $row->count(Metric::QUERY_SLOW), $listed));
        $rows = [];

        foreach ($listed as $row) {
            $executions = $row->count(Metric::QUERY_DURATION);
            $slow = $row->count(Metric::QUERY_SLOW);
            $rows[] = new Row($row->hash, [
                'sql' => $row === $other ? new Cell(self::OTHER_QUERIES) : self::sqlCell($row->label),
                'slow' => Cell::bar(Format::number($slow), $slow / $most),
                'executions' => new Cell(Format::number($executions)),
                'avg' => new Cell(Format::duration($executions === 0 ? 0 : $row->sum(Metric::QUERY_DURATION) / $executions)),
                'max' => new Cell(Format::duration($row->max(Metric::QUERY_DURATION))),
            ], [
                'data-jm-slow-query' => $row->hash,
                'data-jm-slow' => (string) $slow,
            ], $row === $other);
        }

        [$rows, $fold] = self::folded(self::SLOW_TABLE, $rows, $whole, \count($slowest) >= self::LIMIT);

        return new Table(self::SLOW_TABLE, 'Slow queries', [
            new Column('sql', 'Query', false),
            new Column('slow', 'Slow runs', definition: Format::duration($this->slowThresholdMs) . ' or more.'),
            new Column('executions', 'Runs'),
            new Column('avg', 'Avg'),
            new Column('max', 'Max'),
        ], $rows, 0, 'query', 'queries', titled: false, wide: true, fold: $fold);
    }

    /**
     * @param list<Row>    $rows   every row read
     * @param list<string> $whole  the tables shown whole
     * @param bool         $capped whether the period holds more rows than those read
     *
     * @return array{list<Row>, ?Fold} the rows shown, with the link that shows the others or hides them
     */
    private static function folded(string $table, array $rows, array $whole, bool $capped): array
    {
        if (\count($rows) <= self::FOLDED) {
            return [$rows, null];
        }

        $open = \in_array($table, $whole, true);
        $toggled = array_values(array_intersect([self::SLOW_TABLE, self::REPEATED_TABLE], $open ? array_diff($whole, [$table]) : [...$whole, $table]));
        $label = match (true) {
            $open => 'Show fewer',
            $capped => 'Show the first ' . Format::number(\count($rows)),
            default => 'Show all ' . Format::number(\count($rows)),
        };

        return [$open ? $rows : \array_slice($rows, 0, self::FOLDED), new Fold(self::WHOLE, implode(',', $toggled), $open, $label)];
    }

    /** @param list<Row> $rows */
    private static function queriesTable(array $rows, int $remaining): Table
    {
        return new Table('queries', 'All queries', [
            new Column('sql', 'Query', false),
            new Column('executions', 'Runs', sort: 'count'),
            new Column('total', 'Total time', sort: 'total', definition: self::TOTAL),
            new Column('avg', 'Avg', sort: 'avg'),
            new Column('max', 'Max', sort: 'max'),
            new Column('problems', 'Problems', false, self::PROBLEMS),
        ], $rows, $remaining, 'query', 'queries', wide: true);
    }

    /** @param array<string, string> $texts query id => SQL text of the repeated queries */
    private static function isRepeated(ReportRow $row, array $texts): bool
    {
        return $row->label !== null && \in_array($row->label, $texts, true);
    }

    private function queryRow(ReportRow $row, float $largest, bool $other, bool $nPlusOne): Row
    {
        $executions = $row->count(Metric::QUERY_DURATION);
        $total = $row->sum(Metric::QUERY_DURATION);
        $slow = $this->checks->isIgnored(self::SLOW) ? 0 : $row->count(Metric::QUERY_SLOW);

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
            $tags[] = new Tag('N+1', 'warn', table: self::REPEATED_TABLE, whole: true);
        }

        return $tags;
    }

    /**
     * @param array<string, string> $texts query id => SQL text
     * @param list<string>          $whole the tables shown whole
     */
    private static function repeatedQueries(Report $report, array $texts, array $whole): ?Table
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

        if ($rows === []) {
            return null;
        }

        $capped = $report->keyCount > \count($report->rows);
        [$rows, $fold] = self::folded(self::REPEATED_TABLE, $rows, $whole, $capped);

        return new Table(self::REPEATED_TABLE, 'Repeated queries (N+1)', [
            new Column('where', 'Where', false),
            new Column('sql', 'Query', false),
            new Column('calls', 'Times', definition: 'How many requests, commands, messages or tasks repeated it.'),
            new Column('repeats', 'Repeats', definition: 'Runs in one request, command, message or task, on average.'),
            new Column('total', 'Total time'),
        ], $rows, $fold === null || $fold->open ? max(0, $report->keyCount - \count($report->rows)) : 0, 'query', 'queries', titled: false, wide: true, fold: $fold);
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
