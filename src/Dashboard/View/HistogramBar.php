<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * One range of a histogram, named by the bound it ends on.
 */
final class HistogramBar
{
    /**
     * @param string       $value its count, as it is written
     * @param list<string> $marks what falls in its range, such as "median", written above it
     */
    public function __construct(
        public readonly string $bound,
        public readonly int $count,
        public readonly string $value,
        public readonly array $marks = [],
    ) {}
}
