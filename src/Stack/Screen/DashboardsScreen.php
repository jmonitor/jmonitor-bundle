<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\ParentScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Tabs;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\ComponentRegistry;
use Psr\Container\ContainerInterface;

/**
 * Leads to the detail of each component of the stack shown as a page; it shows nothing itself.
 */
final class DashboardsScreen implements ParentScreenInterface
{
    private const ID = Tabs::ROOT;

    /**
     * @param ContainerInterface $services gives ComponentRegistry under its class name
     */
    public function __construct(
        private readonly StackScreen $stack,
        private readonly ContainerInterface $services,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Dashboards';
    }

    public function heading(): string
    {
        return 'The components of the stack shown as pages';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function child(string $id): ?ScreenInterface
    {
        $component = Component::tryFrom($id);

        if ($component === null) {
            return null;
        }

        $registry = $this->services->get(ComponentRegistry::class);

        if (!$registry instanceof ComponentRegistry || !$registry->isAvailable($component)) {
            return null;
        }

        $detail = $this->stack->component($id, self::ID . '/' . $id);

        return $detail === null ? null : new ComponentTab($detail);
    }
}
