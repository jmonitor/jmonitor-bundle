<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;

/** What a section brings to the digest of its screen. */
final class DigestPart
{
    /**
     * @param list<DigestFigure> $figures
     * @param list<DigestRun>    $runs    in any order
     * @param ?DigestRun         $other   what the report does not list one by one
     * @param bool               $empty   whether the section recorded nothing in the period
     * @param list<Tile>         $tiles   those of the section, whose checks the page counts
     */
    public function __construct(
        public readonly array $figures,
        public readonly array $runs = [],
        public readonly ?DigestRun $other = null,
        public readonly bool $empty = false,
        public readonly array $tiles = [],
    ) {}
}
