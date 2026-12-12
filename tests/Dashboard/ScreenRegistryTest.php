<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\ScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRegistry;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use PHPUnit\Framework\TestCase;

final class ScreenRegistryTest extends TestCase
{
    public function testAvailableScreensKeepTheirOrder(): void
    {
        $registry = new ScreenRegistry([new StubScreen('requests'), new StubScreen('queries'), new StubScreen('cache')]);

        static::assertSame(['requests', 'queries', 'cache'], array_map(static fn(ScreenInterface $screen): string => $screen->id(), $registry->available()));
    }

    public function testAnUnavailableScreenIsHidden(): void
    {
        $registry = new ScreenRegistry([new StubScreen('requests'), new StubScreen('queries', available: false), new StubScreen('cache')]);

        static::assertSame(['requests', 'cache'], array_map(static fn(ScreenInterface $screen): string => $screen->id(), $registry->available()));
        static::assertNull($registry->get('queries'));
        static::assertNull($registry->get('nope'));
        static::assertSame('cache', $registry->get('cache')?->id());
    }

    public function testTheDefaultScreenIsTheFirstAvailableOne(): void
    {
        $registry = new ScreenRegistry((static function () {
            yield new StubScreen('queries', available: false);
            yield new StubScreen('requests');
            yield new StubScreen('cache');
        })());

        static::assertSame('requests', $registry->default()->id());
        static::assertSame('requests', $registry->default()->id());
    }

    public function testTheDefaultScreenIsTheFirstAvailableWhateverTheStorage(): void
    {
        $composed = new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('commands')]);

        static::assertSame('requests', (new ScreenRegistry([new StubScreen('requests'), new StubBlockScreen('probe')]))->default()->id());
        static::assertSame('background', (new ScreenRegistry([$composed, new StubScreen('requests'), new StubBlockScreen('probe')]))->default()->id());
        static::assertSame('probe', (new ScreenRegistry([new StubScreen('requests', available: false), new StubBlockScreen('probe')]))->default()->id());
    }

    public function testWithoutAvailableScreenThereIsNoDefault(): void
    {
        $this->expectException(\LogicException::class);

        (new ScreenRegistry([new StubScreen('requests', available: false)]))->default();
    }
}
