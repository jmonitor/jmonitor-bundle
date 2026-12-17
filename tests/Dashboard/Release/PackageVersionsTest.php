<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Release;

use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\Release\Releases;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Version;
use Jmonitor\JmonitorBundle\Tests\Fixtures\Release\FakeReleaseSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class PackageVersionsTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?Mark, ?string}>
     */
    public static function versions(): iterable
    {
        yield 'older' => ['v2.6.0', new Mark('info', '2.7.0 available'), 'https://github.com/jmonitor/collector/releases/tag/v2.7.0'];
        yield 'older without v' => ['2.6.0', new Mark('info', '2.7.0 available'), 'https://github.com/jmonitor/collector/releases/tag/v2.7.0'];
        yield 'the latest' => ['v2.7.0', new Mark('ok', 'Up to date'), null];
        yield 'newer' => ['v2.8.0', new Mark('ok', 'Up to date'), null];
        yield 'a development branch' => ['dev-3.x', null, null];
        yield 'a pre-release' => ['v3.0.0-beta1', null, null];
    }

    #[DataProvider('versions')]
    public function testAReleasedVersionIsComparedToTheLatestReleaseAndAnyOtherGetsNoMark(string $installed, ?Mark $mark, ?string $link): void
    {
        $settings = self::packages(['jmonitor/jmonitor-bundle' => 'dev-3.x', 'jmonitor/collector' => $installed], new FakeReleaseSource(['jmonitor/collector' => '2.7.0']))->settings(true);

        static::assertEquals([new CardSetting('jmonitor/jmonitor-bundle', 'dev-3.x'), new CardSetting('jmonitor/collector', $installed, mark: $mark, link: $link)], $settings);
    }

    public function testTheVersionOfTheBundleTellsTheFirstUpdateTheCacheKnowsOf(): void
    {
        $outdated = ['jmonitor/jmonitor-bundle' => 'v3.0.0', 'jmonitor/collector' => 'v2.6.0'];
        $source = new FakeReleaseSource(['jmonitor/jmonitor-bundle' => '3.1.0', 'jmonitor/collector' => '2.7.0']);
        $versions = self::packages($outdated, $source);

        static::assertEquals(new Version('v3.0.0'), $versions->version());
        static::assertSame([], $source->asked);

        $versions->fetchReleases();

        static::assertEquals(new Version('v3.0.0', '3.1.0 available'), $versions->version());

        $versions = self::packages($outdated, new FakeReleaseSource(['jmonitor/jmonitor-bundle' => '3.0.0', 'jmonitor/collector' => '2.7.0']));
        $versions->fetchReleases();

        static::assertEquals(new Version('v3.0.0', 'collector 2.7.0 available'), $versions->version());
        static::assertEquals(new Version('unknown'), self::packages([], $source)->version());
    }

    public function testAVersionUnknownSaysSoAndNoReleaseIsReadForIt(): void
    {
        $source = new FakeReleaseSource(['jmonitor/collector' => '2.7.0']);

        $settings = self::packages([], $source)->settings(true);

        static::assertEquals([new CardSetting('jmonitor/jmonitor-bundle', 'unknown'), new CardSetting('jmonitor/collector', 'unknown')], $settings);
        static::assertSame([], $source->asked);
    }

    public function testAPageReadsNoReleaseAndShowsTheVersionsWithoutMarkUntilARefreshFetchedThem(): void
    {
        $source = new FakeReleaseSource(['jmonitor/jmonitor-bundle' => '3.0.0', 'jmonitor/collector' => '2.7.0']);
        $versions = self::packages(['jmonitor/jmonitor-bundle' => 'v3.0.0', 'jmonitor/collector' => 'v2.6.0'], $source);

        static::assertEquals([new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0'), new CardSetting('jmonitor/collector', 'v2.6.0')], $versions->settings(false));
        static::assertSame([], $source->asked);

        $versions->settings(true);
        $versions->settings(true);

        static::assertSame(['jmonitor/jmonitor-bundle', 'jmonitor/collector'], $source->asked, 'a refresh reads each release once, then the cache');
        static::assertSame(['Up to date', '2.7.0 available'], array_map(static fn(CardSetting $setting): ?string => $setting->mark?->label, $versions->settings(false)));
    }

    public function testAnUnreachableGithubLeavesBothVersionsWithoutMarkAndIsAskedOnce(): void
    {
        $source = new FakeReleaseSource();

        $settings = self::packages(['jmonitor/jmonitor-bundle' => 'v3.0.0', 'jmonitor/collector' => 'v2.6.0'], $source)->settings(true);

        static::assertEquals([new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0'), new CardSetting('jmonitor/collector', 'v2.6.0')], $settings);
        static::assertSame(['jmonitor/jmonitor-bundle'], $source->asked);
    }

    public function testWithoutACacheForTheReleasesNoneIsReadAndNoVersionHasAMark(): void
    {
        $settings = (new PackageVersions(null, installed: ['jmonitor/jmonitor-bundle' => 'v3.0.0', 'jmonitor/collector' => 'v2.6.0']))->settings(true);

        static::assertEquals([new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0'), new CardSetting('jmonitor/collector', 'v2.6.0')], $settings);
    }

    public function testWithoutGivenVersionsTheyAreThoseComposerInstalled(): void
    {
        $settings = (new PackageVersions(new Releases(new ArrayAdapter(), new FakeReleaseSource())))->settings(false);

        static::assertSame(['jmonitor/jmonitor-bundle', 'jmonitor/collector'], array_map(static fn(CardSetting $setting): string => $setting->label, $settings));
        static::assertNotSame('unknown', $settings[1]->value, 'the collector is a dependency of the bundle');
    }

    /**
     * @param array<string, string> $installed
     */
    private static function packages(array $installed, FakeReleaseSource $source): PackageVersions
    {
        return new PackageVersions(new Releases(new ArrayAdapter(), $source), installed: $installed);
    }
}
