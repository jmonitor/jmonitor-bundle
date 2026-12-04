<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * Cards stacked in one place of a row.
 */
final class DetailColumn
{
    /**
     * @param list<DetailCard> $cards
     * @param int<1, 3>        $weight its share of the width of its row
     */
    public function __construct(
        public readonly array $cards,
        public readonly int $weight = 1,
    ) {}

    public function withAge(BoxAge $age): self
    {
        return new self(array_map(static fn(DetailCard $card): DetailCard => $card->withAge($age), $this->cards), $this->weight);
    }
}
