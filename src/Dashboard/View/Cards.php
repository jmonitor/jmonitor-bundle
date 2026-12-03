<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** Cards in a main column and a side one, side by side when there is room, the main one first otherwise. */
final class Cards
{
    /**
     * @param list<Card> $main
     * @param list<Card> $side
     */
    public function __construct(
        public readonly array $main,
        public readonly array $side = [],
    ) {}
}
