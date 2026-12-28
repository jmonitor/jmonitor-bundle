<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Pulse;
use PHPUnit\Framework\TestCase;

final class PulseTest extends TestCase
{
    public function testABucketWithoutValueNorToneHasNoBar(): void
    {
        $bars = (new Pulse([0, 4, 0, 2], [], [1 => '4 handled', 3 => '2 handled'], 'Handled in 2 of 4 intervals'))->bars();

        static::assertSame([[165.0, '4 handled'], [465.0, '2 handled']], array_map(static fn(array $bar): array => [$bar['x'], $bar['text']], $bars));
        static::assertSame([120.0, 120.0], array_column($bars, 'width'));
    }

    public function testABarIsAsHighAsItsValueAgainstTheHighestOfTheRow(): void
    {
        $bars = (new Pulse([19, 38, 2], [], [], ''))->bars();

        static::assertSame([10.0, 19.0, 3.0], array_column($bars, 'height'), 'the lowest bar stays visible');
        static::assertSame([15.0, 6.0, 22.0], array_column($bars, 'y'));
        static::assertSame([null, null, null], array_column($bars, 'tone'));
    }

    public function testABarWithAToneIsNeverLowerThanItsToneAsksFor(): void
    {
        $bars = (new Pulse([100, 1, 1, 0], [1 => 'warn', 2 => 'bad', 3 => 'bad'], [], ''))->bars();

        static::assertSame([[19.0, null], [10.0, 'warn'], [19.0, 'bad'], [19.0, 'bad']], array_map(static fn(array $bar): array => [$bar['height'], $bar['tone']], $bars));
    }

    public function testARowWithoutValueHasNoBar(): void
    {
        static::assertSame([], (new Pulse([0, 0, 0], [], [], ''))->bars());
        static::assertSame([], (new Pulse([], [], [], ''))->bars());
    }
}
