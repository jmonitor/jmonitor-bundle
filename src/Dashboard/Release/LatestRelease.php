<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Release;

final class LatestRelease
{
    public function __construct(
        public readonly string $version,
        public readonly string $url,
    ) {}
}
