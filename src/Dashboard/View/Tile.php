<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Tile
{
    public const NO_VALUE = '—';

    /**
     * @param string    $definition what the figure means, read on hover
     * @param list<int> $series
     * @param ?string   $sort       the sort of the table of the screen it leads to, in descending order, while it carries a tag
     * @param bool      $namesPage  whether its label is the title of the page
     * @param ?string   $table      the id of the table of the page it leads to, in place of the first one, while it carries a tag; in a section, it leads to the top of the section
     */
    public function __construct(
        public readonly string $label,
        public readonly string $value,
        public readonly string $definition = '',
        public readonly ?Tag $tag = null,
        public readonly array $series = [],
        public readonly ?string $sort = null,
        public readonly bool $namesPage = false,
        public readonly ?string $table = null,
    ) {}

    public function isMuted(): bool
    {
        return $this->value === '0' || $this->value === self::NO_VALUE;
    }
}
