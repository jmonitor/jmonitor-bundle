<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Release;

use Jmonitor\JmonitorBundle\Dashboard\Release\LatestRelease;
use Jmonitor\JmonitorBundle\Dashboard\Release\Releases;
use Jmonitor\JmonitorBundle\Tests\Fixtures\Release\FakeReleaseSource;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class ReleasesTest extends TestCase
{
    private const KEY = 'jmonitor.release.jmonitor.collector';
    private const URL = 'https://github.com/jmonitor/collector/releases/tag/v2.7.0';

    public function testTheReleaseIsFetchedOnceThenCachedForADay(): void
    {
        $cache = new ArrayAdapter();
        $source = new FakeReleaseSource(['jmonitor/collector' => '2.7.0']);
        $releases = new Releases($cache, $source);

        static::assertEquals(new LatestRelease('2.7.0', self::URL), $releases->latest('jmonitor/collector'));
        static::assertEquals(new LatestRelease('2.7.0', self::URL), $releases->latest('jmonitor/collector'));
        static::assertSame(['jmonitor/collector'], $source->asked);

        $expiring = new ArrayAdapter();
        (new Releases($expiring, $source, lifetime: 0))->latest('jmonitor/collector');
        (new Releases($expiring, $source))->latest('jmonitor/collector');

        static::assertCount(3, $source->asked, 'a release that expired is fetched again');
    }

    public function testWithoutFetchOnlyTheCacheIsRead(): void
    {
        $cache = new ArrayAdapter();
        $source = new FakeReleaseSource(['jmonitor/collector' => '2.7.0']);
        $releases = new Releases($cache, $source);

        static::assertNull($releases->latest('jmonitor/collector', false));
        static::assertSame([], $source->asked);
        static::assertFalse($cache->getItem(self::KEY)->isHit(), 'nothing is written');

        $releases->latest('jmonitor/collector');

        static::assertEquals(new LatestRelease('2.7.0', self::URL), $releases->latest('jmonitor/collector', false));
        static::assertCount(1, $source->asked);
    }

    public function testAnUnreadableReleaseGivesNothingAndIsNotFetchedAgainForAnHour(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $source = new FakeReleaseSource();
        $releases = new Releases(new ArrayAdapter(), $source, $logger);

        static::assertNull($releases->latest('jmonitor/collector'));
        static::assertNull($releases->latest('jmonitor/collector'));
        static::assertSame(['jmonitor/collector'], $source->asked);
        static::assertSame(['notice'], $logger->levels);
    }

    public function testAFailureExpiresSoonerThanASuccess(): void
    {
        $cache = new ArrayAdapter();
        (new Releases($cache, new FakeReleaseSource(), errorLifetime: 0))->latest('jmonitor/collector');
        $source = new FakeReleaseSource(['jmonitor/collector' => '2.7.0']);

        static::assertNotNull((new Releases($cache, $source))->latest('jmonitor/collector'));
        static::assertCount(1, $source->asked);
    }

    public function testAnUnreachableGithubIsNotAskedForTheOtherPackage(): void
    {
        $source = new FakeReleaseSource();
        $releases = new Releases(new ArrayAdapter(), $source);

        static::assertNull($releases->latest('jmonitor/jmonitor-bundle'));
        static::assertNull($releases->latest('jmonitor/collector'));
        static::assertSame(['jmonitor/jmonitor-bundle'], $source->asked);
    }

    public function testAFetchInProgressGivesNothingForAMinute(): void
    {
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem(self::KEY)->set(['release' => null]));
        $source = new FakeReleaseSource(['jmonitor/collector' => '2.7.0']);

        static::assertNull((new Releases($cache, $source))->latest('jmonitor/collector'));
        static::assertSame([], $source->asked);
    }

    public function testTheGuardOfAFetchLastsAMinute(): void
    {
        $cache = new class extends ArrayAdapter {
            /** @var list<int|null> */
            public array $lifetimes = [];

            public function save(\Psr\Cache\CacheItemInterface $item): bool
            {
                $expiry = (fn(): float|int|null => $this->expiry)->call($item);
                $this->lifetimes[] = $expiry === null ? null : (int) round($expiry - microtime(true));

                return parent::save($item);
            }
        };
        (new Releases($cache, new FakeReleaseSource(['jmonitor/collector' => '2.7.0'])))->latest('jmonitor/collector');
        (new Releases($cache, new FakeReleaseSource()))->latest('jmonitor/jmonitor-bundle');

        static::assertSame([60, 86_400, 60, 3_600, 3_600], $cache->lifetimes);
    }

    public function testACachedUrlOutsideGithubIsFetchedAgain(): void
    {
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem(self::KEY)->set(['release' => ['version' => '2.7.0', 'url' => 'javascript:alert(1)']]));
        $source = new FakeReleaseSource(['jmonitor/collector' => '2.7.0']);

        static::assertSame(self::URL, (new Releases($cache, $source))->latest('jmonitor/collector')?->url);
        static::assertCount(1, $source->asked);
    }

    public function testACachedValueOfUnknownShapeIsFetchedAgain(): void
    {
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem(self::KEY)->set('garbage'));
        $source = new FakeReleaseSource(['jmonitor/collector' => '2.7.0']);

        static::assertEquals(new LatestRelease('2.7.0', self::URL), (new Releases($cache, $source))->latest('jmonitor/collector'));
        static::assertCount(1, $source->asked);
    }
}
