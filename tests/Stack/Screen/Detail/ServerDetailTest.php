<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ServerDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;

final class ServerDetailTest extends TestCase
{
    use DescribesSections;

    public function testTheServerShowsItsUsageItsLoadAndItsSystem(): void
    {
        $snapshot = Snapshots::of(Component::System, ['system' => Snapshots::system()]);

        $blocks = (new ServerDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([
            ['box', 'Usage', ['Load' => self::nb('62 %'), 'Memory' => self::nb('75 %'), 'Disk' => self::nb('75 %')]],
            ['box', 'Load', [self::nb('1 min') => '2.48', self::nb('5 min') => '1.10', self::nb('15 min') => '0.90', 'CPU cores' => '4']],
            ['box', 'System', ['Uptime' => self::nb('1 d'), 'Hostname' => 'web-1']],
        ], self::describe($blocks), 'the OS is the version the head of the page says');
        self::assertSame(['Usage / Load' => 62.0, 'Usage / Memory' => 75.0, 'Usage / Disk' => 75.0], self::shares($blocks), 'only the shares of a limit draw a bar');
        self::assertSame([], self::settings($blocks));
        self::assertSame([], self::ages($blocks));
        self::assertSame([
            'Usage / Load' => null,
            'Usage / Memory' => '5.6 GB of 7.5 GB',
            'Usage / Disk' => '70 GB of 93 GB',
            'Load / 1 min' => null,
            'Load / 5 min' => null,
            'Load / 15 min' => null,
            'Load / CPU cores' => null,
            'System / Uptime' => null,
            'System / Hostname' => null,
        ], array_combine(
            array_map(static fn(string $label): string => str_replace(self::NBSP, ' ', $label), array_keys(self::hints($blocks))),
            array_map(static fn(?string $hint): ?string => $hint === null ? null : str_replace(self::NBSP, ' ', $hint), self::hints($blocks)),
        ));
    }

    public function testInAContainerTheCgroupLimitsAreShownAndTheLoadIsExplained(): void
    {
        $system = Snapshots::system();
        $system['cgroup'] = ['memory_limit' => 2_147_483_648, 'cpu_quota' => 1.5];
        $system['os']['uptime'] = 3 * 86_400 + 4 * 3_600 + 120;
        $snapshot = Snapshots::of(Component::System, ['system' => $system]);

        $blocks = (new ServerDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['box', 'Load', [self::nb('1 min') => '2.48', self::nb('5 min') => '1.10', self::nb('15 min') => '0.90', 'CPU cores' => '4', 'CPU quota' => self::nb('1.5 CPUs')]], self::describe($blocks)[1]);
        self::assertSame(['box', 'System', ['Uptime' => self::nb('3 d 4 h'), 'Hostname' => 'web-1', 'Memory limit' => self::nb('2 GB')]], self::describe($blocks)[2]);
        self::assertSame('Load is measured on the host node', self::hints($blocks)['Usage / Load']);
    }

    public function testARaisedCheckMarksItsFigure(): void
    {
        $system = Snapshots::system();
        $system['disk']['free'] = 3_000_000_000;
        $system['ram']['available'] = 1_000_000_000;
        $system['cpu']['load'] = 130;
        $snapshot = Snapshots::of(Component::System, ['system' => $system]);

        $blocks = (new ServerDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(
            ['box', 'Usage', ['Load' => self::nb('130 %') . ' [Warning]', 'Memory' => self::nb('87.5 %') . ' [Warning]', 'Disk' => self::nb('97 %') . ' [Critical]']],
            self::describe($blocks)[0],
        );
        self::assertSame('bad', $blocks[0]->tone(), 'the worst mark frames the box: the critical disk, not the warnings before it');
        self::assertSame(130.0, self::shares($blocks)['Usage / Load'], 'the bar is bounded where it is drawn, not here');

        $blocks = (new ServerDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['box', 'Usage', ['Load' => self::nb('130 %'), 'Memory' => self::nb('87.5 %'), 'Disk' => self::nb('97 %')]], self::describe($blocks)[0]);
        self::assertNull($blocks[0]->tone());
    }

    public function testAFigureNeverShowsAThresholdItDidNotReach(): void
    {
        foreach ([154 => self::nb('84.6 %'), 54 => self::nb('94.6 %') . ' [Warning]'] as $available => $shown) {
            $system = Snapshots::system();
            $system['ram'] = ['total' => 1_000, 'available' => $available];
            $snapshot = Snapshots::of(Component::System, ['system' => $system]);

            self::assertSame($shown, self::describe((new ServerDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))[0][2]['Memory']);
        }
    }

    public function testABoxSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        foreach ([ResultState::Pending, ResultState::Busy] as $state) {
            $snapshot = Snapshots::of(Component::System, [], ['system' => $state]);

            self::assertSame([['reading', 'More figures']], self::describe((new ServerDetail())->sections(self::instance($snapshot), [], Snapshots::NOW)));
            self::assertSame([], (new ServerDetail())->sections(self::instance($snapshot), [], Snapshots::NOW, false));
        }

        $blocks = (new ServerDetail())->sections(self::instance(new ComponentSnapshot(Component::System, [])), [], Snapshots::NOW);

        self::assertSame([['reading', 'More figures']], self::describe($blocks));
        self::assertInstanceOf(FigureBox::class, $blocks[0]);
        self::assertTrue($blocks[0]->reading);
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = new ComponentSnapshot(Component::System, [
            'system' => new CollectorResult('system', Snapshots::system(), ResultState::Stale, collectedAt: Snapshots::NOW - 185, expiresAt: Snapshots::NOW - 125),
        ]);

        $blocks = (new ServerDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['Usage', 'Load', 'System'], self::titles($blocks));
        self::assertSame([], self::ages($blocks));
    }

    public function testAFailedRenewalOfTheMainValueLeavesItsReasonToItsCheck(): void
    {
        $snapshot = new ComponentSnapshot(Component::System, [
            'system' => new CollectorResult('system', Snapshots::system(), ResultState::Stale, 'open_basedir forbids /proc', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 480),
        ]);

        $blocks = (new ServerDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['Usage', 'Load', 'System'], self::titles($blocks));
        self::assertSame([], self::ages($blocks));
        self::assertSame(
            [['system.failed', 'Server could not be read again', 'open_basedir forbids /proc']],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->headline, $finding->cause], self::findings($snapshot)),
        );
    }

    public function testAFailedServerLeavesItsReasonToItsCheck(): void
    {
        $failed = Snapshots::of(Component::System, [], ['system' => ResultState::Failed]);

        self::assertSame([], (new ServerDetail())->sections(self::instance($failed), [], Snapshots::NOW));
        self::assertSame([], (new ServerDetail())->sections(new InstanceState(null, null, 'Not on Linux', null), [], Snapshots::NOW));
        self::assertSame([], (new ServerDetail())->sections(self::instance(new ComponentSnapshot(Component::System, [], 'Not on Linux')), [], Snapshots::NOW));
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            (new ServerDetail())->sections(self::instance(Snapshots::of(Component::System, ['system' => []])), [], Snapshots::NOW),
            (new ServerDetail())->sections(self::instance(Snapshots::of(Component::System, ['system' => [
                'cpu' => 'busy',
                'ram' => ['total' => 'lots', 'available' => []],
                'disk' => null,
                'os' => ['pretty_name' => ['Linux'], 'uptime' => -5],
                'hostname' => 42,
                'cgroup' => 'none',
            ]])), [], Snapshots::NOW),
        ]);

        self::assertSame([
            ['box', 'Usage', ['Load' => '—', 'Memory' => '—', 'Disk' => '—']],
            ['box', 'Load', [self::nb('1 min') => '—', self::nb('5 min') => '—', self::nb('15 min') => '—', 'CPU cores' => '—']],
            ['box', 'System', ['Uptime' => '—', 'Hostname' => '—']],
        ], self::describe($empty));
        self::assertSame([], self::shares($empty), 'a share that is not known draws no bar');
        self::assertSame(['Usage', 'Load', 'System'], self::titles($odd));
        self::assertSame('42', self::describe($odd)[2][2]['Hostname']);
        self::assertSame('—', self::describe($odd)[2][2]['Uptime']);
    }
}
