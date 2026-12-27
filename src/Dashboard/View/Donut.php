<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * The parts of a whole as a ring around its total, each named under it with its count and its share.
 */
final class Donut
{
    private const GAP = 0.8;

    /**
     * @param string          $label   what it splits, read aloud
     * @param string          $total   the whole, as it is written in the ring
     * @param string          $noun    what the whole counts, under it
     * @param list<ShareLine> $shares  the parts, drawn clockwise from the top
     * @param list<Figure>    $figures told beside the ring
     */
    public function __construct(
        public readonly string $label,
        public readonly string $total,
        public readonly string $noun,
        public readonly array $shares,
        public readonly array $figures = [],
    ) {}

    /**
     * @return list<array{kind: string, length: float, offset: float}> the arcs on a ring 100 long that starts at its top;
     *                                                                 a part too small for an arc has none
     */
    public function slices(): array
    {
        $drawn = array_values(array_filter($this->shares, static fn(ShareLine $share): bool => $share->percent > 0));
        $gap = \count($drawn) > 1 ? self::GAP : 0.0;
        $slices = [];
        $start = 0.0;

        foreach ($drawn as $share) {
            $length = min(100.0, $share->percent) - $gap;

            if ($length > 0) {
                $slices[] = ['kind' => $share->kind, 'length' => round($length, 3), 'offset' => round(25 - $start - $gap / 2, 3)];
            }

            $start += $share->percent;
        }

        return $slices;
    }
}
