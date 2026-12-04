<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * Cards side by side, each by its weight, stacked on a narrow screen.
 */
final class DetailRow
{
    /**
     * @param list<DetailCard|DetailColumn> $items
     */
    public function __construct(
        public readonly array $items,
    ) {}

    public function withAge(BoxAge $age): self
    {
        return new self(array_map(static fn(DetailCard|DetailColumn $item): DetailCard|DetailColumn => $item->withAge($age), $this->items));
    }
}
