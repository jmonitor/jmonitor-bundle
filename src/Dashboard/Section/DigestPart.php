<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestLine;

/** What a section brings to the digest of its screen. */
final class DigestPart
{
    /**
     * @param list<DigestFigure>           $figures
     * @param list<array{int, DigestLine}> $failures the lines of what failed, each after its count of failures
     * @param bool                         $empty    whether the section recorded nothing in the period
     */
    public function __construct(
        public readonly array $figures,
        public readonly array $failures = [],
        public readonly bool $empty = false,
    ) {}
}
