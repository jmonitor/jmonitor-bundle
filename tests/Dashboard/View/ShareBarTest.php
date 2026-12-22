<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareTick;
use PHPUnit\Framework\TestCase;

final class ShareBarTest extends TestCase
{
    public function testThePartsFillTheBarInTheirOrder(): void
    {
        self::assertSame(
            [['kind' => 'used', 'x' => 0.0, 'width' => 150.0], ['kind' => 'spare', 'x' => 150.0, 'width' => 50.0], ['kind' => 'free', 'x' => 200.0, 'width' => 200.0]],
            self::bar(150, 50, 200)->segments(),
        );
    }

    public function testAPartThatCountsNoneIsNotDrawn(): void
    {
        self::assertSame(
            [['kind' => 'used', 'x' => 0.0, 'width' => 150.0], ['kind' => 'free', 'x' => 150.0, 'width' => 250.0]],
            self::bar(150, 0, 250)->segments(),
        );
        self::assertSame([['kind' => 'spare', 'x' => 0.0, 'width' => 400.0]], self::bar(0, 12, 0)->segments());
        self::assertSame([], self::bar(0, 0, 0)->segments());
        self::assertSame([], self::bar(-3, 0, 0)->segments());
    }

    public function testAPartTooSmallToSeeStaysVisibleAndTheLargestGivesUpItsRoom(): void
    {
        $segments = self::bar(3, 47, 9_950)->segments();

        self::assertSame([8.0, 8.0, 384.0], array_column($segments, 'width'));
        self::assertSame([0.0, 8.0, 16.0], array_column($segments, 'x'));
        self::assertSame((float) ShareBar::WIDTH, array_sum(array_column($segments, 'width')));
    }

    public function testATickEndsWhereItsCountDoes(): void
    {
        self::assertNull(self::bar(150, 50, 200)->tickAt(), 'no tick is asked for');
        self::assertSame(297.0, self::bar(150, 50, 200, 300)->tickAt(), 'three quarters of the bar, less its own width');
        self::assertSame(147.0, self::bar(150, 50, 200, 150)->tickAt(), 'on the end of the part it equals');
    }

    public function testATickStaysOnTheBar(): void
    {
        self::assertSame(397.0, self::bar(150, 50, 200, 400)->tickAt());
        self::assertSame(397.0, self::bar(150, 50, 200, 401)->tickAt(), 'a count past the whole is drawn at its end');
        self::assertSame(5.0, self::bar(3, 47, 9_950, 4)->tickAt(), 'never before the end of a part kept visible');
        self::assertNull(self::bar(150, 50, 200, 0)->tickAt());
        self::assertNull(self::bar(0, 0, 0, 3)->tickAt(), 'nothing is drawn without a whole');
    }

    private static function bar(int $used, int $spare, int $free, ?int $tick = null): ShareBar
    {
        return new ShareBar('Slots', [
            new SharePart('used', 'Busy', $used, (string) $used),
            new SharePart('spare', 'Idle', $spare, (string) $spare),
            new SharePart('free', 'Open slots', $free, (string) $free),
        ], 'info', tick: $tick === null ? null : new ShareTick('Peak', $tick, (string) $tick));
    }
}
