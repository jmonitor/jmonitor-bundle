<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * One series of a plot: a value per bucket, the oldest first.
 */
final class PlotSeries
{
    /**
     * @param string               $kind   what it is, which gives its colour: "requests", "2xx", "average"…
     * @param list<int|float|null> $values null where a bucket has no value
     * @param bool                 $filled the area under its line is tinted
     * @param bool                 $hidden it is named in the legend and left out of the plot and of its scale
     * @param ?string              $hint   read on hover of its name
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $label,
        public readonly array $values,
        public readonly bool $filled = false,
        public readonly bool $hidden = false,
        public readonly ?string $hint = null,
    ) {}
}
