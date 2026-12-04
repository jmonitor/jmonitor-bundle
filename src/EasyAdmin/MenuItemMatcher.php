<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\EasyAdmin;

use EasyCorp\Bundle\EasyAdminBundle\Contracts\Menu\MenuItemMatcherInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\MenuItemDto;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Selects the menu item that leads to a screen of the page, or to the closest screen above it,
 * when EasyAdmin selects none.
 */
final class MenuItemMatcher implements MenuItemMatcherInterface
{
    private const PAGE = JmonitorController::class . '::page';

    public function __construct(
        private readonly MenuItemMatcherInterface $inner,
        private readonly UrlGeneratorInterface $router,
    ) {}

    public function markSelectedMenuItem(array $menuItems, Request $request): array
    {
        $menuItems = $this->inner->markSelectedMenuItem($menuItems, $request);

        if ($request->attributes->get('_controller') !== self::PAGE || self::hasSelected($menuItems)) {
            return $menuItems;
        }

        $urls = EasyAdminUrls::fromRoute($this->router, $request->attributes->getString('_route'));
        $path = $request->attributes->getString('path');
        $segments = $path === '' ? [] : explode('/', $path);

        for ($length = \count($segments); $length >= 0; --$length) {
            if (self::select($menuItems, $urls->page(implode('/', \array_slice($segments, 0, $length))))) {
                break;
            }
        }

        return $menuItems;
    }

    /**
     * @param MenuItemDto[] $menuItems
     */
    private static function hasSelected(array $menuItems): bool
    {
        foreach ($menuItems as $menuItem) {
            if ($menuItem->isSelected() || self::hasSelected($menuItem->getSubItems())) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param MenuItemDto[] $menuItems
     */
    private static function select(array $menuItems, string $url): bool
    {
        foreach ($menuItems as $menuItem) {
            if ($menuItem->isMenuSection()) {
                continue;
            }

            if (parse_url((string) $menuItem->getLinkUrl(), \PHP_URL_PATH) === $url) {
                $menuItem->setSelected(true);

                return true;
            }

            if (self::select($menuItem->getSubItems(), $url)) {
                $menuItem->setExpanded(true);

                return true;
            }
        }

        return false;
    }
}
