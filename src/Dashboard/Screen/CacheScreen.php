<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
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
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class CacheScreen implements StorageScreenInterface, DigestSourceInterface
{
    private const LIMIT = 50;
    private const CHECK = 'cache.low_hit_rate';
    private const OTHER_POOLS = 'Other pools';
    private const NO_RATE = Tile::NO_VALUE;
    private const HIT_RATE = 'Reads found in the cache.';

    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
    ) {}

    public function id(): string
    {
        return 'cache';
    }

    public function label(): string
    {
        return 'Cache';
    }

    public function digestTitle(): string
    {
        return $this->label();
    }

    public function heading(): string
    {
        return 'Reads, hit rate and writes per cache pool';
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function sorts(): array
    {
        return ['reads' => 'desc', 'pool' => 'asc', 'rate' => 'desc', 'writes' => 'desc', 'problems' => 'desc'];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction): ScreenView
    {
        $report = $reader->read(new ReportQuery($period, $now, Family::Cache));

        $rows = self::sorted($report->rows, $sort, $direction);
        $poolRows = array_map(static fn(ReportRow $row): Row => self::row($row), \array_slice($rows, 0, self::LIMIT));
        if ($report->other !== null) {
            $poolRows[] = self::row($report->other, true);
        }

        return new ScreenView(
            tables: [new Table('pools', 'Pools', self::columns(), $poolRows, max(0, \count($rows) - self::LIMIT), 'pool')],
            tiles: $this->tiles($report),
        );
    }

    public function digest(DigestContext $context): Digest
    {
        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::Cache));
        $hits = self::total($report, Metric::CACHE_HIT);
        $reads = $hits + self::total($report, Metric::CACHE_MISS);
        $tiles = $this->tiles($report);
        $pools = array_map(self::digestRow(...), \array_slice(self::sorted($report->rows, 'problems', 'desc'), 0, Digest::MAX_LINES));
        $cut = \count($report->rows) > Digest::MAX_LINES || ($report->other !== null && $report->rows !== []);

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            $context->tone($this->id()),
            [[DigestFigure::ofTile($tiles, 'Hit rate', share: $reads === 0 ? null : $hits / $reads), DigestFigure::ofTile($tiles, 'Reads')]],
            empty: $report->rows === [] && $report->other === null,
            alerts: $context->alerts($this->id(), $this->label(), $tiles),
            top: $cut ? Digest::MAX_LINES : null,
            table: $pools === [] ? null : new DigestTable(['Pool', 'Reads', 'Hit rate'], $pools),
        );
    }

    /** @return list<Cell> */
    private static function digestRow(ReportRow $row): array
    {
        $reads = self::reads($row);
        $rate = $reads === 0 ? null : $row->count(Metric::CACHE_HIT) / $reads;

        return [
            new Cell($row->key, kind: 'code'),
            new Cell(Format::number($reads)),
            match (true) {
                $rate === null => new Cell(self::NO_RATE, 'zero'),
                self::isLow($row) => new Cell(Format::percent($rate), 'warn', data: ['title' => ucfirst(self::lowTag()->text)]),
                default => new Cell(Format::percent($rate)),
            },
        ];
    }

    private static function lowTag(): Tag
    {
        return new Tag('low hit rate', 'warn');
    }

    /** @return list<Column> */
    private static function columns(): array
    {
        return [
            new Column('pool', 'Pool', false, 'pool'),
            new Column('reads', 'Reads', sort: 'reads'),
            new Column('rate', 'Hit rate', sort: 'rate', definition: self::HIT_RATE),
            new Column('writes', 'Writes', sort: 'writes', definition: 'Items saved.'),
            new Column('problems', 'Problems', false, 'problems'),
        ];
    }

    /** @return list<Tile> */
    private function tiles(Report $report): array
    {
        $hits = self::total($report, Metric::CACHE_HIT);
        $reads = $hits + self::total($report, Metric::CACHE_MISS);
        $low = \count(array_filter($report->rows, static fn(ReportRow $row): bool => self::isLow($row)));
        $severity = $low > 0 ? $this->checks->severity(self::CHECK) : null;

        return [
            new Tile('Reads', Format::number($reads), 'Times your code asked the cache.'),
            new Tile('Hit rate', $reads === 0 ? self::NO_RATE : Format::percent($hits / $reads), self::HIT_RATE, share: $reads === 0 ? null : $hits / $reads),
            new Tile(
                CacheHitRateCheck::lowPoolsLabel(),
                Format::number($low),
                CacheHitRateCheck::lowPoolsDefinition(),
                $severity === null ? null : new Tag($severity->label(), $severity->tone()),
                sort: $severity === null ? null : 'problems',
                table: $severity === null ? null : 'pools',
                check: $this->checks->line(self::CHECK, $low),
            ),
        ];
    }

    private static function total(Report $report, string $metric): int
    {
        return $report->totals[$metric]->count ?? 0;
    }

    private static function reads(ReportRow $row): int
    {
        return $row->count(Metric::CACHE_HIT) + $row->count(Metric::CACHE_MISS);
    }

    private static function isLow(ReportRow $row): bool
    {
        return CacheHitRateCheck::isLow($row->count(Metric::CACHE_HIT), self::reads($row));
    }

    private static function row(ReportRow $row, bool $other = false): Row
    {
        $hits = $row->count(Metric::CACHE_HIT);
        $reads = self::reads($row);
        $low = !$other && self::isLow($row);

        return new Row($row->hash, [
            'pool' => $other ? new Cell(self::OTHER_POOLS) : new Cell($row->key, kind: 'code'),
            'reads' => new Cell(Format::number($reads)),
            'rate' => $reads === 0 ? new Cell(self::NO_RATE, 'zero') : Cell::bar(Format::percent($hits / $reads), $hits / $reads, $low ? 'warn' : null),
            'writes' => new Cell(Format::number($row->count(Metric::CACHE_WRITE))),
            'problems' => Cell::tags($low ? [self::lowTag()] : []),
        ], [
            'data-jm-pool' => $row->key,
            'data-jm-reads' => (string) $reads,
        ], $other);
    }

    /**
     * @param list<ReportRow> $rows
     *
     * @return list<ReportRow>
     */
    private static function sorted(array $rows, string $sort, string $direction): array
    {
        $sign = $direction === 'asc' ? 1 : -1;
        $rate = static fn(ReportRow $row): float => self::reads($row) === 0 ? -1.0 : $row->count(Metric::CACHE_HIT) / self::reads($row);

        usort($rows, static fn(ReportRow $a, ReportRow $b): int => $sign * match ($sort) {
            'pool' => strcmp($a->key, $b->key),
            'rate' => $rate($a) <=> $rate($b),
            'writes' => $a->count(Metric::CACHE_WRITE) <=> $b->count(Metric::CACHE_WRITE),
            'problems' => [self::isLow($a), self::isLow($a) ? -$rate($a) : 0.0, self::reads($a)] <=> [self::isLow($b), self::isLow($b) ? -$rate($b) : 0.0, self::reads($b)],
            default => self::reads($a) <=> self::reads($b),
        } ?: strcmp($a->key, $b->key));

        return $rows;
    }
}
