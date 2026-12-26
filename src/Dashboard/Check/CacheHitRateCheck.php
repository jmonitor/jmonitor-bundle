<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Format;

final class CacheHitRateCheck implements KeyedCheckInterface
{
    public const MIN_READS = 20;

    /** the share of its reads under which a pool is low */
    public const LOW_RATE = 0.5;

    public function id(): string
    {
        return 'cache.low_hit_rate';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function screen(): string
    {
        return 'cache';
    }

    public function headline(int $count): string
    {
        return Format::count($count, 'pool under ' . Format::percent(self::LOW_RATE), 'pools under ' . Format::percent(self::LOW_RATE));
    }

    public function metrics(): array
    {
        return [Metric::CACHE_HIT, Metric::CACHE_MISS];
    }

    public static function isLow(int $hits, int $reads): bool
    {
        return $reads >= self::MIN_READS && $hits < $reads * self::LOW_RATE;
    }

    public static function lowPoolsLabel(): string
    {
        return 'Pools under ' . Format::percent(self::LOW_RATE);
    }

    /** @param int $ignored the low pools left out of the count */
    public static function lowPoolsDefinition(int $ignored = 0): string
    {
        return 'With ' . self::MIN_READS . ' reads or more.' . ($ignored === 0 ? '' : ' ' . Format::number($ignored) . ' more ignored.');
    }

    public function raisedBy(array $keys): bool
    {
        $hits = $keys[Metric::CACHE_HIT] ?? [];
        $misses = $keys[Metric::CACHE_MISS] ?? [];

        foreach (array_keys($hits + $misses) as $hash) {
            $found = isset($hits[$hash]) ? $hits[$hash]->count : 0;

            if (self::isLow($found, $found + (isset($misses[$hash]) ? $misses[$hash]->count : 0))) {
                return true;
            }
        }

        return false;
    }
}
