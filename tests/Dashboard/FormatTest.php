<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use PHPUnit\Framework\TestCase;

final class FormatTest extends TestCase
{
    public function testDuration(): void
    {
        static::assertSame('84 ms', Format::duration(84.4));
        static::assertSame('2.8 s', Format::duration(2840));
        static::assertSame('<1 ms', Format::duration(0.4));
        static::assertSame(['10 s', '99 s'], [Format::duration(10_400), Format::duration(99_400)]);
        static::assertSame(['1 min 40 s', '16 min 10 s', '59 min 59 s'], [Format::duration(99_600), Format::duration(970_000), Format::duration(3_599_400)]);
        static::assertSame(['1 h 00 min', '8 h 20 min', '1,000 h 05 min'], [Format::duration(3_599_600), Format::duration(30_000_000), Format::duration(3_600_300_000)]);
    }

    public function testCount(): void
    {
        static::assertSame('1 server error', Format::count(1, 'server error'));
        static::assertSame('1,204 server errors', Format::count(1204, 'server error'));
        static::assertSame('0 server errors', Format::count(0, 'server error'));
        static::assertSame(['1 slow query', '2 slow queries'], [Format::count(1, 'slow query', 'slow queries'), Format::count(2, 'slow query', 'slow queries')]);
    }

    public function testNumber(): void
    {
        static::assertSame('48,210', Format::number(48210));
        static::assertSame('13.3', Format::number(40 / 3, 1));
        static::assertSame('10.0', Format::number(10, 1));
    }

    public function testPeriod(): void
    {
        static::assertSame('Last hour', Format::period(Period::OneHour));
        static::assertSame('Last 6 hours', Format::period(Period::SixHours));
        static::assertSame('Last 24 hours', Format::period(Period::OneDay));
        static::assertSame('Last 7 days', Format::period(Period::SevenDays));
    }

    public function testPercent(): void
    {
        static::assertSame('0.4 %', Format::percent(0.004));
        static::assertSame('0 %', Format::percent(0));
        static::assertSame(['92.5 %', '96 %', '100 %', '0.4 %', '0 %'], array_map(static fn(float $ratio): string => Format::percent($ratio, true), [0.925, 0.9598, 1.0, 0.004, 0.0]));
    }

    public function testAgo(): void
    {
        $now = 1800000000;

        static::assertSame('just now', Format::ago($now, $now));
        static::assertSame('just now', Format::ago($now - 4, $now));
        static::assertSame('just now', Format::ago($now + 30, $now));
        static::assertSame('5 s ago', Format::ago($now - 5, $now));
        static::assertSame('42 s ago', Format::ago($now - 42, $now));
        static::assertSame('1 min ago', Format::ago($now - 60, $now));
        static::assertSame('7 min ago', Format::ago($now - 7 * 60 - 59, $now));
        static::assertSame('3 h ago', Format::ago($now - 3 * 3600 - 3599, $now));
        static::assertSame('2 d ago', Format::ago($now - 2 * 86400 - 5, $now));
    }

    public function testLate(): void
    {
        $now = 1800000000;

        static::assertSame('5 min late', Format::late($now - 5 * 60 - 59, $now));
        static::assertSame('59 min late', Format::late($now - 3599, $now));
        static::assertSame('1 h late', Format::late($now - 3600, $now));
        static::assertSame('23 h late', Format::late($now - 86399, $now));
        static::assertSame('1 d late', Format::late($now - 86400, $now));
    }

    public function testIn(): void
    {
        $now = 1800000000;

        static::assertSame('now', Format::in($now, $now));
        static::assertSame('now', Format::in($now + 4, $now));
        static::assertSame('now', Format::in($now - 30, $now));
        static::assertSame('in 5 s', Format::in($now + 5, $now));
        static::assertSame('in 12 s', Format::in($now + 12, $now));
        static::assertSame('in 1 min', Format::in($now + 60, $now));
        static::assertSame('in 5 min', Format::in($now + 5 * 60 + 59, $now));
        static::assertSame('in 3 h', Format::in($now + 3 * 3600 + 3599, $now));
        static::assertSame('in 2 d', Format::in($now + 2 * 86400 + 5, $now));
    }
}
