<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * One key of a set of sheets: its state, its main figure, the others, and what each bucket of the period holds of it.
 */
final class Sheet
{
    /**
     * @param 'ok'|'warn'|'bad'                                    $tone
     * @param list<Tag>                                            $tags     what went wrong over the period
     * @param string                                               $value    its main figure
     * @param list<Figure>                                         $facts    its other figures
     * @param list<int|float|null>                                 $values   what its curve draws, one per bucket, the oldest first, null where a bucket has none
     * @param array<int, array{tone: 'warn'|'bad', text: string}>  $problems rank of the bucket, 0 for the oldest => what went wrong in it
     * @param array<string, string>                                $attributes
     * @param ?float                                               $share    from 0 to 1, when its main figure is a share, drawn as a ring before it
     * @param list<PlotSeries>                                     $parts    what each bucket stacks in place of the curve, the first at the bottom
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $tone,
        public readonly array $tags,
        public readonly string $value,
        public readonly array $facts,
        public readonly array $values,
        public readonly array $problems = [],
        public readonly array $attributes = [],
        public readonly ?float $share = null,
        public readonly array $parts = [],
    ) {}
}
