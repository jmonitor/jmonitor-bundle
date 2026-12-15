<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\EntryPointKey;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\ActivitySourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\StorageScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class ExceptionsScreen implements StorageScreenInterface, ActivitySourceInterface
{
    private const LIMIT = 50;
    private const DEFINITION = 'Errors your code did not recover from. The trace is in your logs.';
    private const OTHER_EXCEPTIONS = 'Other exceptions';

    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
    ) {}

    public function id(): string
    {
        return 'exceptions';
    }

    public function label(): string
    {
        return 'Exceptions';
    }

    public function digestTitle(): string
    {
        return $this->label();
    }

    public function digestFigures(): array
    {
        return [];
    }

    public function heading(): string
    {
        return 'Errors per exception class';
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function sorts(): array
    {
        return ['count' => 'desc', 'last' => 'desc', 'class' => 'asc'];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction): ScreenView
    {
        $report = $reader->read(new ReportQuery($period, $now, Family::Exception, seriesMetric: Metric::EXCEPTION_COUNT));
        $classes = self::sorted($report->rows, $sort, $direction);

        if ($classes === [] && $report->other === null) {
            return new ScreenView(tables: [self::table([], 0)], tiles: self::tiles(new Report(), $now));
        }

        $places = $classes === [] ? [] : self::places($reader->read(new ReportQuery($period, $now, Family::ExceptionWhere)));
        $rows = [];
        foreach (\array_slice($classes, 0, self::LIMIT) as $class) {
            $rows[] = self::row($class, $now, new Cell($class->key, kind: 'code'), ['data-jm-exception' => $class->key]);

            foreach ($places[$class->key] ?? [] as [$place, $key]) {
                $rows[] = self::row($place, $now, Cell::entryPoint($key->unitType, $key->unitKey), [
                    'data-jm-exception' => $class->key,
                    'data-jm-place' => $key->unitType . ' ' . ($key->unitType === Entry::TYPE_TASK ? TaskKey::parse($key->unitKey)->label ?? $key->unitKey : $key->unitKey),
                ], nested: true);
            }
        }
        if ($report->other !== null) {
            $rows[] = self::row($report->other, $now, new Cell(self::OTHER_EXCEPTIONS), ['data-jm-exception' => $report->other->key], muted: true);
        }

        return new ScreenView(
            tables: [self::table($rows, max(0, \count($classes) - self::LIMIT))],
            raised: $this->checks->raised($reader, $period, $now),
            tiles: self::tiles($report, $now),
        );
    }

    public function digest(DigestContext $context): Digest
    {
        $report = self::digestReport($context);
        $columns = self::cardColumns();
        $sort = $context->sort($this->id(), $columns, 'count');
        $row = static fn(ReportRow $class): Row => self::row($class, $context->now, new Cell($class->key, kind: 'code'), []);
        $others = $report->other === null ? [] : [self::row($report->other, $context->now, new Cell(self::OTHER_EXCEPTIONS), [], muted: true)];

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            $context->tone($this->id()),
            [],
            empty: $report->rows === [] && $others === [],
            none: 'No exception',
            table: DigestTable::of($columns, array_map($row, \array_slice(self::sorted($report->rows, $sort->sort, $sort->direction), 0, Digest::MAX_LINES)), $others, \count($report->rows), $sort),
        );
    }

    public function activity(DigestContext $context): DigestFigure
    {
        $report = self::digestReport($context);
        $count = $report->totals[Metric::EXCEPTION_COUNT]->count ?? 0;

        return new DigestFigure($this->digestTitle(), Format::number($count), self::DEFINITION, $report->series, $count > 0 ? 'bad' : null);
    }

    private static function digestReport(DigestContext $context): Report
    {
        return $context->reader->read(new ReportQuery($context->period, $context->now, Family::Exception, seriesMetric: Metric::EXCEPTION_COUNT));
    }

    /** @return list<Column> */
    private static function cardColumns(): array
    {
        return [
            new Column('exception', 'Exception', false),
            new Column('count', 'Count', sort: 'count'),
            new Column('last', 'Last seen', sort: 'last'),
        ];
    }

    /** @param list<Row> $rows */
    private static function table(array $rows, int $remaining): Table
    {
        return new Table(
            'exceptions',
            'Exceptions by class',
            [
                new Column('exception', 'Exception', false, 'class'),
                new Column('count', 'Count', sort: 'count'),
                new Column('last', 'Last seen', sort: 'last'),
            ],
            $rows,
            $remaining,
            'class',
            'classes',
        );
    }

    /** @return list<Tile> */
    private static function tiles(Report $report, int $now): array
    {
        $count = $report->totals[Metric::EXCEPTION_COUNT]->count ?? 0;
        $last = 0.0;
        foreach ([...$report->rows, ...($report->other === null ? [] : [$report->other])] as $row) {
            $last = max($last, $row->max(Metric::EXCEPTION_COUNT));
        }
        $classes = $report->keyCount + ($report->other === null ? 0 : 1);

        return [
            new Tile('Exceptions', Format::number($count), self::DEFINITION, series: $report->series),
            new Tile('Classes', Format::number($classes) . ($report->other === null ? '' : '+'), 'Distinct kinds of error.'),
            new Tile('Last one', $count > 0 ? Format::ago((int) $last, $now) : Tile::NO_VALUE, 'When the most recent one was thrown.'),
        ];
    }

    /**
     * @return array<string, list<array{ReportRow, EntryPointKey}>> class => its places, the most counted first
     */
    private static function places(Report $where): array
    {
        $places = [];

        foreach (self::sorted($where->rows, 'count', 'desc', Metric::EXCEPTION_WHERE_COUNT) as $row) {
            $key = EntryPointKey::parse($row->key);

            if ($key !== null) {
                $places[$key->subject][] = [$row, $key];
            }
        }

        return $places;
    }

    /** @param array<string, string> $attributes */
    private static function row(ReportRow $row, int $now, Cell $exception, array $attributes, bool $muted = false, bool $nested = false): Row
    {
        $metric = $nested ? Metric::EXCEPTION_WHERE_COUNT : Metric::EXCEPTION_COUNT;
        $count = $row->count($metric);

        return new Row($row->hash, [
            'exception' => $exception,
            'count' => new Cell(Format::number($count)),
            'last' => new Cell(Format::ago((int) $row->max($metric), $now)),
        ], $attributes + ['data-jm-count' => (string) $count], $muted, $nested);
    }

    /**
     * @param list<ReportRow> $rows
     *
     * @return list<ReportRow>
     */
    private static function sorted(array $rows, string $sort, string $direction, string $metric = Metric::EXCEPTION_COUNT): array
    {
        $sign = $direction === 'asc' ? 1 : -1;

        usort($rows, static fn(ReportRow $a, ReportRow $b): int => $sign * match ($sort) {
            'class' => strcmp($a->key, $b->key),
            'last' => $a->max($metric) <=> $b->max($metric),
            default => $a->count($metric) <=> $b->count($metric),
        } ?: $b->count($metric) <=> $a->count($metric) ?: strcmp($a->key, $b->key));

        return $rows;
    }
}
