<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\EasyAdmin;

use EasyCorp\Bundle\EasyAdminBundle\Contracts\Menu\MenuItemMatcherInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\MenuItemDto;
use Jmonitor\JmonitorBundle\EasyAdmin\JmonitorController;
use Jmonitor\JmonitorBundle\EasyAdmin\MenuItemMatcher;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[Group('easyadmin')]
final class MenuItemMatcherTest extends TestCase
{
    public function testTheItemOfThePageIsSelectedOnEveryScreen(): void
    {
        foreach (['', 'requests', 'stack/mysql'] as $path) {
            [$dashboard, $jmonitor] = $items = [self::item('http://localhost/admin'), self::item('http://localhost/admin/jmonitor')];

            $this->matcher()->markSelectedMenuItem($items, self::page($path));

            static::assertTrue($jmonitor->isSelected(), $path);
            static::assertFalse($dashboard->isSelected(), $path);
        }
    }

    public function testTheItemOfTheClosestScreenWins(): void
    {
        [$jmonitor, $stack, $mysql] = $items = [
            self::item('/admin/jmonitor'),
            self::item('/admin/jmonitor/stack?period=1h'),
            self::item('/admin/jmonitor/stack/mysql/shop'),
        ];

        $this->matcher()->markSelectedMenuItem($items, self::page('stack/mysql'));

        static::assertTrue($stack->isSelected());
        static::assertFalse($jmonitor->isSelected());
        static::assertFalse($mysql->isSelected());
    }

    public function testAnItemOfASubmenuIsSelectedAndItsSubmenuOpened(): void
    {
        $jmonitor = self::item('/admin/jmonitor');
        $tools = self::item(null, [self::item('/admin/tools'), $jmonitor]);

        $this->matcher()->markSelectedMenuItem([self::item('/admin'), $tools], self::page('requests'));

        static::assertTrue($jmonitor->isSelected());
        static::assertTrue($tools->isExpanded());
        static::assertFalse($tools->isSelected());
    }

    public function testASelectionOfEasyAdminIsKept(): void
    {
        [$other, $jmonitor] = $items = [self::item('/admin/other'), self::item('/admin/jmonitor')];
        $inner = $this->createStub(MenuItemMatcherInterface::class);
        $inner->method('markSelectedMenuItem')->willReturnCallback(static function (array $items): array {
            $items[0]->setSelected(true);

            return $items;
        });

        (new MenuItemMatcher($inner, self::router()))->markSelectedMenuItem($items, self::page('requests'));

        static::assertTrue($other->isSelected());
        static::assertFalse($jmonitor->isSelected());
    }

    public function testNothingIsSelectedOutsideThePage(): void
    {
        $jmonitor = self::item('/admin/jmonitor');
        $request = self::page('');
        $request->attributes->set('_controller', JmonitorController::class . '::fragment');

        $this->matcher()->markSelectedMenuItem([$jmonitor], $request);
        $this->matcher()->markSelectedMenuItem([$jmonitor], new Request());

        static::assertFalse($jmonitor->isSelected());
    }

    public function testTheItemOfAnotherDashboardIsNotSelected(): void
    {
        $staff = self::item('/staff/jmonitor');

        $this->matcher()->markSelectedMenuItem([$staff], self::page('requests'));

        static::assertFalse($staff->isSelected());
    }

    public function testASectionIsNeverSelected(): void
    {
        $section = self::item('/admin/jmonitor');
        $section->setType(MenuItemDto::TYPE_SECTION);

        $this->matcher()->markSelectedMenuItem([$section], self::page(''));

        static::assertFalse($section->isSelected());
    }

    private function matcher(): MenuItemMatcher
    {
        $inner = $this->createStub(MenuItemMatcherInterface::class);
        $inner->method('markSelectedMenuItem')->willReturnArgument(0);

        return new MenuItemMatcher($inner, self::router());
    }

    private static function router(): UrlGenerator
    {
        $routes = new RouteCollection();
        foreach (['admin', 'staff'] as $dashboard) {
            $routes->add($dashboard . '_jmonitor_index', new Route('/' . $dashboard . '/jmonitor/{path}', ['path' => ''], ['path' => JmonitorController::PATH]));
        }

        return new UrlGenerator($routes, new RequestContext());
    }

    private static function page(string $path): Request
    {
        return new Request(attributes: [
            '_controller' => JmonitorController::class . '::page',
            '_route' => 'admin_jmonitor_index',
            'path' => $path,
        ]);
    }

    /**
     * @param MenuItemDto[] $subItems
     */
    private static function item(?string $url, array $subItems = []): MenuItemDto
    {
        $item = new MenuItemDto();
        $item->setType($subItems === [] ? MenuItemDto::TYPE_URL : MenuItemDto::TYPE_SUBMENU);
        $item->setLinkUrl($url);
        $item->setSubItems($subItems);

        return $item;
    }
}
