<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotKey;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use PHPUnit\Framework\TestCase;

final class PlotTest extends TestCase
{
    private const LAST = 1800000000;

    public function testTheScaleEndsOnARoundValueAboveEveryValue(): void
    {
        $plot = self::area([0, 61, 12]);

        static::assertSame(100.0, $plot->top());
        static::assertSame([['at' => 100.0, 'text' => '0'], ['at' => 50.0, 'text' => '50'], ['at' => 0.0, 'text' => '100']], $plot->ticks());
        static::assertSame('Requests over the period, peak 61', $plot->spoken());
    }

    public function testAPlotWithoutValueKeepsAScale(): void
    {
        $plot = self::area([0, 0, 0]);

        static::assertSame(1.0, $plot->top());
        static::assertSame(['0', '1'], array_column($plot->ticks(), 'text'));
        static::assertSame('Requests over the period, peak 0', $plot->spoken());
    }

    public function testOneSeriesAloneHasNoLegend(): void
    {
        static::assertSame([], self::area([1, 2])->keys());
    }

    public function testTheLinesAreDrawnOnOneScaleTheFirstAbove(): void
    {
        $plot = self::durations([120.0, null, 300.0], [200.0, null, 480.0]);

        static::assertSame(600.0, $plot->top());
        static::assertSame(['0', '200 ms', '400 ms', '600 ms'], array_column($plot->ticks(), 'text'));
        $lines = $plot->lines();
        static::assertSame(['p95', 'average'], array_column($lines, 'kind'));
        static::assertNull($lines[0]['area']);
        static::assertIsString($lines[1]['area']);
        static::assertSame([], $plot->bars());
        static::assertSame([[66.67, 'Average 120 ms · p95 200 ms'], null, [20.0, 'Average 300 ms · p95 480 ms']], $plot->points());
    }

    public function testTheLimitIsOnlyDrawnAndNamedWhileTheScaleReachesIt(): void
    {
        $under = self::durations([120.0], [480.0]);
        $over = self::durations([120.0], [1500.0]);

        static::assertNull($under->limitAt());
        static::assertSame(['average', 'p95'], array_map(static fn(PlotKey $key): string => $key->kind, $under->keys()));
        static::assertSame(1500.0, $over->top());
        static::assertSame(33.33, $over->limitAt());
        static::assertSame([['average', 'Average'], ['p95', 'p95'], ['limit', 'slow']], array_map(static fn(PlotKey $key): array => [$key->kind, $key->label], $over->keys()));
        static::assertSame([null, null, null], array_map(static fn(PlotKey $key): ?string => $key->toggle, $over->keys()));
    }

    public function testTheBarsAreStackedInTheOrderOfTheSeries(): void
    {
        $plot = self::statuses(['2xx' => [8, 0], '5xx' => [2, 1]]);

        static::assertSame(10.0, $plot->top());
        static::assertSame([], $plot->lines());
        static::assertSame([
            ['kind' => '2xx', 'x' => -168.0, 'y' => 20.0, 'width' => 336.0, 'height' => 80.0],
            ['kind' => '5xx', 'x' => -168.0, 'y' => 0.0, 'width' => 336.0, 'height' => 18.5],
            ['kind' => '5xx', 'x' => 432.0, 'y' => 90.0, 'width' => 336.0, 'height' => 10.0],
        ], $plot->bars());
        static::assertSame([[0.0, '2xx 8 · 5xx 2'], [90.0, '5xx 1']], $plot->points());
        static::assertSame('Responses over the period: 2xx, 5xx, peak 10', $plot->spoken());
    }

    public function testAHiddenSeriesLeavesTheBarsAndTheScale(): void
    {
        $plot = self::statuses(['2xx' => [8, 0], '5xx' => [2, 1]], ['2xx']);

        static::assertSame(2.0, $plot->top());
        static::assertSame([
            ['kind' => '5xx', 'x' => -168.0, 'y' => 0.0, 'width' => 336.0, 'height' => 100.0],
            ['kind' => '5xx', 'x' => 432.0, 'y' => 50.0, 'width' => 336.0, 'height' => 50.0],
        ], $plot->bars());
        static::assertSame([[0.0, '5xx 2'], [50.0, '5xx 1']], $plot->points());
        static::assertSame('Responses over the period: 5xx, peak 2', $plot->spoken());
    }

