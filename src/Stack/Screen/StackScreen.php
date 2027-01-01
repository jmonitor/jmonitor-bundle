<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\ParentScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenInterface;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\DetailInterface;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

/**
 * Leads to the detail of each component of the stack; it shows nothing itself.
 */
final class StackScreen implements ParentScreenInterface
{
    /**
     * @param ContainerInterface $services gives StackReaderInterface and StackChecks under their class names
     * @param ContainerInterface $details  gives the DetailInterface of each component under its value
     */
    public function __construct(
        private readonly ContainerInterface $services,
        private readonly CardBuilder $cards,
        private readonly ClockInterface $clock,
        private readonly ContainerInterface $details,
    ) {}

    public function id(): string
    {
        return StackScreenParts::path();
    }

    public function label(): string
    {
        return 'Stack';
    }

    public function heading(): string
    {
        return 'What runs the application, read live';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function child(string $id): ?ScreenInterface
    {
        return $this->component($id);
    }

    /** @param ?string $path the address the links of the detail lead to, when it is not shown at its own */
    public function component(string $id, ?string $path = null): ?ComponentScreen
    {
        $component = Component::tryFrom($id);

        if ($component === null || !$this->details->has($component->value)) {
            return null;
        }

        $detail = $this->details->get($component->value);

        return new ComponentScreen(
            $component,
            $detail instanceof DetailInterface ? $detail : throw new \LogicException('No detail of ' . $component->label() . '.'),
            $this->services,
            $this->cards,
            $this->clock,
            $path,
        );
    }
}
