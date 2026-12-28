<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * What the header of a column of tracks or of pulses tells in place of its label: the instants its cells run between, and what they draw.
 */
final class TrackScale
{
    private const TIMES = 3;

    /**
     * @param list<int>                         $times Unix timestamps, evenly spread from the first bucket to the last
     * @param array<'band'|'bar'|'warn'|'bad', string> $keys  what a band or a bar and a mark of each tone mean
     */
    public function __construct(
        public readonly array $times,
        public readonly array $keys,
    ) {}

    /**
     * @param int                               $lastBucket Unix timestamp of the start of the last bucket
     * @param int                               $length     how many buckets the period holds
     * @param array<'band'|'bar'|'warn'|'bad', string> $keys
     */
    public static function over(int $lastBucket, int $bucketSeconds, int $length, array $keys): self
    {
        $last = $length - 1;
        $times = [];

        for ($mark = 0; $last >= 1 && $mark < self::TIMES; ++$mark) {
            $times[] = $lastBucket - ($last - (int) round($last * $mark / (self::TIMES - 1))) * $bucketSeconds;
        }

        return new self($times, $keys);
    }
}
