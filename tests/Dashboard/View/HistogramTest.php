<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Histogram;
use Jmonitor\JmonitorBundle\Dashboard\View\HistogramBar;
use PHPUnit\Framework\TestCase;

final class HistogramTest extends TestCase
{
    public function testTheBarsShareTheWidthAndTheTallestFillsTheHeight(): void
    {
        $histogram = new Histogram('Requests by response time', [new HistogramBar('10 ms', 0, '0'), new HistogramBar('25 ms', 50, '50'), new HistogramBar('more', 100, '100')], 1, 'slow');
        $columns = $histogram->columns();
        $levels = $histogram->levels();

        static::assertSame([0.0, 42.0, 84.0], array_column($columns, 'height'));
        static::assertSame([(float) $levels['base'], $levels['base'] - 42.0, $levels['base'] - 84.0], array_column($columns, 'top'));
        static::assertSame([16.667, 50.0, 83.333], array_column($columns, 'middle'));
        static::assertSame([27.333, 27.333, 27.333], array_column($columns, 'width'));
        static::assertSame(66.667, $histogram->limitAt());
        static::assertLessThan($levels['limit'], $levels['marks'], 'the word of the limit stands on a line of its own, under the marks');
        static::assertLessThan($levels['base'] - 84.0, $levels['limit']);
        static::assertLessThan(Histogram::HEIGHT, $levels['bounds']);
    }

    public function testABarThatCountsOneStaysVisibleBesideATallOne(): void
    {
        $columns = (new Histogram('Requests', [new HistogramBar('10 ms', 1, '1'), new HistogramBar('25 ms', 5000, '5,000')]))->columns();

        static::assertSame(2.0, $columns[0]['height']);
    }

    public function testWithoutABoundAtTheLimitNoLimitIsDrawn(): void
    {
        static::assertNull((new Histogram('Requests', [new HistogramBar('10 ms', 1, '1')]))->limitAt());
        static::assertNull((new Histogram('Requests', [new HistogramBar('10 ms', 1, '1')], 4, 'slow'))->limitAt());
    }
}
