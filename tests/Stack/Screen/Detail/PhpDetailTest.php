<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\PhpDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;

final class PhpDetailTest extends TestCase
{
    use DescribesSections;

    public function testPhpShowsItsOpcacheItsApcuItsFpmThenItsRuntime(): void
    {
        $snapshot = Snapshots::of(Component::Php, ['php' => ['version' => '8.2.29'] + Snapshots::php(), 'eol.php' => Snapshots::cycles()]);

        $blocks = (new PhpDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([
            ['box', 'OPcache', ['Memory' => self::nb('70 %'), 'Hit rate' => self::nb('90.8 %')]],
            ['box', 'APCu', ['Memory' => self::nb('75 %'), 'Hit rate' => self::nb('90 %')]],
            ['box', 'PHP-FPM', [
                'Busy workers' => self::nb('2 / 8'),
                'Pool' => 'www',
                'Process manager' => 'dynamic',
                'Requests' => '—',
                'Queue' => '0',
                'pm.max_children reached' => self::nb('3 times') . ' [Info]',
                'Slow requests' => '1',
            ]],
            ['box', 'Runtime', [
                'SAPI' => 'fpm-fcgi',
                'memory_limit' => self::nb('128 MB'),
                'max_execution_time' => self::nb('30 s'),
                'display_errors' => 'off',
                'realpath_cache_size' => self::nb('4 MB'),
            ]],
        ], self::describe($blocks));
        self::assertSame(['OPcache / Memory', 'OPcache / Hit rate', 'APCu / Memory', 'APCu / Hit rate'], array_keys(self::shares($blocks)), 'the workers of PHP-FPM draw no bar');
        self::assertEqualsWithDelta([70.0, 90.8, 75.0, 90.0], array_values(self::shares($blocks)), 0.1);
        self::assertSame(
            ['PHP-FPM / pm.max_children reached', 'Runtime / memory_limit', 'Runtime / max_execution_time', 'Runtime / display_errors', 'Runtime / realpath_cache_size'],
            self::settings($blocks),
        );
        self::assertContains('php.security_only', array_map(static fn(Finding $finding): string => $finding->id, self::findings($snapshot)), 'the version and its support are left to the head of the page and to its check');

        $hints = array_map(static fn(?string $hint): ?string => $hint === null ? null : str_replace(self::NBSP, ' ', $hint), self::hints($blocks));
        self::assertSame('57 MB used and 9.5 MB wasted, of 95 MB', $hints['OPcache / Memory']);
        self::assertSame('since server start', $hints['OPcache / Hit rate']);
        self::assertSame('24 MB of 32 MB', $hints['APCu / Memory']);
        self::assertSame('since server start', $hints['APCu / Hit rate']);
        self::assertSame('at the next refresh', $hints['PHP-FPM / Requests']);
        self::assertSame('since PHP-FPM started', $hints['PHP-FPM / pm.max_children reached']);
        self::assertSame('since PHP-FPM started', $hints['PHP-FPM / Slow requests']);
        self::assertArrayNotHasKey('Runtime / Version', $hints);
    }

    public function testRatesOverTheLastSamplesSayTheirSpan(): void
    {
        $delta = Snapshots::delta(
            ['opcache' => ['status' => ['opcache_statistics' => ['hits' => 190, 'misses' => 10]]], 'fpm' => ['accepted-conn' => 4880]],
            ['opcache' => ['status' => ['opcache_statistics' => ['hits' => 1090, 'misses' => 110]]], 'fpm' => ['accepted-conn' => 5000]],
        );
        $snapshot = Snapshots::of(Component::Php, ['php' => Snapshots::php()], deltas: ['php' => $delta]);

        $blocks = (new PhpDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(self::nb('90 %'), self::describe($blocks)[0][2]['Hit rate']);
        self::assertSame(self::nb('2 req/s'), self::describe($blocks)[2][2]['Requests']);
        self::assertSame('over the last ' . self::nb('60 s'), self::hints($blocks)['OPcache / Hit rate']);
        self::assertSame('over the last ' . self::nb('60 s'), self::hints($blocks)['PHP-FPM / Requests']);
    }

    public function testARaisedCheckMarksItsValue(): void
    {
        $php = Snapshots::php();
        $php['display_errors'] = '1';
        $php['realpath_cache_size'] = '16K';
        $php['opcache']['status']['memory_usage'] = ['used_memory' => 92_000_000, 'free_memory' => 3_000_000, 'wasted_memory' => 5_000_000];
        $php['opcache']['status']['opcache_statistics']['hits'] = 500;
        $php['opcache']['status']['opcache_statistics']['misses'] = 600;
        $php['apcu']['sma_info']['avail_mem'] = 1_000_000;
        $php['fpm']['listen-queue'] = 2;
        $snapshot = Snapshots::of(Component::Php, ['php' => $php, 'eol.php' => Snapshots::cycles()]);

        $blocks = (new PhpDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);
        $described = self::describe($blocks);

        self::assertSame('on [Warning]', $described[3][2]['display_errors']);
        self::assertSame(self::nb('16 KB') . ' [Info]', $described[3][2]['realpath_cache_size']);
        self::assertSame(['Memory' => self::nb('97 %') . ' [Warning]', 'Hit rate' => self::nb('45.4 %') . ' [Warning]'], $described[0][2]);
        self::assertSame(self::nb('97 %') . ' [Warning]', $described[1][2]['Memory']);
        self::assertSame('2 [Warning]', $described[2][2]['Queue']);
        self::assertSame(['warn', 'warn', 'warn', 'warn'], array_map(static fn(FigureBox $box): ?string => $box->tone(), $blocks), 'each box takes the frame of its first figure marked critical or warning');

        $ended = Snapshots::of(Component::Php, ['php' => ['version' => '8.1.31'] + Snapshots::php(), 'eol.php' => Snapshots::cycles()]);
        $findings = self::findings($ended);
        $shown = json_encode(self::describe((new PhpDetail())->sections(self::instance($ended), $findings, Snapshots::NOW)), \JSON_THROW_ON_ERROR);

        self::assertContains('php.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertStringNotContainsString('8.1.31', $shown, 'the version is only in the head of the page');
        self::assertStringNotContainsString('End of life', $shown);
    }

    public function testOnAQuietSiteTheFigureAndTheCheckShowTheSameHitRate(): void
    {
        $php = Snapshots::php();
        $php['opcache']['status']['opcache_statistics']['hits'] = 7_000;
        $php['opcache']['status']['opcache_statistics']['misses'] = 3_000;
        $delta = Snapshots::delta(
            ['opcache' => ['status' => ['opcache_statistics' => ['hits' => 6_970, 'misses' => 3_000]]]],
            ['opcache' => ['status' => ['opcache_statistics' => ['hits' => 7_000, 'misses' => 3_000]]]],
        );
        $snapshot = Snapshots::of(Component::Php, ['php' => $php], deltas: ['php' => $delta]);
        $findings = self::findings($snapshot);

        $blocks = (new PhpDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(self::nb('70 %') . ' [Warning]', self::describe($blocks)[0][2]['Hit rate']);
        self::assertSame('since server start', self::hints($blocks)['OPcache / Hit rate']);
        self::assertSame('OPcache hit rate is ' . self::nb('70 %') . ' since server start', array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.opcache_hit_rate'))[0]->sentence);
    }

    public function testTheMaxChildrenFigureShowsWhatItsCheckJudges(): void
    {
        $delta = Snapshots::delta(['fpm' => ['max-children-reached' => 1]], ['fpm' => ['max-children-reached' => 3]]);
        $recent = Snapshots::of(Component::Php, ['php' => Snapshots::php()], deltas: ['php' => $delta]);
        $findings = self::findings($recent);

        $blocks = (new PhpDetail())->sections(self::instance($recent), $findings, Snapshots::NOW);

        self::assertSame(self::nb('2 times') . ' [Warning]', self::describe($blocks)[2][2]['pm.max_children reached']);
        self::assertSame('over the last ' . self::nb('60 s'), self::hints($blocks)['PHP-FPM / pm.max_children reached']);
        self::assertSame(
            'PHP-FPM reached pm.max_children 2 times over the last ' . self::nb('60 s'),
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.fpm_max_children'))[0]->sentence,
        );

        $quiet = Snapshots::of(Component::Php, ['php' => Snapshots::php()], deltas: ['php' => Snapshots::delta(['fpm' => ['max-children-reached' => 3]], ['fpm' => ['max-children-reached' => 3]])]);
        $blocks = (new PhpDetail())->sections(self::instance($quiet), self::findings($quiet), Snapshots::NOW);

        self::assertSame(self::nb('3 times') . ' [Info]', self::describe($blocks)[2][2]['pm.max_children reached']);
        self::assertSame('since PHP-FPM started', self::hints($blocks)['PHP-FPM / pm.max_children reached']);

        $once = Snapshots::of(Component::Php, ['php' => Snapshots::php()], deltas: ['php' => Snapshots::delta(['fpm' => ['max-children-reached' => 2]], ['fpm' => ['max-children-reached' => 3]])]);

        self::assertSame('once [Warning]', self::describe((new PhpDetail())->sections(self::instance($once), self::findings($once), Snapshots::NOW))[2][2]['pm.max_children reached']);
    }

    public function testTheCheckAndTheFigureShowTheSameRealpathCacheSize(): void
    {
        $snapshot = Snapshots::of(Component::Php, ['php' => ['realpath_cache_size' => '20000'] + Snapshots::php()]);
        $findings = self::findings($snapshot);

        $fact = self::describe((new PhpDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW))[3][2]['realpath_cache_size'];
        $sentence = array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.realpath_cache_size'))[0]->sentence;

        self::assertSame(self::nb('20 KB') . ' [Info]', $fact);
        self::assertSame('realpath_cache_size is ' . self::nb('20 KB'), $sentence);
    }

    public function testAFigureNeverShowsAThresholdItDidNotReach(): void
    {
        $php = Snapshots::php();
        $php['opcache']['status']['opcache_statistics']['hits'] = 846;
        $php['opcache']['status']['opcache_statistics']['misses'] = 154;
        $snapshot = Snapshots::of(Component::Php, ['php' => $php]);
        $findings = self::findings($snapshot);

        self::assertSame(self::nb('84.6 %') . ' [Warning]', self::describe((new PhpDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW))[0][2]['Hit rate']);
        self::assertSame('OPcache hit rate is ' . self::nb('84.6 %') . ' since server start', array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'php.opcache_hit_rate'))[0]->sentence);
    }

    public function testOpcacheThatDoesNotRunIsAStatusWithoutABar(): void
    {
        $php = Snapshots::php();
        $php['opcache'] = false;
        $absent = Snapshots::of(Component::Php, ['php' => $php]);
        $php['opcache'] = ['status' => ['opcache_enabled' => false]];
        $off = Snapshots::of(Component::Php, ['php' => $php]);

        self::assertSame(['box', 'OPcache', ['Status' => 'not available [Warning]']], self::describe((new PhpDetail())->sections(self::instance($absent), self::findings($absent), Snapshots::NOW))[0]);
        self::assertSame(['box', 'OPcache', ['Status' => 'off [Warning]']], self::describe((new PhpDetail())->sections(self::instance($off), self::findings($off), Snapshots::NOW))[0]);
        self::assertArrayNotHasKey('OPcache / Status', self::shares((new PhpDetail())->sections(self::instance($off), self::findings($off), Snapshots::NOW)));
    }

    public function testTheEndOfLifeHasNoWaitingState(): void
    {
        $snapshot = Snapshots::of(Component::Php, ['php' => ['version' => '8.2.29'] + Snapshots::php()], ['eol.php' => ResultState::Pending]);

        $blocks = (new PhpDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['OPcache', 'APCu', 'PHP-FPM', 'Runtime'], self::titles($blocks));
    }

    public function testNoFpmBoxOutsideFpm(): void
    {
        $php = Snapshots::php();
        unset($php['fpm']);
        $php['sapi_name'] = 'apache2handler';
        $snapshot = Snapshots::of(Component::Php, ['php' => $php]);

        self::assertSame(['OPcache', 'APCu', 'Runtime'], self::titles((new PhpDetail())->sections(self::instance($snapshot), [], Snapshots::NOW)));
    }

    public function testNoApcuBoxWhenApcuIsOff(): void
    {
        $php = Snapshots::php();
        $php['apcu']['config']['apc.enabled'] = false;
        $off = Snapshots::of(Component::Php, ['php' => $php]);
        unset($php['apcu']);
        $absent = Snapshots::of(Component::Php, ['php' => $php]);

        self::assertSame(['OPcache', 'PHP-FPM', 'Runtime'], self::titles((new PhpDetail())->sections(self::instance($off), [], Snapshots::NOW)));
        self::assertSame(['OPcache', 'PHP-FPM', 'Runtime'], self::titles((new PhpDetail())->sections(self::instance($absent), [], Snapshots::NOW)));
    }

    public function testTheRequestsOfTheFpmWorkersAreNowhere(): void
    {
        $php = Snapshots::php();
        $php['fpm']['procs'] = [
            ['pid' => 12, 'state' => 'Running', 'request method' => 'POST', 'request uri' => '/checkout?token=s3cr3t', 'script' => '/srv/app/public/index.php', 'user' => 'alice'],
        ];
        $snapshot = Snapshots::of(Component::Php, ['php' => $php]);

        $shown = serialize((new PhpDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW));

        foreach (['s3cr3t', '/checkout', 'alice', 'index.php', 'Running'] as $secret) {
            self::assertStringNotContainsString($secret, $shown);
        }
    }

    public function testABoxSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $snapshot = Snapshots::of(Component::Php, [], ['php' => ResultState::Pending, 'eol.php' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures']], self::describe((new PhpDetail())->sections(self::instance($snapshot), [], Snapshots::NOW)));
        self::assertSame([], (new PhpDetail())->sections(self::instance($snapshot), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = Snapshots::of(Component::Php, ['php' => Snapshots::php()], ['php' => ResultState::Stale]);

        $blocks = (new PhpDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['OPcache', 'APCu', 'PHP-FPM', 'Runtime'], self::titles($blocks));
        self::assertSame([], self::ages($blocks));
    }

    public function testAFailedRenewalOfTheMainValueLeavesItsReasonToItsCheck(): void
    {
        $snapshot = new ComponentSnapshot(Component::Php, [
            'php' => new CollectorResult('php', Snapshots::php(), ResultState::Stale, 'The status page of PHP-FPM did not answer', Snapshots::NOW - 120, expiresAt: Snapshots::NOW + 30),
        ]);

        $blocks = (new PhpDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['OPcache', 'APCu', 'PHP-FPM', 'Runtime'], self::titles($blocks), 'the last values read, without a notice');
        self::assertSame([], self::ages($blocks));
        self::assertSame(
            ['php.failed', 'PHP could not be read again', 'The status page of PHP-FPM did not answer'],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->headline, $finding->cause], self::findings($snapshot))[0],
        );
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            (new PhpDetail())->sections(self::instance(Snapshots::of(Component::Php, ['php' => []])), [], Snapshots::NOW),
            (new PhpDetail())->sections(self::instance(Snapshots::of(Component::Php, ['php' => [
                'version' => ['8.4'],
                'memory_limit' => '-1',
                'max_execution_time' => 0,
                'display_errors' => 'stderr',
                'realpath_cache_size' => 'lots',
                'opcache' => ['status' => 'on', 'config' => 7],
                'apcu' => ['config' => ['apc.enabled' => '1'], 'sma_info' => 'x', 'cache_info' => null],
                'fpm' => ['pool' => ['www'], 'active-processes' => 'many', 'procs' => 'none'],
            ], 'eol.php' => ['cycles' => 'soon']])), [], Snapshots::NOW),
        ]);

        self::assertSame([
            ['box', 'OPcache', ['Status' => '—']],
            ['box', 'Runtime', ['SAPI' => '—', 'memory_limit' => '—', 'max_execution_time' => '—', 'display_errors' => '—', 'realpath_cache_size' => '—']],
        ], self::describe($empty));
        self::assertSame([
            ['box', 'OPcache', ['Status' => '—']],
            ['box', 'APCu', ['Memory' => '—', 'Hit rate' => '—']],
            ['box', 'PHP-FPM', [
                'Busy workers' => '—',
                'Pool' => '—',
                'Process manager' => '—',
                'Requests' => '—',
                'Queue' => '—',
                'pm.max_children reached' => '—',
                'Slow requests' => '—',
            ]],
            ['box', 'Runtime', ['SAPI' => '—', 'memory_limit' => 'unlimited', 'max_execution_time' => 'unlimited', 'display_errors' => 'on', 'realpath_cache_size' => '—']],
        ], self::describe($odd));
        self::assertSame([[], []], [self::shares($empty), self::shares($odd)]);
    }
}
