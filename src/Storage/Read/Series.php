<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage\Read;

/**
 * One value per bucket of a period, the oldest first.
 */
final class Series
{
    /**
     * @param list<int|float|null> $values     null where a bucket has no entry
     * @param int                  $lastBucket Unix timestamp of the start of the last bucket
     * @param list<OtherSeries>    $others     the one measured last first
     */
    public function __construct(
        public readonly array $values,
        public readonly int $lastBucket,
        public readonly int $bucketSeconds,
        public readonly array $others = [],
    ) {}

    public function hasValue(): bool
    {
        if ($this->others !== []) {
            return true;
        }

        foreach ($this->values as $value) {
            if ($value !== null) {
                return true;
            }
        }

        return false;
    }
}
