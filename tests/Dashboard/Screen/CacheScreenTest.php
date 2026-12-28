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
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheet;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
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

    public function testTheScreenReadsThePoolsThenTheBucketsOfThoseItDrawsAndTheStretchBefore(): void
    {
        foreach (['reads', 'pool', 'rate', 'writes', 'problems', 'misses'] as $sort) {
            foreach (['asc', 'desc'] as $direction) {
                $rows = [self::pool('h1', 'app.cold', 2, 30), self::pool('h2', 'app.colder', 1, 30)];
                $reader = $this->reader($rows);
                $view = self::screen()->build($reader, Period::SixHours, self::NOW, $sort, $direction);

                static::assertCount(1, $reader->queries, $sort);
                $query = $reader->queries[0];
                static::assertSame([Family::Cache, Period::SixHours, self::NOW, null], [$query->family, $query->period, $query->now, $query->seriesMetric]);
                static::assertSame([[Period::SixHours, self::NOW, [Metric::CACHE_HIT, Metric::CACHE_MISS], array_map(static fn(Sheet $sheet): string => $sheet->key, self::sheets($view)->sheets)]], $reader->keyTimelineRequests, $sort);
                static::assertSame([[Period::SixHours, self::NOW, [Metric::CACHE_HIT, Metric::CACHE_MISS]]], $reader->beforeRequests, $sort);
                static::assertSame([], $reader->labelRequests);
                static::assertSame([], $reader->totalRequests);
            }
        }
    }

    public function testAPeriodWithoutAReadReadsNothingMore(): void
    {
        $reader = $this->reader([]);
        self::screen(['cache.app'])->build($reader, Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertCount(1, $reader->queries);
        static::assertSame([[], []], [$reader->keyTimelineRequests, $reader->beforeRequests]);
    }

    public function testTheViewIsTotalsAndOneSheetPerPool(): void
    {
        $rows = [self::pool('h1', 'app.cold', 2, 30), self::pool('h2', 'cache.app', 30, 2)];
        $view = self::screen()->build($this->reader($rows), Period::OneHour, self::NOW, 'reads', 'desc');
        $sheets = self::sheets($view);

        static::assertSame([], $view->tables);
        static::assertCount(1, $view->detail);
        static::assertTrue($view->totalled);
        static::assertFalse($view->isEmpty());
        static::assertNull($view->stack);
        static::assertSame(
            ['pools', 'Pools', ['reads' => 'Reads', 'rate' => 'Hit rate', 'writes' => 'Writes', 'problems' => 'Problems'], 'Hit rate', 'hit rate', 'count', [], Period::OneHour->bucketFor(self::NOW), 60, 60, 'Reads', [], 'Not read'],
            [$sheets->id, $sheets->title, $sheets->sorts, $sheets->figure, $sheets->unit, $sheets->measure, $sheets->states, $sheets->lastBucket, $sheets->bucketSeconds, $sheets->length, $sheets->stacked, $sheets->idle, $sheets->idleLabel],
        );
        static::assertSame(['app.cold', 'cache.app'], array_map(static fn(Sheet $sheet): string => $sheet->name, $sheets->sheets));
    }

    public function testTheSheetOfAPool(): void
    {
        $reader = $this->reader([self::pool('h1', 'cache.app', 30, 10, 4, 2), self::pool('h2', 'app.other', 1, 0)]);
        $reader->keyTimelines = [
            Metric::CACHE_HIT => [new KeyTimeline('h1', 'cache.app', [0 => 12, 59 => 18], 0.0), new KeyTimeline('h2', 'app.other', [3 => 1], 0.0)],
            Metric::CACHE_MISS => [new KeyTimeline('h1', 'cache.app', [0 => 3, 7 => 7], 0.0)],
        ];
        $sheets = self::sheets(self::screen()->build($reader, Period::OneHour, self::NOW, 'reads', 'desc'));
        $sheet = $sheets->sheets[0];

        static::assertSame(['h1', 'cache.app', 'ok', [], '75 %', 0.75, [], []], [$sheet->key, $sheet->name, $sheet->tone, $sheet->tags, $sheet->value, $sheet->share, $sheet->values, $sheet->problems]);
        static::assertSame(['data-jm-pool' => 'cache.app', 'data-jm-reads' => '40'], $sheet->attributes);
        static::assertEquals(
            [
                new Figure('Reads', '40', 'Times your code asked the cache.'),
                new Figure('Misses', '10', 'Reads the cache could not answer.'),
                new Figure('Writes', '4', 'Items saved.'),
                new Figure('Deletes', '2', 'Items your code removed. Clearing a pool is not counted.'),
            ],
            $sheet->facts,
        );
        static::assertSame([['hits', 'Hits', 'Reads found in the cache.'], ['misses', 'Misses', 'Reads the cache could not answer.']], array_map(static fn(PlotSeries $part): array => [$part->kind, $part->label, $part->hint], $sheet->parts));
        static::assertSame([0 => 12, 59 => 18], array_filter($sheet->parts[0]->values));
        static::assertSame([0 => 3, 7 => 7], array_filter($sheet->parts[1]->values));
        static::assertCount(60, $sheet->parts[0]->values);
        static::assertSame([3 => 1], array_filter($sheets->sheets[1]->parts[0]->values));
        static::assertSame([], array_filter($sheets->sheets[1]->parts[1]->values));
    }

    public function testAPoolWithoutReadsHasNoRateNorRing(): void
    {
        $sheet = self::sheets($this->build([self::pool('h1', 'app.written', 0, 0, 5, 1)]))->sheets[0];

        static::assertSame(['—', null, 'ok', []], [$sheet->value, $sheet->share, $sheet->tone, $sheet->tags]);
        static::assertSame(['0', '0', '5', '1'], array_map(static fn(Figure $fact): string => $fact->value, $sheet->facts));
    }

    public function testASinglePoolTellsItsFiguresOnItsSheetAlone(): void
    {
        $reader = $this->reader([self::pool('h1', 'cache.app', 30, 10, 4, 2)]);
        $reader->before = [Metric::CACHE_HIT => new MetricValue(5, 0.0, 0.0)];
        $view = self::screen(['cache.app', 'app.idle'])->build($reader, Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertFalse($view->totalled);
        static::assertSame([], self::sheets($view)->sorts);
        static::assertSame(['app.idle'], self::sheets($view)->idle);
        static::assertSame([], $reader->beforeRequests);
        static::assertEquals([
            new Tile('Reads', '40', 'Times your code asked the cache.'),
            new Tile('Hit rate', '75 %', 'Reads found in the cache.', share: 0.75),
            new Tile('Pools under 50 %', '0', 'With 20 reads or more.'),
        ], $view->tiles);
    }

    public function testASinglePoolStillRaisesItsCheck(): void
    {
        $view = $this->build([self::pool('h1', 'app.cold', 2, 30)]);

        static::assertFalse($view->totalled);
        static::assertEquals(new CheckLine('cache.low_hit_rate', 'warn', 'Warning', '1 pool under 50 %'), $view->tiles[2]->check);
    }

    public function testTheTotalsOfAQuietPeriod(): void
    {
        $view = $this->build([self::pool('h1', 'cache.app', 1168, 36, 40, 3), self::pool('h2', 'app.off', 279, 31, 31)], self::pool('ho', Aggregator::OTHER, 154, 0, 0, 2));

        static::assertEquals([
            new Tile('Reads', '1,668', 'Times your code asked the cache.'),
            new Tile('Hit rate', '96 %', 'Reads found in the cache.', share: 1601 / 1668),
            new Tile('Writes', '71', 'Items saved.'),
            new Tile('Deletes', '5', 'Items your code removed. Clearing a pool is not counted.'),
            new Tile('Pools under 50 %', '0', 'With 20 reads or more.'),
        ], $view->tiles);
    }

    /**
     * @return iterable<string, array{Period, string}>
     */
    public static function provideStretch(): iterable
    {
        yield '1 h' => [Period::OneHour, 'Hour before', 'The hit rate of the hour before.'];
        yield '6 h' => [Period::SixHours, '6 hours before', 'The hit rate of the 6 hours before.'];
        yield '24 h' => [Period::OneDay, '24 hours before', 'The hit rate of the 24 hours before.'];
        yield '7 d' => [Period::SevenDays, '7 days before', 'The hit rate of the 7 days before.'];
    }

    #[DataProvider('provideStretch')]
    public function testTheHitRateOfTheStretchBeforeIsToldAfterTheOneOfThePeriod(Period $period, string $label, string $definition): void
    {
        $reader = $this->reader([self::pool('h1', 'cache.app', 925, 75), self::pool('h2', 'app.fine', 1, 0)]);
        $reader->before = [Metric::CACHE_HIT => new MetricValue(459, 0.0, 0.0), Metric::CACHE_MISS => new MetricValue(41, 0.0, 0.0)];
        $view = self::screen()->build($reader, $period, self::NOW, 'reads', 'desc');

        static::assertSame(['Reads', 'Hit rate', $label, 'Writes', 'Deletes', 'Pools under 50 %'], array_map(static fn(Tile $tile): string => $tile->label, $view->tiles));
        static::assertSame('92.5 %', $view->tiles[1]->value);
        static::assertEquals(new Tile($label, '91.8 %', $definition), $view->tiles[2]);
    }

    public function testAStretchBeforeWithoutAReadOrNotStoredIsNotTold(): void
    {
        foreach ([null, [], [Metric::CACHE_WRITE => new MetricValue(4, 0.0, 0.0)]] as $before) {
            $reader = $this->reader([self::pool('h1', 'cache.app', 925, 75), self::pool('h2', 'app.fine', 1, 0)]);
            $reader->before = $before;
            $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'reads', 'desc');

            static::assertSame(['Reads', 'Hit rate', 'Writes', 'Deletes', 'Pools under 50 %'], array_map(static fn(Tile $tile): string => $tile->label, $view->tiles));
        }
    }

    public function testThePoolsUnderHalfLeadToTheSheetsSortedByProblemsAndTheHitRateNeverCarriesATag(): void
    {
        $rows = [self::pool('h1', 'app.hot', 90, 0), self::pool('h2', 'app.cold', 2, 18), self::pool('h3', 'app.colder', 1, 30)];
        $view = self::screen()->build($this->reader($rows), Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertEquals(new Tile('Hit rate', '66 %', 'Reads found in the cache.', share: 93 / 141), $view->tiles[1]);
        static::assertEquals(new Tile('Pools under 50 %', '2', 'With 20 reads or more.', new Tag('Warning', 'warn'), sort: 'problems', table: 'pools', check: new CheckLine('cache.low_hit_rate', 'warn', 'Warning', '2 pools under 50 %')), $view->tiles[4]);
        static::assertSame('pools', self::sheets($view)->id);
    }

    public function testTheTileOfTheLowPoolsCarriesTheSeverityOfTheCheck(): void
    {
        $rows = [self::pool('h1', 'app.cold', 2, 30)];
        $screen = new CacheScreen(true, new ApplicationChecks([new OtherSeverityCheck(new CacheHitRateCheck(), Severity::Critical)]));

        $tile = $screen->build($this->reader($rows), Period::OneHour, self::NOW, 'reads', 'desc')->tiles[2];

        static::assertEquals(new Tag('Critical', 'bad'), $tile->tag);
        static::assertSame(['problems', 'pools'], [$tile->sort, $tile->table]);
    }

    public function testOtherPoolsCountInTheTotalsButNeverAsALowPoolAndAreListedUnderTheSheets(): void
    {
        $other = self::pool('ho', Aggregator::OTHER, 1, 39, 7, 3);
        $rows = [self::pool('h1', 'cache.app', 30, 10), self::pool('h2', 'app.fine', 20, 0)];
        $view = self::screen()->build($this->reader($rows, $other), Period::OneHour, self::NOW, 'reads', 'desc');
        $table = $view->tables[0];

        static::assertSame(['Reads', '100'], [$view->tiles[0]->label, $view->tiles[0]->value]);
        static::assertSame('51 %', $view->tiles[1]->value);
        static::assertEquals(new Tile('Pools under 50 %', '0', 'With 20 reads or more.'), $view->tiles[4]);
        static::assertCount(2, self::sheets($view)->sheets);
        static::assertSame(['more-pools', 'More pools', 'pool', true, 0], [$table->id, $table->title, $table->noun, $table->titled, $table->remaining]);
        static::assertCount(1, $table->rows);
        $last = $table->rows[0];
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
    public function testALowPoolIsTaggedDrawnInTheAlertToneAndCountedByTheSameRule(int $hits, int $misses, bool $low): void
    {
        $rows = [self::pool('h1', 'app.pool', $hits, $misses, 1), self::pool('h2', 'app.fine', 90, 10)];
        $raised = self::raisedFor($rows);
        $view = self::screen()->build($this->reader($rows), Period::OneHour, self::NOW, 'pool', 'asc');
        [$fine, $sheet] = self::sheets($view)->sheets;

        static::assertSame('app.pool', $sheet->name);
        static::assertSame($low, $raised->has('cache.low_hit_rate'));
        static::assertSame($low ? [['low hit rate', 'warn']] : [], array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $sheet->tags));
        static::assertSame($low ? 'warn' : 'ok', $sheet->tone);
        static::assertSame($low ? '1' : '0', $view->tiles[4]->value);
        static::assertSame($low ? 'Warning' : null, $view->tiles[4]->tag?->text);
        static::assertNull($view->tiles[1]->tag);
        static::assertSame(['ok', []], [$fine->tone, $fine->tags]);
    }

    public function testALowPoolBeyondTheSheetsIsTaggedInItsRow(): void
    {
        $rows = [...array_map(static fn(int $i): ReportRow => self::pool('h' . $i, 'app.pool' . $i, 100 - $i, 0), range(1, 6)), self::pool('h7', 'app.cold', 2, 30, 4), self::pool('h8', 'app.written', 0, 0, 5)];
        $table = $this->build($rows)->tables[0];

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
        [$cold, $written] = $table->rows;
        static::assertSame(['h7', false, ['data-jm-pool' => 'app.cold', 'data-jm-reads' => '32']], [$cold->key, $cold->muted, $cold->attributes]);
        static::assertSame(['pool' => 'app.cold', 'reads' => '32', 'rate' => '6.3 %', 'writes' => '4', 'problems' => ''], array_map(static fn(Cell $cell): string => $cell->text, $cold->cells));
        static::assertSame(['code', 'bar', ['share' => '6', 'title' => 'Low hit rate'], 'warn'], [$cold->cells['pool']->kind, $cold->cells['rate']->kind, $cold->cells['rate']->data, $cold->cells['rate']->tone]);
        static::assertSame([['low hit rate', 'warn']], array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $cold->cells['problems']->tags));
        static::assertSame(['—', 'zero', 'text', '0', '5'], [$written->cells['rate']->text, $written->cells['rate']->tone, $written->cells['rate']->kind, $written->cells['reads']->text, $written->cells['writes']->text]);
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

            static::assertSame($pools, array_map(static fn(Sheet $sheet): string => $sheet->name, self::sheets($view)->sheets), $order);
        }
    }

    public function testTheOtherPoolsStayLastWhateverTheSort(): void
    {
        $rows = array_map(static fn(int $i): ReportRow => self::pool('h' . $i, 'app.pool' . $i, $i, 30), range(1, 8));

        foreach (['problems desc', 'problems asc', 'reads asc'] as $order) {
            [$sort, $direction] = explode(' ', $order);
            $view = self::screen()->build($this->reader($rows, self::pool('ho', Aggregator::OTHER, 0, 90)), Period::OneHour, self::NOW, $sort, $direction);

            static::assertCount(3, $view->tables[0]->rows, $order);
            static::assertSame('Other pools', $view->tables[0]->rows[2]->cells['pool']->text, $order);
        }
    }

    public function testARemovedSortFallsBackToTheDefault(): void
    {
        $rows = [self::pool('h1', 'app.small', 9, 0, 0, 50), self::pool('h2', 'app.big', 1, 30, 0, 1)];

        foreach (['misses', 'deletes', 'hits', 'unknown'] as $sort) {
            $view = self::screen()->build($this->reader($rows), Period::OneHour, self::NOW, $sort, 'desc');

            static::assertSame(['app.big', 'app.small'], array_map(static fn(Sheet $sheet): string => $sheet->name, self::sheets($view)->sheets), $sort);
        }
    }

    public function testThePoolsBeyondTheSheetsAreListedAndThoseBeyondTheLimitCountedAsNotShown(): void
    {
        $rows = array_map(static fn(int $i): ReportRow => self::pool('h' . $i, sprintf('app.pool%03d', $i), 100 - $i, 0), range(1, 51));
        $reader = $this->reader($rows);

        $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertSame(['app.pool001', 'app.pool002', 'app.pool003', 'app.pool004', 'app.pool005', 'app.pool006'], array_map(static fn(Sheet $sheet): string => $sheet->name, self::sheets($view)->sheets));
        static::assertSame(['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], $reader->keyTimelineRequests[0][3]);
        static::assertCount(44, $view->tables[0]->rows);
        static::assertSame(['app.pool007', 'app.pool050'], [$view->tables[0]->rows[0]->cells['pool']->text, $view->tables[0]->rows[43]->cells['pool']->text]);
        static::assertSame(1, $view->tables[0]->remaining);
    }

    public function testAnEmptyPeriodShowsItsTilesAndATableWithoutRow(): void
    {
        $view = $this->build([]);

        static::assertTrue($view->isEmpty());
        static::assertSame([], $view->detail);
        static::assertSame(['pools', 'Pools', []], [$view->tables[0]->id, $view->tables[0]->title, $view->tables[0]->rows]);
        static::assertSame([['Reads', '0', null], ['Hit rate', '—', null], ['Pools under 50 %', '0', null]], array_map(static fn(Tile $tile): array => [$tile->label, $tile->value, $tile->tag], $view->tiles));
        static::assertSame([true, true, true], array_map(static fn(Tile $tile): bool => $tile->isMuted(), $view->tiles));
    }

    public function testThePoolsThePeriodDoesNotHoldAreNamedUnderTheSheets(): void
    {
        $screen = self::screen(['cache.app', 'app.unread', 'app.idle']);

        $view = $screen->build($this->reader([self::pool('h1', 'cache.app', 30, 10), self::pool('h2', 'app.removed', 1, 0)]), Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertFalse($view->isEmpty());
        static::assertSame(['cache.app', 'app.removed'], array_map(static fn(Sheet $sheet): string => $sheet->name, self::sheets($view)->sheets));
        static::assertSame(['app.idle', 'app.unread'], self::sheets($view)->idle);
        static::assertSame([], $view->tables);
    }

    public function testAPeriodWithoutAReadListsThePoolsAndStaysEmpty(): void
    {
        $view = self::screen(['cache.app', 'app.idle'])->build($this->reader([]), Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertTrue($view->isEmpty());
        static::assertSame(['app.idle', 'cache.app'], array_map(static fn(Row $row): string => $row->cells['pool']->text, $view->tables[0]->rows));
        static::assertSame(['data-jm-pool' => 'app.idle', 'data-jm-reads' => '0'], $view->tables[0]->rows[0]->attributes);
        static::assertSame(['0', '—', '0'], [$view->tables[0]->rows[0]->cells['reads']->text, $view->tables[0]->rows[0]->cells['rate']->text, $view->tables[0]->rows[0]->cells['writes']->text]);
    }

    public function testADeclaredPoolIsFollowedByItsStorage(): void
    {
        $screen = self::screen(['cache.app' => 'Redis', 'app.idle' => 'Array', 'app.unnamed' => '']);

        $view = $screen->build($this->reader([self::pool('h1', 'cache.app', 30, 10), self::pool('h2', 'app.removed', 1, 0)]), Period::OneHour, self::NOW, 'reads', 'desc');
        $idle = $screen->build($this->reader([]), Period::OneHour, self::NOW, 'pool', 'asc');

        static::assertSame(['cache.app' => 'Redis', 'app.idle' => 'Array'], self::sheets($view)->notes);
        static::assertSame(['app.idle', 'app.unnamed'], self::sheets($view)->idle);
        static::assertSame(
            ['app.idle' => ['note' => 'Array'], 'app.unnamed' => [], 'cache.app' => ['note' => 'Redis']],
            array_column(array_map(static fn(Row $row): array => [$row->cells['pool']->text, $row->cells['pool']->data], $idle->tables[0]->rows), 1, 0),
        );
    }

    public function testNoPoolIsSaidIdleBesideTheOtherPools(): void
    {
        $view = self::screen(['cache.app', 'app.idle'])->build($this->reader([self::pool('h1', 'cache.app', 30, 10)], self::pool('ho', Aggregator::OTHER, 3, 0)), Period::OneHour, self::NOW, 'reads', 'desc');

        static::assertSame([], self::sheets($view)->idle, 'the other pools may count it');
        static::assertSame(['Other pools'], array_map(static fn(Row $row): string => $row->cells['pool']->text, $view->tables[0]->rows));
        static::assertTrue($view->totalled, 'a pool beside the other pools is not alone');
    }

    private static function sheets(ScreenView $view): Sheets
    {
        $sheets = $view->detail[0] ?? null;
        static::assertInstanceOf(Sheets::class, $sheets);

        return $sheets;
    }

    /** @param list<string>|array<string, string> $declared the pools, or each with its storage */
    private static function screen(array $declared = []): CacheScreen
    {
        return new CacheScreen(true, new ApplicationChecks([new CacheHitRateCheck()]), array_is_list($declared) ? array_fill_keys($declared, '') : $declared);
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
