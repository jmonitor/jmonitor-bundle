<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * The memory a server used over the last minutes, from the measures taken at each flush.
 */
final class RecentMemory
{
    public const MINUTES = 10;

    public function __construct(
        private readonly ReaderInterface $reader,
        private readonly int $now,
    ) {}

    /**
     * @param ?string $node the name of the web server, null when it has none
     *
     * @return ?float null without a measure, or when they cannot be read
     */
    public function percent(?string $node): ?float
    {
        try {
            $series = $this->reader->averages(Period::OneHour, $this->now, [Metric::SYSTEM_MEMORY], $node ?? '')[Metric::SYSTEM_MEMORY] ?? null;
        } catch (\Throwable) {
            return null;
        }

        // The current minute is left out: its first measure alone would weigh as much as a whole minute.
        $minutes = array_filter(\array_slice($series->values ?? [], -self::MINUTES - 1, self::MINUTES), static fn(int|float|null $value): bool => $value !== null);

        return $minutes === [] ? null : array_sum($minutes) / \count($minutes);
    }
}
