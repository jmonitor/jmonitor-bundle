<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Fixtures\Release;

use Jmonitor\JmonitorBundle\Dashboard\Release\LatestRelease;
use Jmonitor\JmonitorBundle\Dashboard\Release\ReleaseSourceInterface;

/**
 * Stands in for GitHub: answers the versions it is given, fails for any other repository, and counts the calls, in a
 * file when one is given so that the count outlives the kernel.
 */
final class FakeReleaseSource implements ReleaseSourceInterface
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param array<string, string> $versions the latest version by repository
     */
    public function __construct(
        private readonly array $versions = [],
        private readonly ?string $journal = null,
    ) {}

    public function latest(string $repository): LatestRelease
    {
        $this->asked[] = $repository;

        if ($this->journal !== null) {
            file_put_contents($this->journal, $repository . "\n", \FILE_APPEND);
        }

        $version = $this->versions[$repository] ?? throw new \RuntimeException('GitHub cannot be reached.');

        return new LatestRelease($version, 'https://github.com/' . $repository . '/releases/tag/v' . $version);
    }

    /** @return list<string> the repositories asked for, as the journal kept them */
    public static function journal(string $file): array
    {
        return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
    }
}
