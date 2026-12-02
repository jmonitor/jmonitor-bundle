<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\Sections;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;

final class SectionsTest extends TestCase
{
    private const NBSP = "\u{00A0}";

    public function testAShareOfALimitShowsItsPercentageAndDrawsIt(): void
    {
        $mark = new Mark('warn', 'Warning');

        self::assertEquals(new Figure('Memory', '92.4' . self::NBSP . '%', '236 MB of 256 MB', $mark, 92.44), Sections::percentage('Memory', 92.44, $mark, '236 MB of 256 MB'));
        self::assertEquals(new Figure('Load', '130' . self::NBSP . '%', share: 130.0), Sections::percentage('Load', 130.0));
        self::assertEquals(new Figure('Swap', '0' . self::NBSP . '%', share: 0.0), Sections::percentage('Swap', 0.0), 'a share at zero is known: it draws its empty bar');
        self::assertEquals(new Figure('Hit rate', '—', 'at the next refresh'), Sections::percentage('Hit rate', null, hint: 'at the next refresh'), 'no bar without a share');
    }

    public function testAFigureCountedAgainstALimitShowsItsCountAndSaysItsPercentageOnHoverBeforeItsHint(): void
    {
        $mark = new Mark('bad', 'Critical');
        $count = '96' . self::NBSP . '/' . self::NBSP . '100';

        self::assertEquals(new Figure('Connections', $count, '96' . self::NBSP . '%', $mark, 96.0), Sections::counted('Connections', $count, 96.0, $mark));
        self::assertEquals(new Figure('Connections', $count, '96' . self::NBSP . '%, every database of the server', share: 96.0), Sections::counted('Connections', $count, 96.0, hint: 'every database of the server'));
        self::assertEquals(new Figure('Busy', '—', '12 threads run the workers'), Sections::counted('Busy', null, 25.0, hint: '12 threads run the workers'), 'a count that is not known draws nothing and says no percentage');
        self::assertEquals(new Figure('Busy', '—'), Sections::counted('Busy', null, null));
        self::assertEquals(new Figure('Busy', $count, 'a note'), Sections::counted('Busy', $count, null, hint: 'a note'));
    }

    public function testTheTimeOfAReadIsWrittenTheSameInTheHeadOnACheckAndOnABox(): void
    {
        self::assertSame('read 2' . self::NBSP . 'min ago', Sections::read(Snapshots::NOW - 125, Snapshots::NOW));
        self::assertSame('read 12' . self::NBSP . 's ago', Sections::read(Snapshots::NOW - 12, Snapshots::NOW));
        self::assertSame('read just now', Sections::read(Snapshots::NOW, Snapshots::NOW));
        self::assertSame('read earlier', Sections::read(null, Snapshots::NOW));
        self::assertSame('More figures', Sections::MORE);
    }
}
