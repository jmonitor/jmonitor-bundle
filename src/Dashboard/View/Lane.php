<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * One key of a set of lanes: its name, what each bucket counts of it, and its figures.
 */
final class Lane
{
    /**
     * @param array<string, Cell>   $cells      column id => what it shows
     * @param array<int, int>       $counts     rank of the bucket, 0 for the oldest => what it counts; a bucket that counts nothing may be left out
     * @param array<string, string> $attributes
     * @param bool                  $nested     it details the lane above it
     * @param ?Mark                 $mark       after its name
     * @param ?string               $hint       what its mark means, read on hover and by a screen reader
     */
    public function __construct(
        public readonly string $key,
        public readonly array $cells,
        public readonly array $counts,
        public readonly array $attributes = [],
        public readonly bool $nested = false,
        public readonly bool $muted = false,
        public readonly ?Mark $mark = null,
        public readonly ?string $hint = null,
    ) {}

    public function peak(): int
    {
        return $this->counts === [] ? 0 : max(0, max($this->counts));
    }
}
