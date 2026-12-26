<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;

final class RaisedChecks
{
    /**
     * @param array<string, CheckInterface> $checks by id, those raised
     * @param array<string, MetricValue>    $totals metric type => total in the period, for every type read
     * @param array<string, CheckInterface> $silenced by id, those that would be raised without the "ignore_checks" option
     */
    public function __construct(
        private readonly array $checks,
        private readonly array $totals,
        private readonly array $silenced = [],
    ) {}

    public function has(string $id): bool
    {
        return isset($this->checks[$id]);
    }

    /** raised or silenced: there is something to count */
    public function found(string $id): bool
    {
        return isset($this->checks[$id]) || isset($this->silenced[$id]);
    }

    /** whether a check found something, raised or silenced */
    public function any(): bool
    {
        return $this->checks !== [] || $this->silenced !== [];
    }

    /** @return array<string, MetricValue> metric type => total, for the metrics of a raised check */
    public function totals(string $id): array
    {
        if (!isset($this->checks[$id])) {
            return [];
        }

        return array_intersect_key($this->totals, array_flip($this->checks[$id]->metrics()));
    }

    public function total(string $metric): ?MetricValue
    {
        return $this->totals[$metric] ?? null;
    }
}
