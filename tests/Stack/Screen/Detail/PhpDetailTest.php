<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\PhpDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PhpDetailTest extends TestCase
{
    use DescribesSections;

    public function testPhpShowsItsVersionAndItsExecutionModeThenOpcacheApcuFpmAndItsFilesItsSettingsAside(): void
    {
        $snapshot = Snapshots::of(Component::Php, ['php' => ['version' => '8.2.29'] + Snapshots::php(), 'eol.php' => Snapshots::cycles()]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertCount(6, $sections, 'the version beside the execution mode, the settings, then OPcache, APCu, PHP-FPM and the files, one row each');
        self::assertContainsOnlyInstancesOf(DetailRow::class, $sections);
        self::assertSame([
            'version' => ['Version', ['Security fixes only {warn}'], [
                'Version' => '8.2.29',
                'Active support' => 'ended 31 Dec 2024',
                'Security fixes' => 'until 31 Dec 2026',
            ]],
            'mode' => ['Execution mode', [], ['Execution mode' => 'fpm-fcgi']],
            'config' => ['Config', [], [
                'memory_limit' => '128 MB',
                'max_execution_time' => '30 s',
                'display_errors' => 'off {ok}',
                'log_errors' => 'on {ok}',
                'error_log' => '/var/log/php/error.log',
                'error_reporting' => 'E_ALL',
                'post_max_size' => '8 MB',
                'upload_max_filesize' => '2 MB',
                'date.timezone' => 'UTC',
                'realpath_cache_size' => '4 MB',
                'realpath_cache_ttl' => '600 s',
            ]],
            'opcache' => ['OPcache', ['Enabled {ok}', 'CLI: disabled'], [
                'Memory usage' => '70 % (ok, Healthy)',
                'Hit rate' => '90.8 % {ok}',
                'Used' => '57 MB',
                'Available' => '29 MB',
                'Wasted' => '9.5 MB',
                'memory_consumption' => '128 MB',
                'preload' => 'Disabled {warn}',
                'revalidate_freq' => 'Disabled {ok}',
                'max_accelerated_files' => '20,000',
            ]],
            'apcu' => ['APCu', ['Enabled {ok}', 'CLI: disabled'], [
                'Memory usage' => '75 % (ok, Enough cache)',
                'Hit rate' => '90 %',
                'Used' => '24 MB',
                'Available' => '8 MB',
                'shm_size' => '32 MB',
                'segments' => '1',
                'ttl' => '0',
            ]],
            'fpm' => ['PHP-FPM', [], [
                'Busy workers' => '2 / 8 (info)',
                'Pool' => 'www',
                'Process manager' => 'dynamic',
                'Requests' => '—',
                'Queue' => '0',
                'pm.max_children reached' => '3 times [Info]',
                'Slow requests' => '1',
            ]],
            'inventory' => ['INI files and extensions', [], [
                'INI files (2)' => ['/etc/php/8.4/fpm/php.ini', 'conf.d/10-opcache.ini'],
                'Extensions (4)' => ['apcu', 'Core', 'json', 'Zend OPcache'],
            ]],
        ], self::plain(self::cards($sections)));
        self::assertContains('php.security_only', array_map(static fn(Finding $finding): string => $finding->id, self::findings($snapshot)), 'the badge of the version and its check say the same');
        self::assertNull(self::detailCards($sections)[0]->badges[0]->hint, 'the dates of the support are in view');
        self::assertSame(
            ['config'],
            array_values(array_map(static fn($card): string => $card->key, array_filter(self::detailCards($sections), static fn($card): bool => $card->aside))),
            'the settings alone stand beside the rest',
        );
        self::assertSame(
            ['inventory'],
            array_values(array_map(static fn($card): string => $card->key, array_filter(self::detailCards($sections), static fn($card): bool => $card->narrow))),
            'the files, listed in the order they load, keep a width of their own',
        );
        self::assertSame([], array_filter(self::detailCards($sections), static fn($card): bool => $card->bounded), 'nothing scrolls');

        $hints = array_filter(self::plain(self::cardHints($sections)));
        self::assertSame([
            'opcache / Hit rate' => 'since server start',
            'opcache / preload' => 'opcache.preload is not set: Symfony recommends config/preload.php',
            'opcache / revalidate_freq' => 'opcache.validate_timestamps is off',
            'apcu / Hit rate' => 'since server start',
            'fpm / Requests' => 'at the next refresh',
            'fpm / pm.max_children reached' => 'since PHP-FPM started',
            'fpm / Slow requests' => 'since PHP-FPM started',
        ], $hints);
    }

    public function testRatesOverTheLastSamplesSayTheirSpan(): void
    {
        $delta = Snapshots::delta(
            ['opcache' => ['status' => ['opcache_statistics' => ['hits' => 190, 'misses' => 10]]], 'fpm' => ['accepted-conn' => 4880]],
            ['opcache' => ['status' => ['opcache_statistics' => ['hits' => 1090, 'misses' => 110]]], 'fpm' => ['accepted-conn' => 5000]],
        );
        $snapshot = Snapshots::of(Component::Php, ['php' => Snapshots::php()], deltas: ['php' => $delta]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);
        $cards = self::plain(self::cards($sections));

        self::assertSame('90 % {ok}', $cards['opcache'][2]['Hit rate'], 'in green while its check lets it pass');
        self::assertSame('2 req/s', $cards['fpm'][2]['Requests']);
        self::assertSame('over the last 60 s', self::plain(self::cardHints($sections))['opcache / Hit rate']);
        self::assertSame('over the last 60 s', self::plain(self::cardHints($sections))['fpm / Requests']);
    }

    public function testARaisedCheckGivesItsToneToItsValue(): void
    {
        $php = Snapshots::php();
        $php['display_errors'] = '1';
        $php['realpath_cache_size'] = '16K';
        $php['realpath_cache_ttl'] = 120;
        $php['opcache']['status']['memory_usage'] = ['used_memory' => 92_000_000, 'free_memory' => 3_000_000, 'wasted_memory' => 5_000_000];
        $php['opcache']['status']['opcache_statistics']['hits'] = 500;
        $php['opcache']['status']['opcache_statistics']['misses'] = 600;
        $php['apcu']['sma_info']['avail_mem'] = 1_000_000;
        $php['fpm']['listen-queue'] = 2;
        $snapshot = Snapshots::of(Component::Php, ['php' => $php, 'eol.php' => Snapshots::cycles()]);

        $cards = self::plain(self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)));

        self::assertSame('on [Warning]', $cards['config'][2]['display_errors']);
        self::assertSame('16 KB [Info]', $cards['config'][2]['realpath_cache_size']);
        self::assertSame('120 s [Info]', $cards['config'][2]['realpath_cache_ttl']);
        self::assertSame('97 % (warn, Almost full)', $cards['opcache'][2]['Memory usage']);
        self::assertSame('45.4 % [Warning]', $cards['opcache'][2]['Hit rate']);
        self::assertSame('97 % (warn, Almost full)', $cards['apcu'][2]['Memory usage']);
        self::assertSame('2 [Warning]', $cards['fpm'][2]['Queue']);

        $ended = Snapshots::of(Component::Php, ['php' => ['version' => '8.1.31'] + Snapshots::php(), 'eol.php' => Snapshots::cycles()]);

        self::assertContains('php.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, self::findings($ended)));
        self::assertSame(['End of life {bad}'], self::cards(self::detail()->sections(self::instance($ended), self::findings($ended), Snapshots::NOW))['version'][1]);
    }

    public function testAGaugeNoCheckJudgesIsBlueWithoutAWord(): void
    {
        $php = Snapshots::php();
        $php['display_errors'] = '1';
        $php['opcache']['status']['opcache_statistics']['hits'] = 500;
        $php['opcache']['status']['opcache_statistics']['misses'] = 600;
        $snapshot = Snapshots::of(Component::Php, ['php' => $php]);
        $debug = new PhpDetail(new StackChecks([], true, new MockClock('@' . Snapshots::NOW)));

        $cards = self::plain(self::cards($debug->sections(self::instance($snapshot), self::findings($snapshot, true), Snapshots::NOW)));

        self::assertSame('45.4 % {neutral}', $cards['opcache'][2]['Hit rate'], 'the debug mode does not judge the hit rate');
        self::assertSame('on {neutral}', $cards['config'][2]['display_errors'], 'nor display_errors');

        $ignored = new PhpDetail(new StackChecks(['php.opcache_memory'], false, new MockClock('@' . Snapshots::NOW)));
        $plain = Snapshots::of(Component::Php, ['php' => Snapshots::php()]);

        self::assertSame('70 % (info)', self::plain(self::cards($ignored->sections(self::instance($plain), [], Snapshots::NOW)))['opcache'][2]['Memory usage']);

        $php = Snapshots::php();
        $php['opcache']['status']['opcache_statistics']['hits'] = 90;
        $php['opcache']['status']['opcache_statistics']['misses'] = 10;
        $quiet = Snapshots::of(Component::Php, ['php' => $php]);

        self::assertSame('90 % {neutral}', self::plain(self::cards(self::detail()->sections(self::instance($quiet), [], Snapshots::NOW)))['opcache'][2]['Hit rate'], 'too few lookups for the check to judge it');
    }

    public function testTheHitRateOfACacheThatStillFillsIsNotJudgedAndSaysWhy(): void
    {
        $php = Snapshots::php();
        $php['opcache']['status']['opcache_statistics']['hits'] = 3_000;
        $php['opcache']['status']['opcache_statistics']['misses'] = 2_000;
        $php['opcache']['status']['opcache_statistics']['num_cached_scripts'] = 2_000;
        $snapshot = Snapshots::of(Component::Php, ['php' => $php]);
        $findings = self::findings($snapshot);
        $sections = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame([], array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.opcache_hit_rate'));
        self::assertSame('60 % {neutral}', self::plain(self::cards($sections))['opcache'][2]['Hit rate']);
        self::assertSame('since server start, not judged while the cache fills', self::cardHints($sections)['opcache / Hit rate']);
    }

    public function testTheSettingsOfOpcacheThatSymfonyAdvisesAgainstAreInOrange(): void
    {
        $settings = static function (array $directives): array {
            $php = Snapshots::php();
            $php['opcache']['config']['directives'] = $directives + $php['opcache']['config']['directives'];
            $sections = self::detail()->sections(self::instance(Snapshots::of(Component::Php, ['php' => $php])), [], Snapshots::NOW);
            $card = self::plain(self::cards($sections))['opcache'][2];
            $hints = self::plain(self::cardHints($sections));

            return [$card['preload'], $hints['opcache / preload'] ?? null, $card['revalidate_freq'], $hints['opcache / revalidate_freq'] ?? null];
        };

        self::assertSame(
            ['Disabled {warn}', 'opcache.preload is not set: Symfony recommends config/preload.php', '2 s {warn}', 'opcache.validate_timestamps is on: Symfony recommends it off in production'],
            $settings(['opcache.validate_timestamps' => true]),
        );
        self::assertSame(
            ['Active {ok}', '/app/config/preload.php', 'Disabled {ok}', 'opcache.validate_timestamps is off'],
            $settings(['opcache.preload' => '/app/config/preload.php']),
        );
        self::assertSame('0 s {warn}', $settings(['opcache.validate_timestamps' => true, 'opcache.revalidate_freq' => 0])[2], 'whatever the delay');
        self::assertSame(['—', null, '2 s', null], $settings(['opcache.preload' => null, 'opcache.validate_timestamps' => null]), 'a setting that is not read is not judged');
    }

    public function testOnAQuietSiteTheFigureAndTheCheckShowTheSameHitRate(): void
    {
        $php = Snapshots::php();
        $php['opcache']['status']['opcache_statistics']['hits'] = 7_000;
        $php['opcache']['status']['opcache_statistics']['misses'] = 3_000;
        $php['opcache']['status']['opcache_statistics']['num_cached_scripts'] = 100;
        $delta = Snapshots::delta(
            ['opcache' => ['status' => ['opcache_statistics' => ['hits' => 6_970, 'misses' => 3_000]]]],
            ['opcache' => ['status' => ['opcache_statistics' => ['hits' => 7_000, 'misses' => 3_000]]]],
        );
        $snapshot = Snapshots::of(Component::Php, ['php' => $php], deltas: ['php' => $delta]);
        $findings = self::findings($snapshot);

        $sections = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame('70 % [Warning]', self::plain(self::cards($sections))['opcache'][2]['Hit rate']);
        self::assertSame('since server start', self::cardHints($sections)['opcache / Hit rate']);
        self::assertSame('OPcache hit rate is ' . self::nb('70 %') . ' since server start', array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.opcache_hit_rate'))[0]->sentence);
    }

    public function testTheMaxChildrenFigureShowsWhatItsCheckJudges(): void
    {
        $delta = Snapshots::delta(['fpm' => ['max-children-reached' => 1]], ['fpm' => ['max-children-reached' => 3]]);
        $recent = Snapshots::of(Component::Php, ['php' => Snapshots::php()], deltas: ['php' => $delta]);
        $findings = self::findings($recent);

        $sections = self::detail()->sections(self::instance($recent), $findings, Snapshots::NOW);

        self::assertSame('2 times [Warning]', self::plain(self::cards($sections))['fpm'][2]['pm.max_children reached']);
        self::assertSame('over the last 60 s', self::plain(self::cardHints($sections))['fpm / pm.max_children reached']);
        self::assertSame(
            'PHP-FPM reached pm.max_children 2 times over the last ' . self::nb('60 s'),
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.fpm_max_children'))[0]->sentence,
        );

        $quiet = Snapshots::of(Component::Php, ['php' => Snapshots::php()], deltas: ['php' => Snapshots::delta(['fpm' => ['max-children-reached' => 3]], ['fpm' => ['max-children-reached' => 3]])]);
        $sections = self::detail()->sections(self::instance($quiet), self::findings($quiet), Snapshots::NOW);

        self::assertSame('3 times [Info]', self::plain(self::cards($sections))['fpm'][2]['pm.max_children reached']);
        self::assertSame('since PHP-FPM started', self::cardHints($sections)['fpm / pm.max_children reached']);

        $once = Snapshots::of(Component::Php, ['php' => Snapshots::php()], deltas: ['php' => Snapshots::delta(['fpm' => ['max-children-reached' => 2]], ['fpm' => ['max-children-reached' => 3]])]);

        self::assertSame('once [Warning]', self::cards(self::detail()->sections(self::instance($once), self::findings($once), Snapshots::NOW))['fpm'][2]['pm.max_children reached']);
    }

    public function testTheCheckAndTheFigureShowTheSameRealpathCacheSize(): void
    {
        $snapshot = Snapshots::of(Component::Php, ['php' => ['realpath_cache_size' => '20000'] + Snapshots::php()]);
        $findings = self::findings($snapshot);

        $shown = self::cards(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW))['config'][2]['realpath_cache_size'];
        $sentence = array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.realpath_cache_size'))[0]->sentence;

        self::assertSame(self::nb('20 KB') . ' [Info]', $shown);
        self::assertSame('realpath_cache_size is ' . self::nb('20 KB'), $sentence);

        $snapshot = Snapshots::of(Component::Php, ['php' => ['realpath_cache_ttl' => 120] + Snapshots::php()]);
        $findings = self::findings($snapshot);

        self::assertSame(self::nb('120 s') . ' [Info]', self::cards(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW))['config'][2]['realpath_cache_ttl']);
        self::assertSame('realpath_cache_ttl is ' . self::nb('120 s'), array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.realpath_cache_ttl'))[0]->sentence);
    }

    public function testTheHitRateNeverShowsAThresholdItDidNotReach(): void
    {
        $php = Snapshots::php();
        $php['opcache']['status']['opcache_statistics']['hits'] = 846;
        $php['opcache']['status']['opcache_statistics']['misses'] = 154;
        $php['opcache']['status']['opcache_statistics']['num_cached_scripts'] = 10;
        $snapshot = Snapshots::of(Component::Php, ['php' => $php]);
        $findings = self::findings($snapshot);

        self::assertSame('84.6 % [Warning]', self::plain(self::cards(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW)))['opcache'][2]['Hit rate']);
        self::assertSame('OPcache hit rate is ' . self::nb('84.6 %') . ' since server start', array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.opcache_hit_rate'))[0]->sentence);
    }

    public function testOpcacheThatDoesNotRunIsABadgeWithoutGauges(): void
    {
        $php = Snapshots::php();
        $php['opcache'] = false;
        $absent = Snapshots::of(Component::Php, ['php' => $php]);
        $php['opcache'] = ['status' => ['opcache_enabled' => false]];
        $off = Snapshots::of(Component::Php, ['php' => $php]);
        $debug = new PhpDetail(new StackChecks([], true, new MockClock('@' . Snapshots::NOW)));

        self::assertSame(['OPcache', ['Not available {warn}'], []], self::cards(self::detail()->sections(self::instance($absent), self::findings($absent), Snapshots::NOW))['opcache']);
        self::assertSame(['OPcache', ['Disabled {warn}'], []], self::cards(self::detail()->sections(self::instance($off), self::findings($off), Snapshots::NOW))['opcache']);
        self::assertSame(['OPcache', ['Disabled'], []], self::cards($debug->sections(self::instance($off), self::findings($off, true), Snapshots::NOW))['opcache'], 'its check is only an information in debug mode');
    }

    public function testErrorReportingIsWrittenWithTheNamesOfItsLevels(): void
    {
        $level = static fn(int $reporting): string => self::cards(self::detail()->sections(
            self::instance(Snapshots::of(Component::Php, ['php' => ['error_reporting' => $reporting] + Snapshots::php()])),
            [],
            Snapshots::NOW,
        ))['config'][2]['error_reporting'];

        self::assertSame('E_ALL & ~E_STRICT & ~E_DEPRECATED', $level(\E_ALL & ~\E_DEPRECATED & ~2048));
        self::assertSame('E_ERROR | E_WARNING | E_PARSE', $level(\E_ERROR | \E_WARNING | \E_PARSE));
        self::assertSame('0', $level(0));
    }

    public function testTheEndOfLifeHasNoWaitingState(): void
    {
        $snapshot = Snapshots::of(Component::Php, ['php' => ['version' => '8.2.29'] + Snapshots::php()], ['eol.php' => ResultState::Pending]);

        $cards = self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW));

        self::assertSame(['version', 'mode', 'config', 'opcache', 'apcu', 'fpm', 'inventory'], array_keys($cards));
        self::assertSame(['Version', [], ['Version' => '8.2.29']], $cards['version'], 'neither badge nor date until the support is known');
    }

    public function testOutsideFpmThereIsNoFpmCard(): void
    {
        $php = Snapshots::php();
        unset($php['fpm']);
        $php['sapi_name'] = 'apache2handler';
        $snapshot = Snapshots::of(Component::Php, ['php' => $php]);

        self::assertSame(['version', 'mode', 'config', 'opcache', 'apcu', 'inventory'], array_keys(self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))));
    }

    public function testNoApcuCardWhenApcuIsOff(): void
    {
        $php = Snapshots::php();
        $php['apcu']['config']['apc.enabled'] = false;
        $off = Snapshots::of(Component::Php, ['php' => $php]);
        unset($php['apcu']);
        $absent = Snapshots::of(Component::Php, ['php' => $php]);

        self::assertSame(['version', 'mode', 'config', 'opcache', 'fpm', 'inventory'], array_keys(self::cards(self::detail()->sections(self::instance($off), [], Snapshots::NOW))));
        self::assertSame(['version', 'mode', 'config', 'opcache', 'fpm', 'inventory'], array_keys(self::cards(self::detail()->sections(self::instance($absent), [], Snapshots::NOW))));
    }

    public function testTheRequestsOfTheFpmWorkersAreNowhere(): void
    {
        $php = Snapshots::php();
        $php['fpm']['procs'] = [
            ['pid' => 12, 'state' => 'Running', 'request method' => 'POST', 'request uri' => '/checkout?token=s3cr3t', 'script' => '/srv/app/public/index.php', 'user' => 'alice'],
        ];
        $snapshot = Snapshots::of(Component::Php, ['php' => $php]);

        $shown = serialize(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW));

        foreach (['s3cr3t', '/checkout', 'alice', 'index.php', 'Running'] as $secret) {
            self::assertStringNotContainsString($secret, $shown);
        }
    }

    public function testABoxSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $snapshot = Snapshots::of(Component::Php, [], ['php' => ResultState::Pending, 'eol.php' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures']], self::describe(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));
        self::assertSame([], self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = Snapshots::of(Component::Php, ['php' => Snapshots::php()], ['php' => ResultState::Stale]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['version', 'mode', 'config', 'opcache', 'apcu', 'fpm', 'inventory'], array_keys(self::cards($sections)));
        self::assertSame([], array_filter(array_map(static fn($card): ?object => $card->age, self::detailCards($sections))));
    }

    public function testAFailedRenewalOfTheMainValueLeavesItsReasonToItsCheck(): void
    {
        $snapshot = new ComponentSnapshot(Component::Php, [
            'php' => new CollectorResult('php', Snapshots::php(), ResultState::Stale, 'The status page of PHP-FPM did not answer', Snapshots::NOW - 120, expiresAt: Snapshots::NOW + 30),
        ]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['version', 'mode', 'config', 'opcache', 'apcu', 'fpm', 'inventory'], array_keys(self::cards($sections)), 'the last values read, without a notice');
        self::assertSame([], array_filter(array_map(static fn($card): ?object => $card->age, self::detailCards($sections))));
        self::assertSame(
            ['php.failed', 'PHP could not be read again', 'The status page of PHP-FPM did not answer'],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->headline, $finding->cause], self::findings($snapshot))[0],
        );
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            self::detail()->sections(self::instance(Snapshots::of(Component::Php, ['php' => []])), [], Snapshots::NOW),
            self::detail()->sections(self::instance(Snapshots::of(Component::Php, ['php' => [
                'version' => ['8.4'],
                'memory_limit' => '-1',
                'max_execution_time' => 0,
                'display_errors' => 'stderr',
                'realpath_cache_size' => 'lots',
                'ini_files' => 'many',
                'loaded_extensions' => [7, 'json'],
                'error_reporting' => 'all',
                'opcache' => ['status' => 'on', 'config' => 7],
                'apcu' => ['config' => ['apc.enabled' => '1', 'apc.ttl' => 'x'], 'sma_info' => 'x', 'cache_info' => null],
                'fpm' => ['pool' => ['www'], 'active-processes' => 'many', 'procs' => 'none'],
            ], 'eol.php' => ['cycles' => 'soon']])), [], Snapshots::NOW),
        ]);

        $config = [
            'memory_limit' => '—',
            'max_execution_time' => '—',
            'display_errors' => '—',
            'log_errors' => '—',
            'error_log' => '—',
            'error_reporting' => '—',
            'post_max_size' => '—',
            'upload_max_filesize' => '—',
            'date.timezone' => '—',
            'realpath_cache_size' => '—',
            'realpath_cache_ttl' => '—',
        ];

        self::assertSame([
            'version' => ['Version', [], ['Version' => '—']],
            'mode' => ['Execution mode', [], ['Execution mode' => '—']],
            'config' => ['Config', [], $config],
            'opcache' => ['OPcache', ['—'], []],
            'inventory' => ['INI files and extensions', [], ['INI files (0)' => [], 'Extensions (0)' => []]],
        ], self::cards($empty));
        self::assertSame([
            'version' => ['Version', [], ['Version' => '—']],
            'mode' => ['Execution mode', [], ['Execution mode' => '—']],
            'config' => ['Config', [], ['memory_limit' => 'unlimited {warn}', 'max_execution_time' => 'unlimited {warn}', 'display_errors' => 'on {neutral}'] + $config],
            'opcache' => ['OPcache', ['—'], []],
            'apcu' => ['APCu', ['Enabled {ok}', 'CLI: disabled'], [
                'Memory usage' => '— (info)',
                'Hit rate' => '—',
                'Used' => '—',
                'Available' => '—',
                'shm_size' => '—',
                'segments' => '—',
                'ttl' => '—',
            ]],
            'fpm' => ['PHP-FPM', [], [
                'Busy workers' => '— (info)',
                'Pool' => '—',
                'Process manager' => '—',
                'Requests' => '—',
                'Queue' => '—',
                'pm.max_children reached' => '—',
                'Slow requests' => '—',
            ]],
            'inventory' => ['INI files and extensions', [], ['INI files (0)' => [], 'Extensions (1)' => ['json']]],
        ], self::cards($odd));
    }

    private static function detail(): PhpDetail
    {
        return new PhpDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }
}
