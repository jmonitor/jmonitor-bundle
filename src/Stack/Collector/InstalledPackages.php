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

    /**
     * @return array<string, list<string>> the versions a package installed from a branch stands for, by its name
     */
    public function aliases(): array
    {
        $aliases = [];

        foreach (InstalledVersions::getAllRawData() as $installed) {
            foreach ($installed['versions'] as $name => $package) {
                if (($package['aliases'] ?? []) !== []) {
                    $aliases[$name] = [...$aliases[$name] ?? [], ...array_values($package['aliases'])];
                }
            }
        }

        return $aliases;
    }
}
