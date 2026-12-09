<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector;

use Jmonitor\JmonitorBundle\Stack\Collector\InstalledPackages;

final class FakeInstalledPackages extends InstalledPackages
{
    /**
     * @param array<string, string>       $versions
     * @param array<string, list<string>> $aliases
     */
    public function __construct(
        private readonly array $versions,
        private readonly array $aliases = [],
    ) {}

    public function versions(): array
    {
        return $this->versions;
    }

    public function aliases(): array
    {
        return $this->aliases;
    }
}
