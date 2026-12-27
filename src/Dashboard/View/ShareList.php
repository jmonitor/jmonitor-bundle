<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A whole told part by part, a line each, the bars on one scale.
 */
final class ShareList
{
    /**
     * @param string                    $label what the whole is, read aloud
     * @param non-empty-list<ShareLine> $lines
     */
    public function __construct(
        public readonly string $label,
        public readonly array $lines,
    ) {}
}
