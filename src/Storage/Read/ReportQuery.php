<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage\Read;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Period;

final class ReportQuery
{
    public const FIELDS = ['count', 'sum', 'max', 'avg'];

    /**
     * @param list<string>                                                $metrics the metric types read for each key, every one of the family when empty
     * @param list<array{string, 'count'|'sum'|'max'|'avg'}>               $then    the metrics and fields that order the keys equal on the sort metric, in its direction
     * @param list<string>                                                $marked  the keys that come before the others equal so far, in the same direction
     * @param array{string, 'count'|'sum'|'max'|'avg'}|null                $tie     what orders the keys still equal, the largest first whatever the direction
     */
    public function __construct(
        public readonly Period $period,
        public readonly int $now,
        public readonly Family $family,
        public readonly ?string $sortMetric = null,
        public readonly string $sortField = 'sum',
        public readonly bool $descending = true,
        public readonly int $limit = 100,
        public readonly ?string $seriesMetric = null,
        public readonly array $metrics = [],
        public readonly array $then = [],
        public readonly array $marked = [],
        public readonly ?array $tie = null,
    ) {
        if ($family->isOpen() && $sortMetric === null) {
            throw new \InvalidArgumentException(sprintf('The open family "%s" needs a sort metric.', $family->value));
        }

        foreach ([$sortField, ...array_column($then, 1), ...($tie === null ? [] : [$tie[1]])] as $field) {
            if (!\in_array($field, self::FIELDS, true)) {
                throw new \InvalidArgumentException(sprintf('Unknown sort field "%s".', $field));
            }
        }

        if ($limit < 1) {
            throw new \InvalidArgumentException('The limit must be positive.');
        }

        if ($metrics !== [] && $family->isOpen()) {
            throw new \InvalidArgumentException(sprintf('The open family "%s" is read with all its metric types.', $family->value));
        }

        foreach ($metrics as $metric) {
            if (Family::ofMetric($metric) !== $family) {
                throw new \InvalidArgumentException(sprintf('The metric type "%s" is not of the family "%s".', $metric, $family->value));
            }
        }
    }
}
