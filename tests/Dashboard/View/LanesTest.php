<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Lane;
use Jmonitor\JmonitorBundle\Dashboard\View\Lanes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LanesTest extends TestCase
{
    /**
     * @param list<int>    $steps
     * @param list<string> $scale
     */
    #[DataProvider('peaks')]
    public function testTheLevelsCutThePeakOfTheLanesInFour(int $peak, array $steps, array $scale): void
    {
        $lanes = self::lanes([self::lane([3 => $peak, 4 => 1]), self::lane([7 => 1])], [3 => 1_000_000]);

        static::assertSame($steps, $lanes->steps());
        static::assertSame($scale, $lanes->scale());
    }

    /** @return iterable<string, array{int, list<int>, list<string>}> */
    public static function peaks(): iterable
    {
        yield 'one' => [1, [1, 2, 3, 4], ['1', '2', '3', '4+']];
        yield 'four' => [4, [1, 2, 3, 4], ['1', '2', '3', '4+']];
        yield 'five' => [5, [1, 2, 3, 4], ['1', '2', '3', '4+']];
        yield 'seven' => [7, [1, 2, 4, 6], ['1', '2–3', '4–5', '6+']];
        yield 'forty' => [40, [1, 11, 21, 31], ['1–10', '11–20', '21–30', '31+']];
        yield 'thousands' => [6000, [1, 1501, 3001, 4501], ['1–1,500', '1,501–3,000', '3,001–4,500', '4,501+']];
    }

    public function testTheScaleOfLanesWithoutACountStartsAtOne(): void
    {
        static::assertSame(['1', '2', '3', '4+'], self::lanes([])->scale());
        static::assertSame(['1', '2', '3', '4+'], self::lanes([self::lane([])])->scale());
    }

    public function testACellIsDrawnForEachBucketThatCountsCentredOnIt(): void
    {
        $lanes = self::lanes([self::lane([59 => 40, 0 => 1, 30 => 11, 31 => 0, 12 => 30, 60 => 9, -1 => 9]), self::lane([])]);

        static::assertSame(
            [['x' => -4.0, 'level' => 1], ['x' => 118.03, 'level' => 3], ['x' => 301.08, 'level' => 2], ['x' => 596.0, 'level' => 4]],
            $lanes->cells($lanes->lanes[0]),
        );
        static::assertSame([], $lanes->cells($lanes->lanes[1]));
        static::assertSame(2.1695, $lanes->gap());
    }

    public function testAPointTellsWhatABucketCounts(): void
    {
        $lanes = self::lanes([self::lane([1 => 1200, 2 => 0])], [0 => 50, 2 => 100, 3 => 1], 4);

        static::assertSame([null, [5, '1,200'], null, null], $lanes->points($lanes->lanes[0]));
        static::assertSame([[50.0, '50'], null, [0.0, '100'], [96.0, '1']], $lanes->points($lanes->total));
    }

    public function testTheBarsOfTheTotalFillTheHeightAndStayVisible(): void
    {
        $lanes = self::lanes([], [0 => 50, 2 => 100, 3 => 1], 4);

        static::assertSame(
            [['x' => -4.0, 'y' => 50.0, 'height' => 50.0], ['x' => 396.0, 'y' => 0.0, 'height' => 100.0], ['x' => 596.0, 'y' => 96.0, 'height' => 4.0]],
            $lanes->bars(),
        );
        static::assertSame([], self::lanes([])->bars());
    }

    public function testAStripIsSpokenByItsPeak(): void
    {
        $lanes = self::lanes([self::lane([2 => 3, 5 => 1500]), self::lane([])]);

        static::assertSame('At most 1,500 per minute', $lanes->spoken($lanes->lanes[0]));
        static::assertSame('At most 0 per minute', $lanes->spoken($lanes->lanes[1]));
        static::assertSame([1500, 0], [$lanes->lanes[0]->peak(), $lanes->lanes[1]->peak()]);
    }

    public function testTheTimesSpreadFromTheFirstBucketToTheLast(): void
    {
        static::assertSame([1800000000 - 59 * 60, 1800000000 - 29 * 60, 1800000000], self::lanes([])->times());
        static::assertSame([], self::lanes([], length: 1)->times());
    }

    public function testTheNounOfTheKeysThatAreNotListed(): void
    {
        $lanes = new Lanes('exceptions', 'Exceptions by class', [new Column('name', 'Name', false)], self::lane([]), [], 'Per minute', 1800000000, 60, 60, 3, 'class', 'classes');

        static::assertSame(['class', 'classes'], [$lanes->nounFor(1), $lanes->nounFor(3)]);
        static::assertSame(['row', 'rows'], [self::lanes([])->nounFor(1), self::lanes([])->nounFor(2)]);
    }

    /**
     * @param list<Lane>      $lanes
     * @param array<int, int> $total
     * @param int<1, max>     $length
     */
    private static function lanes(array $lanes, array $total = [], int $length = 60): Lanes
    {
        return new Lanes('exceptions', 'Exceptions by class', [new Column('name', 'Name', false)], self::lane($total), $lanes, 'Per minute', 1800000000, 60, $length);
    }

    /** @param array<int, int> $counts */
    private static function lane(array $counts): Lane
    {
        return new Lane('k', ['name' => new Cell('A')], $counts);
    }
}
