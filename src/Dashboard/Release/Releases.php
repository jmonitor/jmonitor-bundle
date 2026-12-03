<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Release;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * The latest release of a repository, kept in the cache pool; a release that cannot be read gives
 * nothing until its failure expires.
 */
final class Releases
{
    private const FETCHING = 60;
    private const UNREACHABLE = 'jmonitor.release_unreachable';

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly ReleaseSourceInterface $source,
        private readonly ?LoggerInterface $logger = null,
        private readonly int $lifetime = 86_400,
        private readonly int $errorLifetime = 3_600,
    ) {}

    /**
     * @param string $repository "owner/name"
     * @param bool   $fetch      false to read the cache alone
     */
    public function latest(string $repository, bool $fetch = true): ?LatestRelease
    {
        $item = $this->cache->getItem('jmonitor.release.' . str_replace('/', '.', $repository));
        $cached = $item->isHit() ? $item->get() : null;

        if (\is_array($cached) && \array_key_exists('release', $cached)) {
            $release = $cached['release'];

            if ($release === null) {
                return null;
            }

            if (\is_array($release) && \is_string($release['version'] ?? null) && \is_string($release['url'] ?? null) && str_starts_with($release['url'], GithubReleaseSource::RELEASE_URL)) {
                return new LatestRelease($release['version'], $release['url']);
            }
        }

        if (!$fetch) {
            return null;
        }

        // An unreachable or rate-limited GitHub fails for every repository: the others are not tried.
        $unreachable = $this->cache->getItem(self::UNREACHABLE);

        if ($unreachable->isHit()) {
            return null;
        }

        // The requests opened during the fetch get nothing instead of fetching too.
        $item->set(['release' => null]);
        $item->expiresAfter(self::FETCHING);
        $this->cache->save($item);

        try {
            $release = $this->source->latest($repository);
            $item->set(['release' => ['version' => $release->version, 'url' => $release->url]]);
            $item->expiresAfter($this->lifetime);
        } catch (\Throwable $e) {
            $this->logger?->notice('JMonitor cannot read the latest release of "{repository}" from GitHub: {reason}', ['repository' => $repository, 'reason' => $e->getMessage(), 'exception' => $e]);
            $release = null;
            $item->expiresAfter($this->errorLifetime);
            $this->cache->save($unreachable->set(true)->expiresAfter($this->errorLifetime));
        }

        $this->cache->save($item);

        return $release;
    }
}
