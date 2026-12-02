<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Section
{
    /**
     * @param list<Block>                 $blocks
     * @param string                      $sort    the sort applied to its table
     * @param array<string, 'asc'|'desc'> $sorts   sort id => default direction
     * @param list<Block>                 $tallies the tallies that end its row of tiles
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly array $blocks = [],
        public readonly string $sort = '',
        public readonly string $direction = '',
        public readonly array $sorts = [],
        public readonly array $tallies = [],
    ) {}

    public function directionFor(string $sort): string
    {
        if ($sort !== $this->sort) {
            return $this->sorts[$sort] ?? 'desc';
        }

        return $this->direction === 'asc' ? 'desc' : 'asc';
    }
}
