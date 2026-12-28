<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Track;
use Jmonitor\JmonitorBundle\Dashboard\View\TrackScale;
use PHPUnit\Framework\TestCase;

final class TrackTest extends TestCase
{
    public function testABandCoversEachRunOfActiveBuckets(): void
    {
        $active = array_fill(0, 60, false);
        foreach ([0, 1, 2, 10, 58, 59] as $rank) {
            $active[$rank] = true;
        }

        static::assertSame(
            [['x' => 0.0, 'width' => 30.0], ['x' => 100.0, 'width' => 10.0], ['x' => 580.0, 'width' => 20.0]],
            (new Track($active, [], 'Active in 6 of 60 intervals'))->bands(),
        );
        static::assertSame([], (new Track(array_fill(0, 60, false), [], ''))->bands());
        static::assertSame([['x' => 0.0, 'width' => 600.0]], (new Track(array_fill(0, 60, true), [], ''))->bands());
        static::assertSame([], (new Track([], [], ''))->bands());
    }

    public function testAMarkStandsInItsBucketTheTallerTheWorse(): void
    {
        $track = new Track(array_fill(0, 60, true), [
            1 => ['tone' => 'warn', 'text' => '1 slow request'],
            59 => ['tone' => 'bad', 'text' => '2 server errors'],
            60 => ['tone' => 'bad', 'text' => 'out of the period'],
        ], '');

        static::assertSame([
            ['x' => 11.0, 'y' => 3, 'width' => 8.0, 'height' => 12, 'tone' => 'warn', 'text' => '1 slow request'],
            ['x' => 591.0, 'y' => 0, 'width' => 8.0, 'height' => 18, 'tone' => 'bad', 'text' => '2 server errors'],
        ], $track->marks());
        static::assertGreaterThan(Track::BAND, Track::HEIGHTS['warn']);
        static::assertGreaterThan(Track::HEIGHTS['warn'], Track::HEIGHTS['bad']);
    }

    public function testACellReadsItsTrackAloud(): void
    {
        $track = new Track([true, false], [], 'Active in 1 of 2 intervals');
        $cell = Cell::track($track);

        static::assertSame(['track', 'Active in 1 of 2 intervals', $track], [$cell->kind, $cell->text, $cell->track]);
    }

    public function testTheScaleSpreadsItsInstantsFromTheFirstBucketToTheLast(): void
    {
        $scale = TrackScale::over(1800000000, 60, 60, ['band' => 'Active', 'bad' => 'Server error']);

        static::assertSame([1800000000 - 59 * 60, 1800000000 - 29 * 60, 1800000000], $scale->times);
        static::assertSame(['band' => 'Active', 'bad' => 'Server error'], $scale->keys);
        static::assertSame([], TrackScale::over(1800000000, 60, 1, [])->times);
    }
}
