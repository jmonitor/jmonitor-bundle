<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Collector;

use Composer\Semver\Semver;
use Jmonitor\Collector\CollectorInterface;

/**
 * The security advisories that affect the packages installed for production, and those that are abandoned:
 * asked to "composer audit", or to packagist.org when Composer cannot answer.
 */
final readonly class AdvisoriesCollector implements CollectorInterface
{
    public const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    private const TIMEOUT = 10;

    public function __construct(
        private ProcessRunner $runner,
        private string $projectDir,
        private InstalledPackages $installed = new InstalledPackages(),
        private PackagistAdvisories $packagist = new PackagistAdvisories(),
    ) {}

    /**
     * @return array{
     *     advisories: list<array{package: string, version: ?string, id: ?string, title: string, cve: ?string, link: ?string, severity: ?string}>,
     *     abandoned: array<string, ?string>,
     * } the abandoned packages by their name, with the package that replaces each; none when packagist.org answered
     *
     * @throws \RuntimeException neither Composer nor packagist.org answered
     */
    public function collect(): array
    {
        $versions = $this->installed->versions();

        try {
            $report = $this->audit();

            return ['advisories' => self::advisories($report['advisories'], $versions, false), 'abandoned' => self::abandoned($report['abandoned'] ?? null)];
        } catch (\RuntimeException $composer) {
            try {
                return ['advisories' => self::advisories($this->packagist->of(array_keys($versions)), $versions, true, $this->installed->aliases()), 'abandoned' => []];
            } catch (\RuntimeException $packagist) {
                throw new \RuntimeException(sprintf('%s; then %s', $composer->getMessage(), $packagist->getMessage()), 0, $packagist);
            }
        }
    }

    public function getVersion(): int
    {
        return 1;
    }

    public function getName(): string
    {
        return 'symfony.advisories';
    }

    /**
     * @return array{advisories: array<mixed>, abandoned?: mixed}
     *
     * @throws MissingPrerequisiteException composer cannot be run
     * @throws \RuntimeException
     */
    private function audit(): array
    {
        $run = $this->runner->run(['composer', 'audit', '--no-dev', '--no-plugins', '--format=json'], $this->projectDir, self::TIMEOUT);
        $report = json_decode($run['output'], true);

        if (!is_array($report) || !is_array($report['advisories'] ?? null)) {
            $details = trim($run['error_output']) !== '' ? trim($run['error_output']) : trim($run['output']);
            $message = sprintf('composer audit failed (exit code: %s)', var_export($run['exit_code'], true));

            throw new \RuntimeException($details === '' ? $message : $message . ': ' . $details);
        }

        $unreachable = $report['unreachable-repositories'] ?? [];

        if ($unreachable !== []) {
            $first = is_array($unreachable) ? reset($unreachable) : $unreachable;

            throw new \RuntimeException('composer audit could not reach a repository' . (is_string($first) && $first !== '' ? ': ' . $first : ''));
        }

        return $report;
    }

    /**
     * @param array<mixed>                $byPackage the advisories of each package, by its name
     * @param array<string, string>       $versions
     * @param bool                        $filter    whether to leave out the advisories that do not affect the version installed
     * @param array<string, list<string>> $aliases   the versions a package installed from a branch stands for
     *
     * @return list<array{package: string, version: ?string, id: ?string, title: string, cve: ?string, link: ?string, severity: ?string}>
     */
    private static function advisories(array $byPackage, array $versions, bool $filter, array $aliases = []): array
    {
        $kept = [];

        foreach ($byPackage as $package => $advisories) {
            if (!is_string($package) || !is_array($advisories)) {
                continue;
            }

            $version = $versions[$package] ?? null;

            foreach ($advisories as $advisory) {
                if (!is_array($advisory) || !is_string($advisory['title'] ?? null) || trim($advisory['title']) === '') {
                    continue;
                }

                if ($filter && !self::affects($advisory['affectedVersions'] ?? null, [$version, ...$aliases[$package] ?? []])) {
                    continue;
                }

                $id = $advisory['advisoryId'] ?? null;
                $cve = $advisory['cve'] ?? null;
                $link = $advisory['link'] ?? null;
                $severity = is_string($advisory['severity'] ?? null) ? strtolower($advisory['severity']) : null;

                $kept[] = [
                    'package' => $package,
                    'version' => $version,
                    'id' => is_string($id) && preg_match('/^[A-Za-z0-9-]+$/', $id) === 1 ? $id : null,
                    'title' => trim($advisory['title']),
                    'cve' => is_string($cve) && preg_match('/^CVE-\d+-\d+$/', $cve) === 1 ? $cve : null,
                    'link' => is_string($link) && str_starts_with($link, 'https://') ? $link : null,
                    'severity' => in_array($severity, self::SEVERITIES, true) ? $severity : null,
                ];
            }
        }

        return $kept;
    }

    /**
     * @param list<?string> $versions
     */
    private static function affects(mixed $constraint, array $versions): bool
    {
        if (!is_string($constraint)) {
            return false;
        }

        foreach ($versions as $version) {
            try {
                if ($version !== null && Semver::satisfies($version, $constraint)) {
                    return true;
                }
            } catch (\UnexpectedValueException) {
            }
        }

        return false;
    }

    /**
     * @return array<string, ?string>
     */
    private static function abandoned(mixed $packages): array
    {
        $abandoned = [];

        foreach (is_array($packages) ? $packages : [] as $package => $replacement) {
            if (is_string($package)) {
                $abandoned[$package] = is_string($replacement) && $replacement !== '' ? $replacement : null;
            }
        }

        return $abandoned;
    }
}
