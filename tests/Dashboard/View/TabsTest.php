<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\ComponentPill;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\ServerCard;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\Tab;
use Jmonitor\JmonitorBundle\Dashboard\View\Tabs;
use PHPUnit\Framework\TestCase;

final class TabsTest extends TestCase
{
    public function testTheServerThenEachPillIsATabWithTheToneOfItsComponent(): void
    {
        $tabs = Tabs::of(self::stack(), ['redis', 'memcached'], null);

        static::assertNotNull($tabs);
        static::assertEquals([
            new Tab('system', 'Server', 'warn', 'dashboards/system'),
            new Tab('php', 'PHP', 'ok', 'dashboards/php'),
            new Tab('redis', 'Redis', 'bad', 'dashboards/redis', pinned: true),
        ], $tabs->tabs);
        static::assertTrue($tabs->onOverview);
    }

    public function testTheTabDisplayedIsCurrentWhetherPinnedOrNot(): void
    {
        $tabs = Tabs::of(self::stack(), ['redis'], 'php');

        static::assertNotNull($tabs);
        static::assertSame([[false, false], [false, true], [true, false]], array_map(static fn(Tab $tab): array => [$tab->pinned, $tab->current], $tabs->tabs));
        static::assertFalse($tabs->onOverview);
    }

    public function testTheRowPutsThePinnedTabsInTheOrderTheyWerePinnedThenTheOthers(): void
    {
        $tabs = Tabs::of(self::stack(), ['redis', 'memcached', 'system'], 'php');

        static::assertNotNull($tabs);
        static::assertSame(['redis', 'system', 'php'], array_map(static fn(Tab $tab): string => $tab->id, $tabs->row));
        static::assertSame(['system', 'php', 'redis'], array_map(static fn(Tab $tab): string => $tab->id, $tabs->tabs), 'the menu keeps the order of the stack');
        static::assertSame($tabs->tabs, (new Tabs($tabs->tabs))->row);
    }

    public function testTheOverviewIsNotTheTabDisplayedOnThePageOfAComponentTheStackDoesNotShow(): void
    {
        $tabs = Tabs::of(self::stack(), ['redis'], 'nginx');

        static::assertNotNull($tabs);
        static::assertFalse($tabs->onOverview);
        static::assertSame([], array_filter($tabs->tabs, static fn(Tab $tab): bool => $tab->current));
    }

    public function testAComponentWithoutADetailHasNoTabAndAStackWithoutOneHasNoRow(): void
    {
        $tabs = Tabs::of(new StackGlance(new ServerCard('ok'), [new ComponentPill('php', 'PHP', 'ok'), new ComponentPill('redis', 'Redis', 'ok', path: 'stack/redis')]), [], null);

        static::assertNotNull($tabs);
        static::assertSame(['redis'], array_map(static fn(Tab $tab): string => $tab->id, $tabs->tabs));
        static::assertNull(Tabs::of(new StackGlance(notice: new Notice('bad', 'The stack could not be read', 'No cache.')), ['redis'], null));
        static::assertNull(Tabs::of(new StackGlance(new ServerCard('ok'), [new ComponentPill('php', 'PHP', 'ok')]), ['php'], 'php'));
    }

    private static function stack(): StackGlance
    {
        return new StackGlance(
            new ServerCard('warn', path: 'stack/system'),
            [new ComponentPill('php', 'PHP', 'ok', path: 'stack/php'), new ComponentPill('redis', 'Redis', 'bad', path: 'stack/redis')],
        );
    }
}
