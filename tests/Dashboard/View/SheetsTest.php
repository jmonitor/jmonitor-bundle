<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotKey;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheet;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use PHPUnit\Framework\TestCase;

final class SheetsTest extends TestCase
{
    public function testTheCurveOfASheetIsOneFilledSeriesOnItsOwnScale(): void
    {
        $sheets = self::sheets([self::sheet([null, 120.0, null, 480.0]), self::sheet([20.0, 30.0, 25.0, 30.0], key: 'h2', name: 'b.example')], 4);
        $plot = $sheets->plot($sheets->sheets[0]);

        static::assertSame(['hosts-h1', Plot::AREA, 'duration', 1_800_000_000, 60], [$plot->id, $plot->kind, $plot->unit, $plot->lastBucket, $plot->bucketSeconds]);
        static::assertSame([['average', 'Average time of a call', [null, 120.0, null, 480.0], true]], array_map(static fn($series): array => [$series->kind, $series->label, $series->values, $series->filled], $plot->series));
        static::assertSame('Average time of a call of a.example over the period, peak 480 ms', $plot->spoken());
        static::assertSame([600.0, 30.0], [$plot->top(), $sheets->plot($sheets->sheets[1])->top()]);
    }

    public function testTheCurveHoldsOneValuePerBucketOfThePeriod(): void
    {
        $sheets = self::sheets([self::sheet([10.0, 20.0]), self::sheet([1.0, 2.0, 3.0, 4.0, 5.0, 6.0])], 4);

        static::assertSame([10.0, 20.0, null, null], $sheets->plot($sheets->sheets[0])->series[0]->values);
        static::assertSame([1.0, 2.0, 3.0, 4.0], $sheets->plot($sheets->sheets[1])->series[0]->values);
    }

    public function testAPointTellsTheValueOfABucketAndWhatWentWrongInIt(): void
    {
        $sheets = self::sheets([self::sheet([null, 100.0, 200.0, 50.0], [2 => ['tone' => 'bad', 'text' => '1 no answer · 2 × 4xx'], 0 => ['tone' => 'warn', 'text' => '1 × 5xx']])], 4);

        static::assertSame([null, [50.0, '100 ms'], [0.0, '200 ms · 1 no answer · 2 × 4xx'], [75.0, '50 ms']], $sheets->points($sheets->sheets[0]));
    }

    public function testACellIsDrawnForEachBucketThatHoldsAValueTheTallerTheWorse(): void
    {
        $values = array_fill(0, 60, null);
        $values[0] = 10.0;
        $values[12] = 0.0;
        $values[59] = 30.0;
        $sheets = self::sheets([self::sheet($values, [12 => ['tone' => 'warn', 'text' => '1 × 4xx'], 59 => ['tone' => 'bad', 'text' => '1 no answer'], 30 => ['tone' => 'bad', 'text' => '1 no answer']])]);

        static::assertSame(
            [['x' => -4.0, 'y' => 3, 'height' => 4, 'tone' => 'ok'], ['x' => 118.03, 'y' => 1.5, 'height' => 7, 'tone' => 'warn'], ['x' => 596.0, 'y' => 0, 'height' => 10, 'tone' => 'bad']],
            $sheets->cells($sheets->sheets[0]),
        );
        static::assertSame(2.1695, $sheets->gap());
    }

    public function testTheTimesAreTheFirstTheMiddleAndTheLastBucket(): void
    {
        static::assertSame([1_800_000_000 - 59 * 60, 1_800_000_000 - 29 * 60, 1_800_000_000], self::sheets([])->times());
        static::assertSame([], self::sheets([], 1)->times());
    }

    public function testASheetThatStacksPartsDrawsBarsOnItsOwnScaleAndNamesThemOnce(): void
    {
        $parts = static fn(array $hits, array $misses): array => [new PlotSeries('hits', 'Hits', $hits, hint: 'Found.'), new PlotSeries('misses', 'Misses', $misses)];
        $sheets = new Sheets(
            'pools',
            'Pools',
            [
                new Sheet('h1', 'cache.app', 'ok', [], '75 %', [], [], share: 0.75, parts: $parts([6, 0, 3], [2, 0, 1, 9, 9])),
                new Sheet('h2', 'app.big', 'ok', [], '99 %', [], [], share: 0.99, parts: $parts([400, 380, 390, 410], [0, 4, 0, 2])),
            ],
            [],
            'Hit rate',
            'hit rate',
            'count',
            [],
            1_800_000_000,
            60,
            4,
            'Reads',
        );
        $plot = $sheets->plot($sheets->sheets[0]);

        static::assertSame(['pools-h1', Plot::BARS, 'count', 'Reads of cache.app'], [$plot->id, $plot->kind, $plot->unit, $plot->label]);
        static::assertSame([['hits', [6, 0, 3, 0]], ['misses', [2, 0, 1, 9]]], array_map(static fn(PlotSeries $series): array => [$series->kind, $series->values], $plot->series));
        static::assertSame([[20.0, 'Hits 6 · Misses 2'], [100.0, '0'], [60.0, 'Hits 3 · Misses 1'], [10.0, 'Misses 9']], $sheets->points($sheets->sheets[0]));
        static::assertGreaterThan($plot->top(), $sheets->plot($sheets->sheets[1])->top());
        static::assertSame([['hits', 'Hits', 'Found.'], ['misses', 'Misses', null]], array_map(static fn(PlotKey $key): array => [$key->kind, $key->label, $key->hint], $sheets->keys()));
        static::assertSame([], self::sheets([self::sheet([1.0])])->keys());
    }

    /**
     * @param list<Sheet>  $sheets
     * @param int<1, max>  $length
     */
    private static function sheets(array $sheets, int $length = 60): Sheets
    {
        return new Sheets('hosts', 'Hosts', $sheets, ['avg' => 'Avg'], 'Average time of a call', 'avg', 'duration', ['ok' => 'Answered', 'warn' => '4xx or 5xx', 'bad' => 'No answer'], 1_800_000_000, 60, $length);
    }

    /**
     * @param list<int|float|null>                                $values
     * @param array<int, array{tone: 'warn'|'bad', text: string}> $problems
     */
    private static function sheet(array $values, array $problems = [], string $key = 'h1', string $name = 'a.example'): Sheet
    {
        return new Sheet($key, $name, 'ok', [], '10 ms', [], $values, $problems);
    }
}
