<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Release;

use Composer\InstalledVersions;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Psr\Log\LoggerInterface;

/**
 * The installed version of each package of JMonitor, and whether a later one is released.
 */
final class PackageVersions
{
    /** the packages and their repository */
    private const PACKAGES = [
        'jmonitor/jmonitor-bundle' => 'jmonitor/jmonitor-bundle',
        'jmonitor/collector' => 'jmonitor/collector',
    ];

    /**
     * @param ?array<string, string> $installed the installed version by package; those of Composer when null
     */
    public function __construct(
        private readonly ?Releases $releases,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?array $installed = null,
    ) {}

    /**
     * A development branch, a pre-release or a version unknown gets no mark, nor any version without a cache to keep
     * the releases in.
     *
     * @param bool $fetch false to read the releases already in the cache alone
     *
     * @return list<CardSetting>
     */
    public function settings(bool $fetch): array
    {
        $settings = [];

        foreach (self::PACKAGES as $package => $repository) {
            $installed = $this->installed($package);

            if ($this->releases === null || $installed === null || preg_match('/^v?\d+\.\d+\.\d+$/', $installed) !== 1) {
                $settings[] = new CardSetting($package, $installed ?? 'unknown');

                continue;
            }

            try {
                $latest = $this->releases->latest($repository, $fetch);
            } catch (\Throwable $e) {
                $this->logger?->error('JMonitor could not read the latest release of "' . $repository . '": ' . $e->getMessage(), ['exception' => $e]);
                $latest = null;
            }

            $settings[] = match (true) {
                $latest === null => new CardSetting($package, $installed),
                version_compare(ltrim($installed, 'v'), $latest->version, '>=') => new CardSetting($package, $installed, mark: new Mark('ok', 'Up to date')),
                default => new CardSetting($package, $installed, mark: new Mark('warn', $latest->version . ' available'), link: $latest->url),
            };
        }

        return $settings;
    }

    /** Asks for the latest releases the cache does not hold, for the next reads of the cache. */
    public function fetchReleases(): void
    {
        $this->settings(true);
    }

    private function installed(string $package): ?string
    {
        if ($this->installed !== null) {
            return $this->installed[$package] ?? null;
        }

        return InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) : null;
    }
}
