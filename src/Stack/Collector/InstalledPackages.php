<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Collector;

use Composer\InstalledVersions;

class InstalledPackages
{
    /**
     * @return array<string, string> the version of each package by its name, without the root package nor those only required for development
     */
    public function versions(): array
    {
        $root = InstalledVersions::getRootPackage()['name'];
        $versions = [];

        foreach (InstalledVersions::getInstalledPackages() as $name) {
            if ($name === $root || !InstalledVersions::isInstalled($name, false)) {
                continue;
            }

            $version = InstalledVersions::getPrettyVersion($name);

            if ($version !== null) {
                $versions[$name] = $version;
            }
        }

        ksort($versions);

        return $versions;
    }
}
