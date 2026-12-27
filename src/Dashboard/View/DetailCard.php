<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A card of the detail of a component: its zones side by side, or its tabs.
 */
final class DetailCard
{
    /** the key of the card that tells the version of its component */
    public const VERSION = 'version';

    /**
     * @param string             $key     unique on the page, it makes the identifiers that keep the tab shown and the
     *                                    scrolling across a refresh
     * @param list<DetailZone>   $zones
     * @param list<DetailTab>    $tabs    in place of the zones, the first one shown
     * @param list<ValueBadge>   $badges  in its head
     * @param bool               $bounded its height is limited and its content scrolls, so that it does not stretch its row
     * @param int<1, 3>          $weight  its share of the width of its row
     * @param bool               $aside   it stands beside the rest, with the checks
     * @param bool               $narrow  it keeps a width of its own and leaves the rest of its row empty
     * @param ?Reference         $reference where what it says comes from, in its head
     * @param ?string            $hint    read on hover of its title, such as the whole of a name its title shortens
     * @param bool               $untitled the heading over its row names it: its title is only read aloud
     */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly array $zones = [],
        public readonly array $tabs = [],
        public readonly array $badges = [],
        public readonly bool $bounded = false,
        public readonly int $weight = 1,
        public readonly ?BoxAge $age = null,
        public readonly bool $aside = false,
        public readonly bool $narrow = false,
        public readonly ?Reference $reference = null,
        public readonly ?string $hint = null,
        public readonly bool $untitled = false,
    ) {}

    public function withAge(BoxAge $age): self
    {
        return new self($this->key, $this->title, $this->zones, $this->tabs, $this->badges, $this->bounded, $this->weight, $age, $this->aside, $this->narrow, $this->reference, $this->hint, $this->untitled);
    }
}
