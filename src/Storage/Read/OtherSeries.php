<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage\Read;

/**
 * The same measure under another key, over the buckets of the series it goes with.
 */
final class OtherSeries
{
    /**
     * @param ?string          $label  the text of its key, null when it was not stored
     * @param list<float|null> $values null where a bucket has no entry
     */
    public function __construct(
        public readonly ?string $label,
        public readonly array $values,
    ) {}
}
