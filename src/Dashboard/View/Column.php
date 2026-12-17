<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Column
{
    /**
     * @param ?string $definition what the column means, read on hover
     * @param bool    $legend     whether its header names the parts of its split cells, its label only being read aloud
     * @param bool    $ascending  whether the header of a card first asks for its smallest values
     * @param bool    $spare      whether a narrow card leaves it out
     * @param ?string $yieldsTo   the column a narrow card keeps in its place, unless it is sorted by this one
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly bool $numeric = true,
        public readonly ?string $sort = null,
        public readonly ?string $definition = null,
        public readonly bool $legend = false,
        public readonly bool $ascending = false,
        public readonly bool $spare = false,
        public readonly ?string $yieldsTo = null,
    ) {}
}
