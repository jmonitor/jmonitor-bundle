<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\DisplayReader;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use PHPUnit\Framework\TestCase;

final class DisplayReaderTest extends TestCase
{
    private const NOW = 1800000000;

    public function testAReportAskedTwiceIsReadOnce(): void
    {
        $inner = new FixedReader(static fn(): Report => new Report());
        $reader = new DisplayReader($inner);

        $first = $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request));

        static::assertSame($first, $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request)));
        static::assertNotSame($first, $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request, limit: 5)));
        static::assertNotSame($first, $reader->read(new ReportQuery(Period::SixHours, self::NOW, Family::Request)));
        static::assertNotSame($first, $reader->read(new ReportQuery(Period::OneHour, self::NOW + 1, Family::Request)));
        static::assertCount(4, $inner->queries);
        static::assertFalse($reader->failed());
    }

    public function testTheTotalsAskedTwiceAreReadOnce(): void
    {
        $inner = new FixedReader(totals: [Metric::REQUEST_SLOW => new MetricValue(2, 0.0, 0.0)]);
        $reader = new DisplayReader($inner);

        $first = $reader->totals(Period::OneHour, self::NOW, [Metric::REQUEST_SLOW]);

        static::assertSame($first, $reader->totals(Period::OneHour, self::NOW, [Metric::REQUEST_SLOW]));
        static::assertSame(2, $first->types[Metric::REQUEST_SLOW]->count);
        static::assertNotSame($first, $reader->totals(Period::OneHour, self::NOW, [Metric::REQUEST_SLOW, Metric::QUERY_SLOW]));
        static::assertNotSame($first, $reader->totals(Period::OneHour, self::NOW, [Metric::REQUEST_SLOW], [Metric::REQUEST_SLOW]));
        static::assertCount(3, $inner->totalRequests);
    }

    public function testATimelineAskedTwiceIsReadOnce(): void
    {
        $inner = new FixedReader();
        $reader = new DisplayReader($inner);

        $first = $reader->timeline(Period::OneHour, self::NOW, [Metric::REQUEST_DURATION]);

        static::assertSame($first, $reader->timeline(Period::OneHour, self::NOW, [Metric::REQUEST_DURATION]));
        static::assertNotSame($first, $reader->timeline(Period::OneHour, self::NOW, [Metric::REQUEST_DURATION, Metric::REQUEST_SLOW]));
        static::assertNotSame($first, $reader->timeline(Period::SixHours, self::NOW, [Metric::REQUEST_DURATION]));
        static::assertCount(3, $inner->timelineRequests);
    }

    public function testTheLabelsAreAskedEachTime(): void
    {
        $inner = new FixedReader(labels: ['h1' => 'GET app_home']);
        $reader = new DisplayReader($inner);

        static::assertSame(['h1' => 'GET app_home'], $reader->labels(['h1', 'h2']));
        static::assertSame([['h1', 'h2']], $inner->labelRequests);
    }

    public function testAReadThatThrowsIsRememberedAndAskedAgain(): void
    {
        $inner = new ThrowingTotals(new \RuntimeException('Gone'));
        $reader = new DisplayReader($inner);

        static::assertFalse($reader->failed());

        foreach ([
            static fn() => $reader->totals(Period::OneHour, self::NOW, [Metric::REQUEST_SLOW]),
            static fn() => $reader->totals(Period::OneHour, self::NOW, [Metric::REQUEST_SLOW]),
            static fn() => $reader->read(new ReportQuery(Period::OneHour, self::NOW, Family::Request)),
            static fn() => $reader->labels(['h1']),
            static fn() => $reader->timeline(Period::OneHour, self::NOW, [Metric::REQUEST_DURATION]),
        ] as $read) {
            try {
                $read();
                static::fail('The read did not throw.');
            } catch (\RuntimeException $e) {
                static::assertSame('Gone', $e->getMessage());
            }
        }

        static::assertTrue($reader->failed());
        static::assertSame(2, $inner->calls, 'a failure is not kept in place of a value');
    }
}
