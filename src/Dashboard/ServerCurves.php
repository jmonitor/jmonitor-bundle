<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * The CPU, the memory and the disk of one web server over the period, measured at each flush.
 */
final class ServerCurves
{
    /**
     * @param ?string $node the name of the web server, null when it has none
     *
     * @return list<list<?float>> the CPU, the memory and the disk, each empty without a measure in the period
     */
    public static function read(ReaderInterface $reader, Period $period, int $now, ?string $node): array
    {
        $types = [Metric::SYSTEM_CPU, Metric::SYSTEM_MEMORY, Metric::SYSTEM_DISK];
        $averages = $reader->averages($period, $now, $types, $node ?? '');

        return array_map(static fn(string $type): array => self::curve($averages[$type] ?? []), $types);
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
