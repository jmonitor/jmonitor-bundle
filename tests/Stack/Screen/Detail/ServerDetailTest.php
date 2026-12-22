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

    public function testTheServerHasOneCardPerGaugeWithItsFiguresThenItsSystemAside(): void
    {
        $snapshot = Snapshots::of(Component::System, ['system' => Snapshots::system()]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertCount(1, $sections);
        self::assertSame([
            'cpu' => ['CPU', [], ['CPU' => '62 % (ok, Healthy)', 'Load 1 min' => '2.48', 'Load 5 min' => '1.10', 'Load 15 min' => '0.90', 'Cores' => '4']],
            'memory' => ['Memory', [], ['Memory' => '75 % (ok, Healthy)', 'Used' => '5.6 GB', 'Available' => '1.9 GB', 'Total' => '7.5 GB']],
            'disk' => ['Disk', [], ['Disk' => '75 % (ok, Healthy)', 'Used' => '70 GB', 'Free' => '23 GB', 'Total' => '93 GB']],
            'system' => ['System information', [], [
                'Hostname' => 'web-1',
                'OS' => 'Debian GNU/Linux 12 (bookworm)',
                'Server time' => '2025-10-09 10:53',
                'Time zone' => 'Europe/Paris',
                'Uptime' => '1 d',
            ]],
        ], self::plain(self::cards($sections)));
        self::assertSame(['cpu / CPU' => 'The load over 1 minute, against the CPU cores'], array_filter(self::cardHints($sections)));
        self::assertSame([false, false, false, true], array_map(static fn($card): bool => $card->aside, self::detailCards($sections)));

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

        self::assertSame('130 % (info)', $cards['cpu'][2]['CPU'], 'the load of the host node is only an information');
        self::assertSame('Load is measured on the host node', self::cardHints($sections)['cpu / CPU']);
        self::assertSame('3 d 4 h', $cards['system'][2]['Uptime']);
        self::assertSame('2 GB', $cards['memory'][2]['Memory limit'], 'a limit stands with what it limits');
        self::assertSame('1.5 CPUs', $cards['cpu'][2]['CPU quota']);
        self::assertSame(['Hostname', 'OS', 'Server time', 'Time zone', 'Uptime'], array_keys($cards['system'][2]));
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
            'CPU' => '130 % (warn, Warning)',
            'Memory' => '87.5 % (warn, Warning)',
            'Disk' => '97 % (bad, Critical)',
        ], array_intersect_key($cards['cpu'][2] + $cards['memory'][2] + $cards['disk'][2], ['CPU' => 0, 'Memory' => 0, 'Disk' => 0]));
        self::assertSame(['Used' => '6.5 GB', 'Available' => '954 MB', 'Total' => '7.5 GB'], array_diff_key($cards['memory'][2], ['Memory' => 0]));

        $ignored = new ServerDetail(new StackChecks(['system.disk'], false, new MockClock('@' . Snapshots::NOW)));

        self::assertSame(
            '75 % (info)',
            self::plain(self::cards($ignored->sections(self::instance(Snapshots::of(Component::System, ['system' => Snapshots::system()])), [], Snapshots::NOW)))['disk'][2]['Disk'],
            'an ignored check judges nothing',
        );
    }

    public function testAGaugeNeverShowsAThresholdItDidNotReach(): void
    {
        foreach ([154 => '84.6 % (ok, Healthy', 54 => '94.6 % (warn, Warning'] as $available => $shown) {
            $system = Snapshots::system();
            $system['ram'] = ['total' => 1_000, 'available' => $available];
            $snapshot = Snapshots::of(Component::System, ['system' => $system]);

            self::assertStringStartsWith($shown, self::plain(self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)))['memory'][2]['Memory']);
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

        self::assertSame(['cpu', 'memory', 'disk', 'system'], array_keys(self::cards($sections)));
        self::assertSame([], array_filter(array_map(static fn($card): ?object => $card->age, self::detailCards($sections))));
    }

    public function testAFailedRenewalOfTheMainValueLeavesItsReasonToItsCheck(): void
    {
        $snapshot = new ComponentSnapshot(Component::System, [
            'system' => new CollectorResult('system', Snapshots::system(), ResultState::Stale, 'open_basedir forbids /proc', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 480),
        ]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['cpu', 'memory', 'disk', 'system'], array_keys(self::cards($sections)));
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
            'cpu' => ['CPU', [], ['CPU' => '— (info)', 'Load 1 min' => '—', 'Load 5 min' => '—', 'Load 15 min' => '—', 'Cores' => '—']],
            'memory' => ['Memory', [], ['Memory' => '— (info)', 'Used' => '—', 'Available' => '—', 'Total' => '—']],
            'disk' => ['Disk', [], ['Disk' => '— (info)', 'Used' => '—', 'Free' => '—', 'Total' => '—']],
            'system' => ['System information', [], [
                'Hostname' => '—',
                'OS' => '—',
                'Server time' => '—',
                'Time zone' => '—',
                'Uptime' => '—',
            ]],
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
