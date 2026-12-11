<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * The CPU and the memory of one web server over the period, measured at each flush.
 */
final class ServerCurves
{
    /**
     * @param ?string $node the name of the web server, null when it has none
     *
     * @return array{list<?float>, list<?float>} the CPU and the memory, each empty without a measure in the period
     */
    public static function read(ReaderInterface $reader, Period $period, int $now, ?string $node): array
    {
        $averages = $reader->averages($period, $now, [Metric::SYSTEM_CPU, Metric::SYSTEM_MEMORY], $node ?? '');

        return [self::curve($averages[Metric::SYSTEM_CPU] ?? []), self::curve($averages[Metric::SYSTEM_MEMORY] ?? [])];
    }

    /**
     * @param list<?float> $averages
     *
     * @return list<?float>
     */
    private static function curve(array $averages): array
    {
        return array_filter($averages, static fn(?float $value): bool => $value !== null) === [] ? [] : $averages;
    }
}