    public function testEverySeriesHiddenLeavesAnEmptyPlotThatSaysSo(): void
    {
        $plot = self::statuses(['2xx' => [8, 0], '5xx' => [2, 1]], ['2xx', '5xx']);

        static::assertSame([], $plot->bars());
        static::assertSame([null, null], $plot->points());
        static::assertSame('Responses over the period: nothing shown', $plot->spoken());
    }

    public function testAPartThatCountsOneStaysVisibleUnderATallBar(): void
    {
        $bars = self::statuses(['2xx' => [1000, 0], '5xx' => [1, 0]])->bars();

        static::assertSame(['2xx', '5xx'], array_column($bars, 'kind'));
        static::assertSame(2.0, $bars[1]['height']);
        static::assertSame('0', self::statuses(['2xx' => [1000, 0], '5xx' => [1, 0]])->points()[1][1] ?? null);
    }

    public function testAKeyAsksForTheSeriesHiddenOnceItIsClicked(): void
    {
        $plot = self::statuses(['2xx' => [1], '3xx' => [1], '4xx' => [1], '5xx' => [1]], ['3xx']);

        static::assertSame(
            [['2xx', true, '2xx,3xx'], ['3xx', false, ''], ['4xx', true, '3xx,4xx'], ['5xx', true, '3xx,5xx']],
            array_map(static fn(PlotKey $key): array => [$key->kind, $key->shown, $key->toggle], $plot->keys()),
        );
    }

    public function testTheTimesSpreadFromTheFirstBucketToTheLast(): void
    {
        $plot = self::area(array_fill(0, 60, 1));

        static::assertSame([self::LAST - 59 * 60, self::LAST - 44 * 60, self::LAST - 29 * 60, self::LAST - 15 * 60, self::LAST], $plot->times());
        static::assertSame([], self::area([1])->times());
    }

    public function testTheStripCentresACellOnEachBucketWhereSomethingWentWrongTheTallerTheWorse(): void
    {
        $plot = new Plot('flow', 'Messages', Plot::LINES, [new PlotSeries('handled', 'Handled', [4, 0, 2, 6, 1], filled: true), new PlotSeries('sent', 'Sent', [4, 1, 2, 5, 1])], self::LAST, 60, problems: [
            0 => ['tone' => 'warn', 'text' => '1 retried'],
            3 => ['tone' => 'bad', 'text' => '2 failed · 1 retried'],
            9 => ['tone' => 'bad', 'text' => 'outside the period'],
        ], problemKeys: ['warn' => 'Retried', 'bad' => 'Failed']);

        static::assertSame([
            ['x' => -4.0, 'y' => 1.5, 'height' => 7, 'tone' => 'warn'],
            ['x' => 446.0, 'y' => 0, 'height' => 10, 'tone' => 'bad'],
        ], $plot->cells());
        static::assertSame(142.0, $plot->stripGap());
        static::assertSame(['Handled 4 · Sent 4 · 1 retried', 'Handled 0 · Sent 1', 'Handled 6 · Sent 5 · 2 failed · 1 retried'], array_column([$plot->points()[0], $plot->points()[1], $plot->points()[3]], 1));
    }

    public function testAPlotWithoutProblemHasNoCell(): void
    {
        static::assertSame([], self::area([1, 2, 3])->cells());
    }

    /** @param list<int> $values */
    private static function area(array $values): Plot
    {
        return new Plot('requests', 'Requests', Plot::AREA, [new PlotSeries('requests', 'Requests', $values, filled: true)], self::LAST, 60);
    }

    /**
     * @param list<?float> $average
     * @param list<?float> $p95
     */
    private static function durations(array $average, array $p95): Plot
    {
        return new Plot('time', 'Response time', Plot::LINES, [new PlotSeries('average', 'Average', $average, filled: true), new PlotSeries('p95', 'p95', $p95)], self::LAST, 60, 'duration', 1000.0, 'slow');
    }

    /**
     * @param non-empty-array<string, list<int>> $families
     * @param list<string>                       $hidden
     */
    private static function statuses(array $families, array $hidden = []): Plot
    {
        $series = [];
        foreach ($families as $family => $values) {
            $series[] = new PlotSeries($family, $family, $values, hidden: \in_array($family, $hidden, true));
        }

        return new Plot('responses', 'Responses', Plot::BARS, $series, self::LAST, 60, parameter: 'hide');
    }
}
