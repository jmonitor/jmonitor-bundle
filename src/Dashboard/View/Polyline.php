<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * Values drawn as a line over a width, broken where one is missing; a value alone between two missing ones is a dot.
 */
final class Polyline
{
    /**
     * @param list<int|float|null> $heights where each value stands, from the top, null where it is missing
     * @param int|float            $floor   where the area under the line ends
     *
     * @return array{string, string} the line and the area under it
     */
    public static function paths(array $heights, int|float $width, int|float $floor): array
    {
        $step = \count($heights) > 1 ? $width / (\count($heights) - 1) : 0;
        $line = '';
        $area = '';
        $run = [];

        foreach ([...$heights, null] as $index => $height) {
            if ($height === null) {
                if (\count($run) > 1) {
                    $area .= ' M' . explode(',', $run[0])[0] . ',' . $floor . ' L' . implode(' L', $run) . ' L' . explode(',', $run[\count($run) - 1])[0] . ',' . $floor . ' Z';
                }
                $run = [];

                continue;
            }

            $point = round($index * $step, 2) . ',' . $height;
            $line .= ($run === [] ? ' M' : ' L') . $point . ($run === [] && ($heights[$index + 1] ?? null) === null ? ' L' . $point : '');
            $run[] = $point;
        }

        return [ltrim($line), ltrim($area)];
    }
}
