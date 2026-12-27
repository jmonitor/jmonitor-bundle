<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A name in the legend of a plot, after the mark of what it names.
 */
final class PlotKey
{
    /**
     * @param string  $kind   of the series it names, or "limit"
     * @param bool    $shown  whether its series is drawn
     * @param ?string $toggle the value the parameter of its plot takes to hide or show its series, null when it only names it
     * @param ?string $hint   read on hover
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $label,
        public readonly bool $shown = true,
        public readonly ?string $toggle = null,
        public readonly ?string $hint = null,
    ) {}
}
