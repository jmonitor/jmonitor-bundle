<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A part of a card, set beside the other zones and separated from them by a line.
 */
final class DetailZone
{
    /**
     * @param list<Gauge|FigureList|BigValue|NameList|DetailNote|ShareBar> $parts
     * @param int<1, 3>                                                    $weight its share of the width of the card
     */
    public function __construct(
        public readonly array $parts,
        public readonly int $weight = 1,
    ) {}
}
