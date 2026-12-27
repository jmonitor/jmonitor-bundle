<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * One part of a share list: its name, its bar, its count and its share of the whole.
 */
final class ShareLine
{
    /**
     * @param string             $kind    what it is, which gives the colour of its bar
     * @param string             $value   its count, as it is written
     * @param float              $percent its share of the whole, from 0 to 100
     * @param string             $share   that share, as it is written
     * @param 'warn'|'bad'|null  $tone    of the check its count raises: the count is then written in a tag
     * @param ?string            $hint    read on hover
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly int $count,
        public readonly string $value,
        public readonly float $percent,
        public readonly string $share,
        public readonly ?string $tone = null,
        public readonly ?string $hint = null,
    ) {}
}
