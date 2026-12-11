<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

/** What the screens built for one response share: one instant and one reader. */
final class Display
{
    /** @param ?DisplayReader $reader null when there is no connection to read */
    public function __construct(
        public readonly int $now,
        public readonly ?DisplayReader $reader,
    ) {}
}
