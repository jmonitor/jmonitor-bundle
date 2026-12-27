<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage\Read;

/**
 * What each bucket of a period counts of metric types, key by key.
 */
final class KeyTimelines
{
    /**
     * @param array<string, list<KeyTimeline>> $keys       metric type => its keys, the `(other)` key among them
     * @param int                              $lastBucket Unix timestamp of the start of the last bucket
     * @param int                              $length     how many buckets the period holds
     */
    public function __construct(
        public readonly array $keys,
        public readonly int $lastBucket,
        public readonly int $bucketSeconds,
        public readonly int $length,
    ) {}
}
