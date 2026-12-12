<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Stack\Screen\Detail\Sections;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;

final class SectionsTest extends TestCase
{
    private const NBSP = "\u{00A0}";

    public function testTheTimeOfAReadIsWrittenTheSameInTheHeadOnACheckAndOnABox(): void
    {
        self::assertSame('read 2' . self::NBSP . 'min ago', Sections::read(Snapshots::NOW - 125, Snapshots::NOW));
        self::assertSame('read 12' . self::NBSP . 's ago', Sections::read(Snapshots::NOW - 12, Snapshots::NOW));
        self::assertSame('read just now', Sections::read(Snapshots::NOW, Snapshots::NOW));
        self::assertSame('read earlier', Sections::read(null, Snapshots::NOW));
        self::assertSame('More figures', Sections::MORE);
    }
}
