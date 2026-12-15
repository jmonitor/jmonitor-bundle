<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class CardSort
{
    /**
     * @param 'asc'|'desc' $direction
     * @param bool         $chosen    whether the reader of the page asked for it
     */
    public function __construct(
        public readonly string $sort,
        public readonly string $direction = 'desc',
        public readonly bool $chosen = false,
    ) {}

    public function isDescending(): bool
    {
        return $this->direction === 'desc';
    }
}
