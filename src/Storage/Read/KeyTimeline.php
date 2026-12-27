<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage\Read;

/**
 * What each bucket of a period counts of one metric type for one key.
 */
final class KeyTimeline
{
    /**
     * @param string          $key    its text, its hash while the text is not stored yet
     * @param array<int, int> $counts rank of the bucket, 0 for the oldest => its count; a bucket without entry is absent
     * @param float           $max    the maximum over the period
     */
    public function __construct(
        public readonly string $hash,
        public readonly string $key,
        public readonly array $counts,
        public readonly float $max,
    ) {}

    public function count(): int
    {
        return array_sum($this->counts);
    }
}
