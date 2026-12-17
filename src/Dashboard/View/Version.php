<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** The version of the bundle, which the page shows beside its name. */
final class Version
{
    /** @param ?string $update the later release of a package of JMonitor, such as `3.1.0 available` */
    public function __construct(
        public readonly string $installed,
        public readonly ?string $update = null,
    ) {}
}
