<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;

/** What a section brings to the digest of its screen. */
final class DigestPart
{
    /**
     * @param bool        $empty whether the section recorded nothing in the period
     * @param list<Tile>  $tiles those of the section, whose checks the page counts
     * @param ?DigestFace $face  what its part shows in place of its table once the page is read from afar
     * @param ?string     $far   what the head of its part adds then
     */
    public function __construct(
        public readonly ?DigestTable $table,
        public readonly bool $empty = false,
        public readonly array $tiles = [],
        public readonly ?DigestFace $face = null,
        public readonly ?string $far = null,
    ) {}
}
