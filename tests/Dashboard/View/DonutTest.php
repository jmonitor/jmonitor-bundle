<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Donut;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareLine;
use PHPUnit\Framework\TestCase;

final class DonutTest extends TestCase
{
    public function testTheArcsFollowOneAnotherFromTheTopWithAGapBetweenThem(): void
    {
        $donut = new Donut('Queries', '200', 'queries', [
            new ShareLine('select', 'SELECT', 150, '150', 75.0, '75 %'),
            new ShareLine('insert', 'INSERT', 0, '0', 0.0, '0 %'),
            new ShareLine('update', 'UPDATE', 50, '50', 25.0, '25 %'),
        ]);

        static::assertSame(
            [
                ['kind' => 'select', 'length' => 74.2, 'offset' => 24.6],
                ['kind' => 'update', 'length' => 24.2, 'offset' => -50.4],
            ],
            $donut->slices(),
        );
    }

    public function testAPartAloneClosesTheRing(): void
    {
        $donut = new Donut('Queries', '9', 'queries', [new ShareLine('select', 'SELECT', 9, '9', 100.0, '100 %'), new ShareLine('other', 'Other', 0, '0', 0.0, '0 %')]);

        static::assertSame([['kind' => 'select', 'length' => 100.0, 'offset' => 25.0]], $donut->slices());
    }

    public function testAPartThinnerThanTheGapHasNoArcAndKeepsItsRoom(): void
    {
        $donut = new Donut('Queries', '1,000', 'queries', [
            new ShareLine('select', 'SELECT', 499, '499', 49.9, '49.9 %'),
            new ShareLine('delete', 'DELETE', 2, '2', 0.2, '0.2 %'),
            new ShareLine('other', 'Other', 499, '499', 49.9, '49.9 %'),
        ]);

        static::assertSame(
            [
                ['kind' => 'select', 'length' => 49.1, 'offset' => 24.6],
                ['kind' => 'other', 'length' => 49.1, 'offset' => -25.5],
            ],
            $donut->slices(),
        );
        static::assertSame([], (new Donut('Queries', '0', 'queries', []))->slices());
    }
}
