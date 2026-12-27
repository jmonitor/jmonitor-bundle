<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage\Read;

/**
 * What each bucket of a period holds of metric types, over every key.
 */
final class Timeline
{
    /**
     * @param array<string, array<int, MetricValue>> $values     metric type => rank of the bucket, 0 for the oldest => its value; a bucket without entry is absent
     * @param int                                    $lastBucket Unix timestamp of the start of the last bucket
     * @param int                                    $length     how many buckets the period holds
     */
    public function __construct(
        public readonly array $values,
        public readonly int $lastBucket,
        public readonly int $bucketSeconds,
        public readonly int $length,
    ) {}

    public function at(string $type, int $rank): ?MetricValue
    {
        return $this->values[$type][$rank] ?? null;
    }

    /** @return list<int> the count of each bucket, the oldest first */
    public function counts(string $type): array
    {
        $counts = array_fill(0, $this->length, 0);

        foreach ($this->values[$type] ?? [] as $rank => $value) {
            $counts[$rank] = $value->count;
        }

        return $counts;
    }

    /** @return array<string, int> suffix => count in one bucket, for the metric types starting with $prefix */
    public function countsByPrefix(string $prefix, int $rank): array
    {
        $counts = [];

        foreach ($this->values as $type => $buckets) {
            if (isset($buckets[$rank]) && str_starts_with((string) $type, $prefix)) {
                $counts[substr((string) $type, \strlen($prefix))] = $buckets[$rank]->count;
            }
        }

        return $counts;
    }
}
