<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\RecentMemory;
use PHPUnit\Framework\TestCase;

final class RecentMemoryTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testItAveragesTheLastTenFullMinutesThatHaveAMeasure(): void
    {
        $reader = new FixedReader();
        $reader->averages = [Metric::SYSTEM_MEMORY => [...array_fill(0, 49, 10.0), 90.0, ...array_fill(0, 8, null), 80.0, 100.0]];

        self::assertSame(85.0, (new RecentMemory($reader, self::NOW))->percent('web1'));
        self::assertSame([[Period::OneHour, self::NOW, [Metric::SYSTEM_MEMORY], 'web1', 0]], $reader->averageRequests);
    }

    public function testAServerWithoutANameHasItsMeasuresToo(): void
    {
        $reader = new FixedReader();
        (new RecentMemory($reader, self::NOW))->percent(null);

        self::assertSame('', $reader->averageRequests[0][3]);
    }

    public function testThereIsNoneWithoutAMeasureInThoseMinutesNorWithoutTheStorage(): void
    {
        $reader = new FixedReader();
        $reader->averages = [Metric::SYSTEM_MEMORY => [...array_fill(0, 49, 90.0), ...array_fill(0, 10, null), 90.0]];

        self::assertNull((new RecentMemory($reader, self::NOW))->percent('web1'));
        self::assertNull((new RecentMemory(new ThrowingTotals(new \RuntimeException('Storage is down')), self::NOW))->percent('web1'));
    }
}
