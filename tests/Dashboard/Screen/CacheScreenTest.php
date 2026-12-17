<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Dashboard\Screen\CacheScreen;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Tests\Dashboard\Check\OtherSeverityCheck;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CacheScreenTest extends TestCase
{
    private const NOW = 1800000000;

    public function testTheScreenDeclaresItself(): void
    {
        $screen = self::screen();

        static::assertSame('cache', $screen->id());
        static::assertSame('Cache', $screen->label());
        static::assertTrue($screen->isAvailable());
        static::assertSame(['reads' => 'desc', 'pool' => 'asc', 'rate' => 'desc', 'writes' => 'desc', 'problems' => 'desc'], $screen->sorts());
    }

    public function testTheScreenIsUnavailableWithoutTheCapture(): void
    {
        static::assertFalse((new CacheScreen(false, new ApplicationChecks([])))->isAvailable());
    }

    public function testTheScreenReadsTheWholeFamilyOnceAndNothingMore(): void
    {
        foreach (['reads', 'pool', 'rate', 'writes', 'problems', 'misses'] as $sort) {
            foreach (['asc', 'desc'] as $direction) {
                $rows = [self::pool('h1', 'app.cold', 2, 30), self::pool('h2', 'app.colder', 1, 30)];
                $reader = $this->reader($rows);
                self::screen()->build($reader, Period::SixHours, self::NOW, $sort, $direction);

                static::assertCount(1, $reader->queries, $sort);
                $query = $reader->queries[0];
                static::assertSame([Family::Cache, Period::SixHours, self::NOW, null], [$query->family, $query->period, $query->now, $query->seriesMetric]);
                static::assertSame([], $reader->labelRequests);
                static::assertSame([], $reader->totalRequests);
            }
        }
    }

    public function testTheViewIsTilesAndOneTable(): void
    {
        $rows = [self::pool('h1', 'app.cold', 2, 30), self::pool('h2', 'cache.app', 30, 2)];
        $view = self::screen()->build($this->reader($rows), Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertCount(1, $view->tables);
        static::assertCount(3, $view->tiles);
        static::assertNull($view->stack);
    }

    public function testTheTableOfThePools(): void
    {
        $table = $this->build([self::pool('h1', 'cache.app', 30, 10, 4, 2)])->tables[0];
        $row = $table->rows[0];

        static::assertSame(['pools', 'Pools', 'pool', true], [$table->id, $table->title, $table->noun, $table->titled]);
        static::assertSame(
            [
                ['pool', 'Pool', false, 'pool', null],
                ['reads', 'Reads', true, 'reads', null],
                ['rate', 'Hit rate', true, 'rate', 'Reads found in the cache.'],
                ['writes', 'Writes', true, 'writes', 'Items saved.'],
                ['problems', 'Problems', false, 'problems', null],
            ],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort, $column->definition], $table->columns),
        );
        static::assertSame(['h1', false], [$row->key, $row->muted]);
        static::assertSame(['data-jm-pool' => 'cache.app', 'data-jm-reads' => '40'], $row->attributes);
        static::assertSame(
            ['pool' => 'cache.app', 'reads' => '40', 'rate' => '75 %', 'writes' => '4', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame('code', $row->cells['pool']->kind);
        static::assertSame(['bar', ['share' => '75'], null], [$row->cells['rate']->kind, $row->cells['rate']->data, $row->cells['rate']->tone]);
        static::assertSame(['tags', []], [$row->cells['problems']->kind, $row->cells['problems']->tags]);
    }

    public function testAPoolWithoutReadsHasNoRateNorBar(): void
    {
        $row = $this->build([self::pool('h1', 'app.written', 0, 0, 5, 1)])->tables[0]->rows[0];

        static::assertSame(['—', 'zero', 'text'], [$row->cells['rate']->text, $row->cells['rate']->tone, $row->cells['rate']->kind]);
        static::assertSame(['0', '5'], [$row->cells['reads']->text, $row->cells['writes']->text]);
        static::assertSame([], $row->cells['problems']->tags);
    }

    public function testTheTilesAtZero(): void
    {
        $view = $this->build([self::pool('h1', 'app.written', 0, 0, 5, 1)]);

        static::assertEquals([
            new Tile('Reads', '0', 'Times your code asked the cache.'),
            new Tile('Hit rate', '—', 'Reads found in the cache.'),
            new Tile('Pools under 50 %', '0', 'With 20 reads or more.'),
        ], $view->tiles);
        static::assertSame([true, true, true], array_map(static fn(Tile $tile): bool => $tile->isMuted(), $view->tiles));
    }

    public function testTheTilesOfAQuietPeriod(): void
    {
        $view = $this->build([self::pool('h1', 'cache.app', 1168, 36, 40), self::pool('h2', 'app.off', 279, 31, 31)], self::pool('ho', Aggregator::OTHER, 154, 0));

        static::assertEquals([
            new Tile('Reads', '1,668', 'Times your code asked the cache.'),
            new Tile('Hit rate', '96 %', 'Reads found in the cache.', share: 1601 / 1668),
            new Tile('Pools under 50 %', '0', 'With 20 reads or more.'),
        ], $view->tiles);
    }

    public function testThePoolsUnderHalfLeadToTheTableSortedByProblemsAndTheHitRateNeverCarriesATag(): void
    {
        $rows = [self::pool('h1', 'app.hot', 90, 0), self::pool('h2', 'app.cold', 2, 18), self::pool('h3', 'app.colder', 1, 30)];
        $view = self::screen()->build($this->reader($rows), Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertEquals(new Tile('Hit rate', '66 %', 'Reads found in the cache.', share: 93 / 141), $view->tiles[1]);
        static::assertEquals(new Tile('Pools under 50 %', '2', 'With 20 reads or more.', new Tag('Warning', 'warn'), sort: 'problems', table: 'pools', check: new CheckLine('cache.low_hit_rate', 'warn', 'Warning', '2 pools under 50 %')), $view->tiles[2]);
        static::assertSame('pools', $view->tables[0]->id);
    }

    public function testTheTileOfTheLowPoolsCarriesTheSeverityOfTheCheck(): void
    {
        $rows = [self::pool('h1', 'app.cold', 2, 30)];
        $screen = new CacheScreen(true, new ApplicationChecks([new OtherSeverityCheck(new CacheHitRateCheck(), Severity::Critical)]));

        $tile = $screen->build($this->reader($rows), Period::OneHour, self::NOW, 'reads', 'desc')->tiles[2];

        static::assertEquals(new Tag('Critical', 'bad'), $tile->tag);
        static::assertSame(['problems', 'pools'], [$tile->sort, $tile->table]);
    }

    public function testOtherPoolsCountInTheTotalsButNeverAsALowPool(): void
    {
        $other = self::pool('ho', Aggregator::OTHER, 1, 39, 7, 3);
        $rows = [self::pool('h1', 'cache.app', 30, 10), self::pool('h2', 'app.fine', 20, 0)];
        $view = self::screen()->build($this->reader($rows, $other), Period::OneHour, self::NOW, 'reads', 'desc');
        $table = $view->tables[0];

        static::assertSame(['Reads', '100'], [$view->tiles[0]->label, $view->tiles[0]->value]);
        static::assertSame('51 %', $view->tiles[1]->value);
        static::assertEquals(new Tile('Pools under 50 %', '0', 'With 20 reads or more.'), $view->tiles[2]);
        static::assertCount(3, $table->rows);
        $last = $table->rows[2];
        static::assertTrue($last->muted);
        static::assertSame(
            ['pool' => 'Other pools', 'reads' => '40', 'rate' => '2.5 %', 'writes' => '7', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $last->cells),
        );
        static::assertSame(['text', 'bar', null, []], [$last->cells['pool']->kind, $last->cells['rate']->kind, $last->cells['rate']->tone, $last->cells['problems']->tags]);
        static::assertSame(['data-jm-pool' => Aggregator::OTHER, 'data-jm-reads' => '40'], $last->attributes);
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function provideThreshold(): iterable
    {
        yield '19 reads, none found' => [0, 19, false];
        yield '20 reads, half found' => [10, 10, false];
        yield '20 reads, 9 found' => [9, 11, true];
        yield '21 reads, 10 found' => [10, 11, true];
        yield 'no read' => [0, 0, false];
        yield '40 reads, 1 found' => [1, 39, true];
    }

    #[DataProvider('provideThreshold')]
    public function testALowPoolIsTaggedWrittenInTheAlertToneAndCountedByTheSameRule(int $hits, int $misses, bool $low): void
    {
        $rows = [self::pool('h1', 'app.pool', $hits, $misses, 1), self::pool('h2', 'app.fine', 90, 10)];
        $raised = self::raisedFor($rows);
        $view = self::screen()->build($this->reader($rows), Period::OneHour, self::NOW, 'pool', 'asc');
        $row = $view->tables[0]->rows[1];

        static::assertSame('app.pool', $row->cells['pool']->text);
        static::assertSame($low, $raised->has('cache.low_hit_rate'));
        static::assertSame($low ? [['low hit rate', 'warn']] : [], array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $row->cells['problems']->tags));
        static::assertSame($low ? 'warn' : ($hits + $misses === 0 ? 'zero' : null), $row->cells['rate']->tone);
        static::assertSame($low ? '1' : '0', $view->tiles[2]->value);
        static::assertSame($low ? 'Warning' : null, $view->tiles[2]->tag?->text);
        static::assertNull($view->tiles[1]->tag);
        static::assertNull($view->tables[0]->rows[0]->cells['rate']->tone);
    }

    public function testTheSorts(): void
    {
        $rows = [
            self::pool('h1', 'cache.app', 30, 10, 1),
            self::pool('h2', 'app.users', 2, 30, 9),
            self::pool('h3', 'app.empty', 0, 0, 3),
            self::pool('h4', 'app.hot', 50, 0, 0),
            self::pool('h5', 'app.cold', 9, 11, 2),
            self::pool('h6', 'app.big', 60, 40, 4),
        ];

        $expected = [
            'reads desc' => ['app.big', 'app.hot', 'cache.app', 'app.users', 'app.cold', 'app.empty'],
            'reads asc' => ['app.empty', 'app.cold', 'app.users', 'cache.app', 'app.hot', 'app.big'],
            'pool asc' => ['app.big', 'app.cold', 'app.empty', 'app.hot', 'app.users', 'cache.app'],
            'pool desc' => ['cache.app', 'app.users', 'app.hot', 'app.empty', 'app.cold', 'app.big'],
            'rate desc' => ['app.hot', 'cache.app', 'app.big', 'app.cold', 'app.users', 'app.empty'],
            'rate asc' => ['app.users', 'app.cold', 'app.big', 'cache.app', 'app.hot', 'app.empty'],
            'writes desc' => ['app.users', 'app.big', 'app.empty', 'app.cold', 'cache.app', 'app.hot'],
            'writes asc' => ['app.hot', 'cache.app', 'app.cold', 'app.empty', 'app.big', 'app.users'],
            'problems desc' => ['app.users', 'app.cold', 'app.big', 'app.hot', 'cache.app', 'app.empty'],
            'problems asc' => ['app.empty', 'cache.app', 'app.hot', 'app.big', 'app.cold', 'app.users'],
        ];

        foreach ($expected as $order => $pools) {
            [$sort, $direction] = explode(' ', $order);
            $view = self::screen()->build($this->reader($rows), Period::OneHour, self::NOW, $sort, $direction);

            static::assertSame($pools, array_map(static fn(Row $row): string => $row->cells['pool']->text, $view->tables[0]->rows), $order);
        }
    }

    public function testTheOtherPoolsStayLastWhateverTheSort(): void
    {
        $rows = [self::pool('h1', 'app.cold', 2, 30), self::pool('h2', 'cache.app', 30, 2)];

        foreach (['problems desc', 'problems asc', 'reads asc'] as $order) {
            [$sort, $direction] = explode(' ', $order);
            $view = self::screen()->build($this->reader($rows, self::pool('ho', Aggregator::OTHER, 0, 90)), Period::OneHour, self::NOW, $sort, $direction);

            static::assertSame('Other pools', $view->tables[0]->rows[2]->cells['pool']->text, $order);
        }
    }

    public function testARemovedSortFallsBackToTheDefault(): void
    {
        $rows = [self::pool('h1', 'app.small', 9, 0, 0, 50), self::pool('h2', 'app.big', 1, 30, 0, 1)];

        foreach (['misses', 'deletes', 'hits', 'unknown'] as $sort) {
            $view = self::screen()->build($this->reader($rows), Period::OneHour, self::NOW, $sort, 'desc');

            static::assertSame(['app.big', 'app.small'], array_map(static fn(Row $row): string => $row->cells['pool']->text, $view->tables[0]->rows), $sort);
        }
    }

    public function testThePoolsBeyondTheLimitAreCountedAsNotShown(): void
    {
        $rows = array_map(static fn(int $i): ReportRow => self::pool('h' . $i, sprintf('app.pool%03d', $i), 1, 0), range(1, 51));

        $table = $this->build($rows)->tables[0];

        static::assertCount(50, $table->rows);
        static::assertSame(1, $table->remaining);
    }

    public function testAnEmptyPeriodShowsItsTilesAndATableWithoutRow(): void
    {
        $view = $this->build([]);

        static::assertTrue($view->isEmpty());
        static::assertSame([], $view->tables[0]->rows);
        static::assertSame([['Reads', '0', null], ['Hit rate', '—', null], ['Pools under 50 %', '0', null]], array_map(static fn(Tile $tile): array => [$tile->label, $tile->value, $tile->tag], $view->tiles));
    }

    public function testThePoolsThePeriodDoesNotHoldAreListedAtZero(): void
    {
        $screen = self::screen(['cache.app', 'app.idle']);

        $view = $screen->build($this->reader([self::pool('h1', 'cache.app', 30, 10), self::pool('h2', 'app.removed', 1, 0)]), Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertFalse($view->isEmpty());
        static::assertSame(
            [['cache.app', '40', '75 %', '0'], ['app.removed', '1', '100 %', '0'], ['app.idle', '0', '—', '0']],
            array_map(static fn(Row $row): array => [$row->cells['pool']->text, $row->cells['reads']->text, $row->cells['rate']->text, $row->cells['writes']->text], $view->tables[0]->rows),
        );
        static::assertSame(['data-jm-pool' => 'app.idle', 'data-jm-reads' => '0'], $view->tables[0]->rows[2]->attributes);
    }

    public function testAPeriodWithoutAReadListsThePoolsAndStaysEmpty(): void
    {
        $view = self::screen(['cache.app', 'app.idle'])->build($this->reader([]), Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertTrue($view->isEmpty());
        static::assertSame(['app.idle', 'cache.app'], array_map(static fn(Row $row): string => $row->cells['pool']->text, $view->tables[0]->rows));
    }

    public function testNoPoolIsSaidIdleBesideTheOtherPools(): void
    {
        $view = self::screen(['cache.app', 'app.idle'])->build($this->reader([self::pool('h1', 'cache.app', 30, 10)], self::pool('ho', Aggregator::OTHER, 3, 0)), Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertSame(['cache.app', 'Other pools'], array_map(static fn(Row $row): string => $row->cells['pool']->text, $view->tables[0]->rows), 'the other pools may count it');
    }

    /** @param list<string> $declared */
    private static function screen(array $declared = []): CacheScreen
    {
        return new CacheScreen(true, new ApplicationChecks([new CacheHitRateCheck()]), $declared);
    }

    /**
     * @param list<ReportRow> $rows
     */
    private static function raisedFor(array $rows): RaisedChecks
    {
        $check = new CacheHitRateCheck();
        $keys = [];
        foreach ($rows as $row) {
            foreach ($check->metrics() as $metric) {
                if ($row->count($metric) > 0) {
                    $keys[$metric][$row->hash] = new MetricValue($row->count($metric), 0.0, 0.0);
                }
            }
        }

        return new RaisedChecks($check->raisedBy($keys) ? [$check->id() => $check] : [], []);
    }

    /**
     * @param list<ReportRow> $rows
     */
    private function build(array $rows, ?ReportRow $other = null, Period $period = Period::OneHour): ScreenView
    {
        return self::screen()->build($this->reader($rows, $other), $period, self::NOW, 'reads', 'desc');
    }

    /**
     * @param list<ReportRow> $rows
     */
    private function reader(array $rows, ?ReportRow $other = null): FixedReader
    {
        $totals = [];
        foreach ([...$rows, ...($other === null ? [] : [$other])] as $row) {
            foreach ($row->metrics as $type => $value) {
                $totals[$type] = new MetricValue(($totals[$type]->count ?? 0) + $value->count, 0.0, 0.0);
            }
        }

        return new FixedReader(static fn(ReportQuery $query): Report => new Report($rows, $other, \count($rows), null, $totals));
    }

    private static function pool(string $hash, string $name, int $hits, int $misses, int $writes = 0, int $deletes = 0): ReportRow
    {
        $metrics = array_filter([
            Metric::CACHE_HIT => $hits,
            Metric::CACHE_MISS => $misses,
            Metric::CACHE_WRITE => $writes,
            Metric::CACHE_DELETE => $deletes,
        ]);

        return new ReportRow($hash, $name, $name, array_map(static fn(int $count): MetricValue => new MetricValue($count, 0.0, 0.0), $metrics));
    }
}
