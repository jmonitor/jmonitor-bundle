<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\FaceSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\StorageScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\FaceItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheet;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class CacheScreen implements StorageScreenInterface, FaceSourceInterface
{
    private const LIMIT = 50;
    private const SHEETS = 6;
    private const CHECK = 'cache.low_hit_rate';
    private const OTHER_POOLS = 'Other pools';
    private const NO_RATE = Tile::NO_VALUE;
    private const HIT_RATE = 'Reads found in the cache.';
    private const READS = 'Times your code asked the cache.';
    private const MISSES = 'Reads the cache could not answer.';
    private const WRITES = 'Items saved.';
    private const DELETES = 'Items your code removed. Clearing a pool is not counted.';
    private const SHEET_SORTS = ['reads' => 'Reads', 'rate' => 'Hit rate', 'writes' => 'Writes', 'problems' => 'Problems'];
    private const GAUGES = 3;

    /** @param array<string, string> $declared the pools the application counts, read or not => where each keeps its items */
    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
        private readonly array $declared = [],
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

    public function digestFigures(): array
    {
        return [];
    }

    public function digestFace(): string
    {
        return DigestFace::GAUGES;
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

        if ($report->rows === []) {
            $rows = $this->sorted($this->pools($report), $sort, $direction);
            $poolRows = array_map(fn(ReportRow $row): Row => $this->row($row), \array_slice($rows, 0, self::LIMIT));
            if ($report->other !== null) {
                $poolRows[] = $this->row($report->other, true);
            }

            return new ScreenView(
                tables: [new Table('pools', 'Pools', self::columns(), $poolRows, max(0, \count($rows) - self::LIMIT), 'pool')],
                tiles: $this->tiles($report),
                idle: self::isIdle($report),
            );
        }

        $rows = $this->sorted($report->rows, $sort, $direction);
        $drawn = \array_slice($rows, 0, self::SHEETS);
        $listed = array_map(fn(ReportRow $row): Row => $this->row($row), \array_slice($rows, self::SHEETS, self::LIMIT - self::SHEETS));
        if ($report->other !== null) {
            $listed[] = $this->row($report->other, true);
        }

        $timelines = $reader->keyTimelines($period, $now, [Metric::CACHE_HIT, Metric::CACHE_MISS], array_map(static fn(ReportRow $row): string => $row->hash, $drawn));
        $buckets = [];
        foreach ($timelines->keys as $type => $keys) {
            foreach ($keys as $key) {
                $buckets[$key->hash][$type] = $key;
            }
        }

        $length = max(1, $timelines->length);
        $alone = \count($drawn) === 1 && $listed === [];
        $idle = $report->other === null ? array_values(array_diff($this->names(), array_map(static fn(ReportRow $row): string => $row->key, $report->rows))) : [];
        sort($idle);

        return new ScreenView(
            tables: $listed === [] ? [] : [new Table('more-pools', 'More pools', self::columns(), $listed, max(0, \count($rows) - self::LIMIT), 'pool')],
            tiles: $this->tiles($report, $alone ? [] : self::beside($report, $period, $reader->before($period, $now, [Metric::CACHE_HIT, Metric::CACHE_MISS]))),
            detail: [new Sheets(
                'pools',
                'Pools',
                array_map(fn(ReportRow $row): Sheet => $this->sheet($row, $buckets[$row->hash] ?? [], $length), $drawn),
                $alone ? [] : self::SHEET_SORTS,
                'Hit rate',
                'hit rate',
                'count',
                [],
                $timelines->lastBucket,
                $timelines->bucketSeconds,
                $length,
                'Reads',
                $idle,
                'Not read',
                array_filter($this->declared, static fn(string $storage): bool => $storage !== ''),
            )],
            totalled: !$alone,
        );
    }

    public function digest(DigestContext $context): Digest
    {
        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::Cache));
        $columns = self::cardColumns();
        $sort = $context->sort($this->id(), $columns, 'reads');
        $tiles = $this->tiles($report);
        $table = DigestTable::of(
            $columns,
            array_map(fn(ReportRow $row): Row => $this->row($row), \array_slice($this->sorted($this->pools($report), $sort->sort, $sort->direction), 0, Digest::MAX_LINES)),
            $report->other === null ? [] : [$this->row($report->other, true)],
            $sort,
            noun: 'pools',
        );

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            $context->tone($this->id()),
            [],
            empty: self::isIdle($report),
            alerts: $context->alerts($this->id(), $this->label(), $tiles),
            table: $table,
            far: self::isIdle($report) ? null : Format::counted(DigestFigure::ofTile($tiles, 'Reads')->value, 'read'),
            face: new DigestFace($this->digestFace(), array_map(
                static fn(Row $row): FaceItem => FaceItem::of($row, 'pool', 'rate', detail: Format::counted($row->cells['reads']->text, 'read')),
                \array_slice($table->rows ?? [], 0, self::GAUGES),
            )),
        );
    }

    /**
     * @param array<string, KeyTimeline> $buckets metric type => what each bucket counts of it for the pool
     * @param int<1, max>                $length
     */
    private function sheet(ReportRow $row, array $buckets, int $length): Sheet
    {
        $hits = $row->count(Metric::CACHE_HIT);
        $reads = self::reads($row);
        $low = $this->isRaised($row);
        $found = [];
        $missed = [];

        for ($rank = 0; $rank < $length; ++$rank) {
            $found[] = $buckets[Metric::CACHE_HIT]->counts[$rank] ?? 0;
            $missed[] = $buckets[Metric::CACHE_MISS]->counts[$rank] ?? 0;
        }

        return new Sheet(
            $row->hash,
            $row->key,
            $low ? 'warn' : 'ok',
            $low ? [self::lowTag()] : [],
            $reads === 0 ? self::NO_RATE : Format::percent($hits / $reads),
            [
                new Figure('Reads', Format::number($reads), self::READS),
                new Figure('Misses', Format::number($row->count(Metric::CACHE_MISS)), self::MISSES),
                new Figure('Writes', Format::number($row->count(Metric::CACHE_WRITE)), self::WRITES),
                new Figure('Deletes', Format::number($row->count(Metric::CACHE_DELETE)), self::DELETES),
            ],
            [],
            attributes: ['data-jm-pool' => $row->key, 'data-jm-reads' => (string) $reads],
            share: $reads === 0 ? null : $hits / $reads,
            parts: [new PlotSeries('hits', 'Hits', $found, hint: self::HIT_RATE), new PlotSeries('misses', 'Misses', $missed, hint: self::MISSES)],
        );
    }

    /**
     * The pools of the report, then the declared ones it does not hold; none of these beside an `Other` row, which may
     * count them.
     *
     * @return list<ReportRow>
     */
    private function pools(Report $report): array
    {
        if ($report->other !== null) {
            return $report->rows;
        }

        $read = array_map(static fn(ReportRow $row): string => $row->key, $report->rows);
        $idle = array_values(array_diff($this->names(), $read));

        return [...$report->rows, ...array_map(static fn(string $pool): ReportRow => new ReportRow(hash('xxh128', $pool), $pool, null, []), $idle)];
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_map('strval', array_keys($this->declared));
    }

    private static function isIdle(Report $report): bool
    {
        return $report->rows === [] && $report->other === null;
    }

    /** @return list<Column> */
    private static function cardColumns(): array
    {
        return [
            new Column('pool', 'Pool', false),
            new Column('reads', 'Reads', sort: 'reads'),
            new Column('rate', 'Hit rate', sort: 'rate', definition: self::HIT_RATE),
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
            new Column('writes', 'Writes', sort: 'writes', definition: self::WRITES),
            new Column('problems', 'Problems', false, 'problems'),
        ];
    }

    /**
     * @param list<Tile> $more what the totals tell after the hit rate, which is then written to be compared
     *
     * @return list<Tile>
     */
    private function tiles(Report $report, array $more = []): array
    {
        $hits = self::total($report, Metric::CACHE_HIT);
        $reads = $hits + self::total($report, Metric::CACHE_MISS);
        $found = \count(array_filter($report->rows, self::isLow(...)));
        $low = $this->checks->isIgnored(self::CHECK) ? $found : \count(array_filter($report->rows, $this->isRaised(...)));
        $severity = $low > 0 ? $this->checks->severity(self::CHECK) : null;

        return [
            new Tile('Reads', Format::number($reads), self::READS),
            new Tile('Hit rate', $reads === 0 ? self::NO_RATE : Format::percent($hits / $reads, $more !== []), self::HIT_RATE, share: $reads === 0 ? null : $hits / $reads),
            ...$more,
            new Tile(
                CacheHitRateCheck::lowPoolsLabel(),
                Format::number($low),
                CacheHitRateCheck::lowPoolsDefinition($found - $low),
                $severity === null ? null : new Tag($severity->label(), $severity->tone()),
                sort: $severity === null ? null : 'problems',
                table: $severity === null ? null : 'pools',
                check: $this->checks->line(self::CHECK, $low),
            ),
        ];
    }

    /**
     * @param ?Totals $before the hits and the misses of the stretch before the period
     *
     * @return non-empty-list<Tile>
     */
    private static function beside(Report $report, Period $period, ?Totals $before): array
    {
        $stretch = match ($period) {
            Period::OneHour => 'hour before',
            Period::SixHours => '6 hours before',
            Period::OneDay => '24 hours before',
            Period::SevenDays => '7 days before',
        };
        $hits = $before?->types[Metric::CACHE_HIT]->count ?? 0;
        $reads = $hits + ($before?->types[Metric::CACHE_MISS]->count ?? 0);

        return [
            ...($reads === 0 ? [] : [new Tile(ucfirst($stretch), Format::percent($hits / $reads, true), 'The hit rate of the ' . $stretch . '.')]),
            new Tile('Writes', Format::number(self::total($report, Metric::CACHE_WRITE)), self::WRITES),
            new Tile('Deletes', Format::number(self::total($report, Metric::CACHE_DELETE)), self::DELETES),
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

    private function isRaised(ReportRow $row): bool
    {
        return self::isLow($row) && !$this->checks->isIgnored(self::CHECK, $row->key);
    }

    private function row(ReportRow $row, bool $other = false): Row
    {
        $hits = $row->count(Metric::CACHE_HIT);
        $reads = self::reads($row);
        $low = !$other && $this->isRaised($row);

        return new Row($row->hash, [
            'pool' => $other ? new Cell(self::OTHER_POOLS) : new Cell($row->key, kind: 'code', data: ($this->declared[$row->key] ?? '') === '' ? [] : ['note' => $this->declared[$row->key]]),
            'reads' => new Cell(Format::number($reads)),
            'rate' => $reads === 0 ? new Cell(self::NO_RATE, 'zero') : Cell::bar(Format::percent($hits / $reads), $hits / $reads, $low ? 'warn' : null, $low ? ucfirst(self::lowTag()->text) : null),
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
    private function sorted(array $rows, string $sort, string $direction): array
    {
        $sign = $direction === 'asc' ? 1 : -1;
        $unread = $direction === 'asc' ? 2.0 : -1.0;
        $rate = static fn(ReportRow $row): float => self::reads($row) === 0 ? $unread : $row->count(Metric::CACHE_HIT) / self::reads($row);

        usort($rows, fn(ReportRow $a, ReportRow $b): int => $sign * match ($sort) {
            'pool' => strcmp($a->key, $b->key),
            'rate' => $rate($a) <=> $rate($b),
            'writes' => $a->count(Metric::CACHE_WRITE) <=> $b->count(Metric::CACHE_WRITE),
            'problems' => [$this->isRaised($a), $this->isRaised($a) ? -$rate($a) : 0.0, self::reads($a)] <=> [$this->isRaised($b), $this->isRaised($b) ? -$rate($b) : 0.0, self::reads($b)],
            default => self::reads($a) <=> self::reads($b),
        } ?: self::reads($b) <=> self::reads($a) ?: strcmp($a->key, $b->key));

        return $rows;
    }
}
