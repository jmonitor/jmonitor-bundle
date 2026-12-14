<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ServerDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ServerDetailTest extends TestCase
{
    use DescribesSections;

    public function testTheServerHasOneCardPerGaugeThenItsSystemAndItsLoadAside(): void
    {
        $snapshot = Snapshots::of(Component::System, ['system' => Snapshots::system()]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertCount(1, $sections);
        self::assertSame([
            'cpu' => ['CPU usage', [], ['CPU usage' => '62 % (ok, Healthy, 4 cores)']],
            'memory' => ['RAM usage', [], ['RAM usage' => '75 % (ok, Healthy, 5.6 GB / 7.5 GB)']],
            'disk' => ['Disk usage', [], ['Disk usage' => '75 % (ok, Healthy, 70 GB / 93 GB)']],
            'system' => ['System information', [], [
                'Hostname' => 'web-1',
                'OS' => 'Debian GNU/Linux 12 (bookworm)',
                'Server time' => '2025-10-09 10:53',
                'Time zone' => 'Europe/Paris',
                'Uptime' => '1 d',
            ]],
            'load' => ['Load average', [], [
                '1 min' => '2.48',
                '5 min' => '1.10',
                '15 min' => '0.90',
            ]],
        ], self::plain(self::cards($sections)));
        self::assertSame(['cpu / CPU usage' => 'The load over 1 minute, against the CPU cores'], array_filter(self::cardHints($sections)));
        self::assertSame([false, false, false, true, true], array_map(static fn($card): bool => $card->aside, self::detailCards($sections)));

        foreach (array_slice(self::detailCards($sections), 0, 3) as $card) {
            self::assertTrue($card->zones[0]->parts[0]->titled, $card->key . ': its card names it');
        }
    }

    public function testTheCpuTheMemoryAndTheDiskCarryTheirCurveOverThePeriod(): void
    {
        $snapshot = Snapshots::of(Component::System, ['system' => Snapshots::system()]);
        $cpu = new Series([...array_fill(0, 59, null), 62.0], 1_765_000_000, 360);
        $memory = new Series(array_fill(0, 60, 75.0), 1_765_000_000, 360);
        $disk = new Series([...array_fill(0, 30, null), ...array_fill(0, 30, 40.0)], 1_765_000_000, 360);

        $sections = self::detail()->withCurves([$cpu, $memory, $disk])->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        $curves = [];
        foreach (array_slice(self::detailCards($sections), 0, 3) as $card) {
            $curves[$card->key] = $card->zones[0]->parts[0]->curve;
        }

        self::assertSame(['cpu' => $cpu, 'memory' => $memory, 'disk' => $disk], $curves);
        self::assertNull(self::detailCards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))[0]->zones[0]->parts[0]->curve);
    }

    public function testInAContainerTheCgroupLimitsAreShownAndTheLoadIsNotJudged(): void
    {
        $system = Snapshots::system();
        $system['cgroup'] = ['memory_limit' => 2_147_483_648, 'cpu_quota' => 1.5];
        $system['os']['uptime'] = 3 * 86_400 + 4 * 3_600 + 120;
        $system['cpu']['load'] = 130;
        $snapshot = Snapshots::of(Component::System, ['system' => $system]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);
        $cards = self::plain(self::cards($sections));

        self::assertSame('130 % (info, 4 cores)', $cards['cpu'][2]['CPU usage'], 'the load of the host node is only an information');
        self::assertSame('Load is measured on the host node', self::cardHints($sections)['cpu / CPU usage']);
        self::assertSame('3 d 4 h', $cards['system'][2]['Uptime']);
        self::assertSame('2 GB', $cards['system'][2]['Memory limit']);
        self::assertSame('1.5 CPUs', $cards['system'][2]['CPU quota']);
    }

    public function testARaisedCheckGivesItsToneToItsGauge(): void
    {
        $system = Snapshots::system();
        $system['disk']['free'] = 3_000_000_000;
        $system['ram']['available'] = 1_000_000_000;
        $system['cpu']['load'] = 130;
        $snapshot = Snapshots::of(Component::System, ['system' => $system]);

        $cards = self::plain(self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)));

        self::assertSame([
            'CPU usage' => '130 % (warn, Warning, 4 cores)',
            'RAM usage' => '87.5 % (warn, Warning, 6.5 GB / 7.5 GB)',
            'Disk usage' => '97 % (bad, Critical, 90 GB / 93 GB)',
        ], $cards['cpu'][2] + $cards['memory'][2] + $cards['disk'][2]);

        $ignored = new ServerDetail(new StackChecks(['system.disk'], false, new MockClock('@' . Snapshots::NOW)));

        self::assertSame(
            '75 % (info, 70 GB / 93 GB)',
            self::plain(self::cards($ignored->sections(self::instance(Snapshots::of(Component::System, ['system' => Snapshots::system()])), [], Snapshots::NOW)))['disk'][2]['Disk usage'],
            'an ignored check judges nothing',
        );
    }

    public function testAGaugeNeverShowsAThresholdItDidNotReach(): void
    {
        foreach ([154 => '84.6 % (ok, Healthy', 54 => '94.6 % (warn, Warning'] as $available => $shown) {
            $system = Snapshots::system();
            $system['ram'] = ['total' => 1_000, 'available' => $available];
            $snapshot = Snapshots::of(Component::System, ['system' => $system]);

            self::assertStringStartsWith($shown, self::plain(self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)))['memory'][2]['RAM usage']);
        }
    }

    public function testABoxSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        foreach ([ResultState::Pending, ResultState::Busy] as $state) {
            $snapshot = Snapshots::of(Component::System, [], ['system' => $state]);

            self::assertSame([['reading', 'More figures']], self::describe(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));
            self::assertSame([], self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW, false));
        }

        $sections = self::detail()->sections(self::instance(new ComponentSnapshot(Component::System, [])), [], Snapshots::NOW);

        self::assertInstanceOf(FigureBox::class, $sections[0]);
        self::assertSame('More figures', $sections[0]->title);
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = new ComponentSnapshot(Component::System, [
            'system' => new CollectorResult('system', Snapshots::system(), ResultState::Stale, collectedAt: Snapshots::NOW - 185, expiresAt: Snapshots::NOW - 125),
        ]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['cpu', 'memory', 'disk', 'system', 'load'], array_keys(self::cards($sections)));
        self::assertSame([], array_filter(array_map(static fn($card): ?object => $card->age, self::detailCards($sections))));
    }

    public function testAFailedRenewalOfTheMainValueLeavesItsReasonToItsCheck(): void
    {
        $snapshot = new ComponentSnapshot(Component::System, [
            'system' => new CollectorResult('system', Snapshots::system(), ResultState::Stale, 'open_basedir forbids /proc', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 480),
        ]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['cpu', 'memory', 'disk', 'system', 'load'], array_keys(self::cards($sections)));
        self::assertSame([], array_filter(array_map(static fn($card): ?object => $card->age, self::detailCards($sections))));
        self::assertSame(
            [['system.failed', 'Server could not be read again', 'open_basedir forbids /proc']],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->headline, $finding->cause], self::findings($snapshot)),
        );
    }

    public function testAFailedServerLeavesItsReasonToItsCheck(): void
    {
        $failed = Snapshots::of(Component::System, [], ['system' => ResultState::Failed]);

        self::assertSame([], self::detail()->sections(self::instance($failed), [], Snapshots::NOW));
        self::assertSame([], self::detail()->sections(new InstanceState(null, null, 'Not on Linux', null), [], Snapshots::NOW));
        self::assertSame([], self::detail()->sections(self::instance(new ComponentSnapshot(Component::System, [], 'Not on Linux')), [], Snapshots::NOW));
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            self::detail()->sections(self::instance(Snapshots::of(Component::System, ['system' => []])), [], Snapshots::NOW),
            self::detail()->sections(self::instance(Snapshots::of(Component::System, ['system' => [
                'cpu' => 'busy',
                'ram' => ['total' => 'lots', 'available' => []],
                'disk' => null,
                'os' => ['pretty_name' => ['Linux'], 'uptime' => -5],
                'hostname' => 42,
                'time' => 1_780_000_000,
                'timezone' => 'Mars/Olympus',
                'cgroup' => 'none',
            ]])), [], Snapshots::NOW),
        ]);

        self::assertSame([
            'cpu' => ['CPU usage', [], ['CPU usage' => '— (info)']],
            'memory' => ['RAM usage', [], ['RAM usage' => '— (info)']],
            'disk' => ['Disk usage', [], ['Disk usage' => '— (info)']],
            'system' => ['System information', [], [
                'Hostname' => '—',
                'OS' => '—',
                'Server time' => '—',
                'Time zone' => '—',
                'Uptime' => '—',
            ]],
            'load' => ['Load average', [], ['1 min' => '—', '5 min' => '—', '15 min' => '—']],
        ], self::plain(self::cards($empty)));
        self::assertSame('42', self::cards($odd)['system'][2]['Hostname']);
        self::assertSame('2026-05-28 20:26', self::cards($odd)['system'][2]['Server time'], 'in UTC when its time zone is unknown');
        self::assertSame('—', self::cards($odd)['system'][2]['Uptime']);
    }

    private static function detail(): ServerDetail
    {
        return new ServerDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }
}
