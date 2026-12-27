<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Storage\Read;

use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;
use PHPUnit\Framework\TestCase;

final class TimelineTest extends TestCase
{
    public function testABucketWithoutEntryCountsZeroAndHasNoValue(): void
    {
        $value = new MetricValue(3, 90.0, 50.0);
        $timeline = new Timeline(['request.duration' => [1 => $value]], 1800000000, 60, 3);

        static::assertSame([0, 3, 0], $timeline->counts('request.duration'));
        static::assertSame([0, 0, 0], $timeline->counts('request.slow'));
        static::assertSame($value, $timeline->at('request.duration', 1));
        static::assertNull($timeline->at('request.duration', 0));
        static::assertNull($timeline->at('request.slow', 1));
    }

    public function testTheCountsOfOneBucketAreReadByTheEndOfTheirType(): void
    {
        $timeline = new Timeline([
            'request.duration_le.10' => [0 => new MetricValue(4, 0.0, 0.0), 2 => new MetricValue(1, 0.0, 0.0)],
            'request.duration_le.inf' => [2 => new MetricValue(2, 0.0, 0.0)],
            'request.duration' => [2 => new MetricValue(3, 0.0, 0.0)],
        ], 1800000000, 60, 3);

        static::assertSame(['10' => 1, 'inf' => 2], $timeline->countsByPrefix('request.duration_le.', 2));
        static::assertSame(['10' => 4], $timeline->countsByPrefix('request.duration_le.', 0));
        static::assertSame([], $timeline->countsByPrefix('request.duration_le.', 1));
    }
}
