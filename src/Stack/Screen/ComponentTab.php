<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\ActionScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\BlockScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\TabScreenInterface;

/**
 * The detail of a component of the stack, shown as a page instead of over the Overview.
 */
final class ComponentTab implements BlockScreenInterface, ActionScreenInterface, TabScreenInterface
{
    public function __construct(
        private readonly ComponentScreen $detail,
    ) {}

    public function id(): string
    {
        return $this->detail->id();
    }

    public function label(): string
    {
        return $this->detail->label();
    }

    public function heading(): string
    {
        return $this->detail->heading();
    }

    public function isAvailable(): bool
    {
        return $this->detail->isAvailable();
    }

    public function readsPeriod(): bool
    {
        return $this->detail->readsPeriod();
    }

    public function actions(): array
    {
        return $this->detail->actions();
    }

    public function run(string $action): void
    {
        $this->detail->run($action);
    }

    public function blocks(ScreenRequest $request): array
    {
        return $this->detail->blocks($request);
    }
}
