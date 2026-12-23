<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * Figures as lines of a label and its value, or as small tiles side by side.
 */
final class FigureList
{
    /**
     * @param list<Figure> $figures
     * @param bool         $compared each figure is written beside the value recommended for it, under the names of the two
     * @param bool         $narrow   it keeps a width of its own and leaves the rest of its zone empty, its values close to their labels
     */
    public function __construct(
        public readonly array $figures,
        public readonly ?string $title = null,
        public readonly bool $tiles = false,
        public readonly bool $compared = false,
        public readonly bool $narrow = false,
    ) {}
}
