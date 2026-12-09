<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Reading;

use Jmonitor\JmonitorBundle\Stack\Collector\AdvisoriesCollector;

final readonly class PackageAdvisory
{
    /**
     * @param ?string $version  of the package installed
     * @param ?string $id       given by the source of the advisory, such as "PKSA-…"
     * @param ?string $severity one of AdvisoriesCollector::SEVERITIES, null when the advisory is not rated
     */
    public function __construct(
        public string $package,
        public ?string $version,
        public ?string $id,
        public string $title,
        public ?string $cve,
        public ?string $link,
        public ?string $severity,
    ) {}

    public function isSevere(): bool
    {
        return $this->severity === 'critical' || $this->severity === 'high';
    }

    /**
     * The most severe first, an advisory that is not rated last.
     */
    public function rank(): int
    {
        $rank = array_search($this->severity, AdvisoriesCollector::SEVERITIES, true);

        return $rank === false ? count(AdvisoriesCollector::SEVERITIES) : $rank;
    }
}
