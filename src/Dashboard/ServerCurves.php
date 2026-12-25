<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\Read\Series;

/**
 * The CPU, the memory and the disk of the servers over the period, measured at each flush.
 */
final class ServerCurves
{
    private const OTHERS = 7;

    /**
     * @param ?string $node the name of the web server that answered, null when it has none
     *
     * @return list<?Series> the CPU, the memory and the disk, each null without a measure in the period
     */
    public static function read(ReaderInterface $reader, Period $period, int $now, ?string $node): array
    {
        $types = [Metric::SYSTEM_CPU, Metric::SYSTEM_MEMORY, Metric::SYSTEM_DISK];
        $averages = $reader->averages($period, $now, $types, $node ?? '', self::OTHERS);

        return array_map(static fn(string $type): ?Series => ($averages[$type] ?? null)?->hasValue() ? $averages[$type] : null, $types);
    }
}
