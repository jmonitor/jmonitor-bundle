<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ApacheDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ApacheDetailTest extends TestCase
{
    use DescribesSections;

    private const ROWS = ['cards: version, mpm, uptime', 'cards: workers'];

    public function testApacheShowsItsVersionItsWorkersAsOneBarAndItsTraffic(): void
    {
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache(), 'eol.apache-http-server' => WebServerPayloads::cycles()]);

        $blocks = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);
        $cards = self::cards($blocks);

        self::assertSame(self::ROWS, self::titles($blocks));
        self::assertSame(['Version', ['Active support {ok}']], [$cards[DetailCard::VERSION][0], $cards[DetailCard::VERSION][1]]);
        self::assertSame(['Version' => '2.4.62', 'OpenSSL' => '3.0.15'], array_intersect_key($cards[DetailCard::VERSION][2], ['Version' => true, 'OpenSSL' => true]));
        self::assertSame('OpenSSL', array_key_last($cards[DetailCard::VERSION][2]), 'after the dates of the support');
        self::assertSame(['MPM', [], ['MPM' => 'event']], $cards['mpm']);
        self::assertSame(['Uptime', [], ['Uptime' => '12 d 1 h', 'Started' => '16 May, 19:23 UTC']], self::plain($cards['uptime']));
        self::assertSame(['Workers', [], [
            'Busy workers' => '3 [Available capacity]',
            'Slots' => 'Busy 3 | Idle 47 | Open slots 350 (ok)',
            'Reading request' => '1',
            'Sending reply' => '1',
            'Keepalive' => '1',
            'Requests per second' => '—',
            'Time per request' => self::nb('40.0 ms'),
            'Bytes per second' => '—',
            'Bytes per request' => self::nb('25 KB'),
            'Requests' => '52,000',
            'Traffic' => self::nb('1.2 GB'),
        ]], $cards['workers']);

        $hints = self::cardHints($blocks);
        self::assertSame('the multi-processing module', $hints['mpm / MPM']);
        self::assertSame(self::nb('0.7 %') . ' of the 400 slots of the scoreboard, which may hold more than MaxRequestWorkers', $hints['workers / Slots']);
        self::assertSame(
            [null, 'waiting for a connection', 'no process started: Apache starts more as the load grows, up to MaxRequestWorkers'],
            [$hints['workers / Slots / Busy'], $hints['workers / Slots / Idle'], $hints['workers / Slots / Open slots']],
        );
        self::assertSame(['at the next refresh', 'at the next refresh'], [$hints['workers / Requests per second'], $hints['workers / Bytes per second']]);
        self::assertSame(['since Apache started', 'since Apache started'], [$hints['workers / Bytes per request'], $hints['workers / Time per request']]);
    }

    public function testTheWorkersTakeTheWidthOfTheirCardBeforeTheTraffic(): void
    {
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache()]);
        $workers = self::detailCards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))[3];

        self::assertSame('workers', $workers->key);
        self::assertSame([3, 2, 2], array_map(static fn(DetailZone $zone): int => $zone->weight, $workers->zones));
        self::assertSame(
            [[BigValue::class, ShareBar::class, FigureList::class], [BigValue::class, BigValue::class], [FigureList::class, FigureList::class]],
            array_map(static fn(DetailZone $zone): array => array_map(static fn(object $part): string => $part::class, $zone->parts), $workers->zones),
        );
        self::assertSame([null, 'Since Apache started'], array_map(static fn(object $part): ?string => $part instanceof FigureList ? $part->title : null, $workers->zones[2]->parts));
    }

    public function testTheTrafficOverTheLastSamplesSaysItsSpan(): void
    {
        $delta = Snapshots::delta(WebServerPayloads::apache(51_880, 1_325_056_000, 2_077.6), WebServerPayloads::apache());
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache()], deltas: ['apache' => $delta]);

        $blocks = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame([
            'Requests per second' => self::nb('2.0 req/s'),
            'Time per request' => self::nb('20.0 ms'),
            'Bytes per second' => self::nb('100 KB') . '/s',
            'Bytes per request' => self::nb('50 KB'),
        ], array_intersect_key(self::cards($blocks)['workers'][2], ['Requests per second' => true, 'Time per request' => true, 'Bytes per second' => true, 'Bytes per request' => true]));

        foreach (['Requests per second', 'Bytes per second', 'Bytes per request', 'Time per request'] as $label) {
            self::assertSame('over the last ' . self::nb('60 s'), self::cardHints($blocks)['workers / ' . $label], $label);
        }
    }

    public function testTheBarAndItsCheckShowTheSameFigure(): void
    {
        $apache = WebServerPayloads::apache();
        $apache['scoreboard'] = ['_' => 249, 'W' => 2_251];
        $apache['workers'] = ['busy' => 2_251, 'idle' => 249];
        $snapshot = Snapshots::of(Component::Apache, ['apache' => $apache]);
        $findings = self::findings($snapshot);

        $blocks = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(
            ['Busy workers' => '2,251 [High load]', 'Slots' => 'Busy 2,251 | Idle 249 | Open slots 0 (warn)', 'Sending reply' => '2,251'],
            array_slice(self::cards($blocks)['workers'][2], 0, 3),
            'a part that counts none keeps its line',
        );
        self::assertSame(self::nb('90 %') . ' of the 2,500 slots of the scoreboard, which may hold more than MaxRequestWorkers', self::cardHints($blocks)['workers / Slots']);
        self::assertSame(
            'Apache workers take ' . self::nb('90 %') . ' of the slots (2,251 of 2,500)',
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'apache.workers'))[0]->sentence,
        );

        $apache['scoreboard'] = ['W' => 2_500];
        $apache['workers'] = ['busy' => 2_500, 'idle' => 0];
        $snapshot = Snapshots::of(Component::Apache, ['apache' => $apache]);

        self::assertSame(
            ['Busy workers' => '2,500 [Every slot taken]', 'Slots' => 'Busy 2,500 | Idle 0 | Open slots 0 (bad)'],
            array_slice(self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))['workers'][2], 0, 2),
        );
    }

    public function testEveryStartedWorkerBusyIsSaidBesideTheirCountWhileSlotsStayOpen(): void
    {
        $apache = ['workers' => ['busy' => 150, 'idle' => 0], 'scoreboard' => ['W' => 120, 'K' => 30, '.' => 250]] + WebServerPayloads::apache();
        $snapshot = Snapshots::of(Component::Apache, ['apache' => $apache]);
        $findings = self::findings($snapshot);

        self::assertContains('apache.idle_workers', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertSame(
            ['Busy workers' => '150 [No idle worker]', 'Slots' => 'Busy 150 | Idle 0 | Open slots 250 (info)', 'Sending reply' => '120', 'Keepalive' => '30'],
            array_slice(self::cards(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW))['workers'][2], 0, 4),
            'the slots are far from full, and nothing says that capacity is available',
        );

        $ignoring = new ApacheDetail(new StackChecks(['apache.idle_workers'], false, new MockClock('@' . Snapshots::NOW)));

        self::assertSame(
            ['Busy workers' => '150', 'Slots' => 'Busy 150 | Idle 0 | Open slots 250 (info)'],
            array_slice(self::cards($ignoring->sections(self::instance($snapshot), [], Snapshots::NOW))['workers'][2], 0, 2),
            'an ignored check says nothing, and nothing is said in its place',
        );
    }

    public function testTheCardAndItsCheckCountTheSameWorkers(): void
    {
        $apache = ['workers' => ['busy' => 4, 'idle' => 0], 'scoreboard' => ['W' => 4, 'S' => 2, 'I' => 2, '.' => 392]] + WebServerPayloads::apache();
        $snapshot = Snapshots::of(Component::Apache, ['apache' => $apache]);
        $findings = self::findings($snapshot);

        self::assertSame(
            ['Busy workers' => '8 [No idle worker]', 'Slots' => 'Busy 8 | Idle 0 | Open slots 392 (info)'],
            array_slice(self::cards(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW))['workers'][2], 0, 2),
        );
        self::assertSame(
            'Apache has no idle worker, 8 are busy',
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'apache.idle_workers'))[0]->sentence,
            'the workers that start or stop included, as on the bar',
        );

        $apache['scoreboard']['_'] = 12;
        $snapshot = Snapshots::of(Component::Apache, ['apache' => $apache]);
        $findings = self::findings($snapshot);

        self::assertNotContains('apache.idle_workers', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertSame(
            ['Busy workers' => '8 [Available capacity]', 'Slots' => 'Busy 8 | Idle 12 | Open slots 392 (ok)'],
            array_slice(self::cards(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW))['workers'][2], 0, 2),
            'no word says that no worker is idle above a bar that shows some',
        );
    }

    public function testSlotsLeftOutOfTheChecksAreNotSaidToBeFine(): void
    {
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache()]);
        $detail = new ApacheDetail(new StackChecks(['apache.workers'], false, new MockClock('@' . Snapshots::NOW)));

        self::assertSame(
            ['Busy workers' => '3', 'Slots' => 'Busy 3 | Idle 47 | Open slots 350 (info)'],
            array_slice(self::cards($detail->sections(self::instance($snapshot), [], Snapshots::NOW))['workers'][2], 0, 2),
        );
    }

    public function testTheStartIsCountedFromTheMomentTheUptimeWasRead(): void
    {
        $read = Snapshots::NOW - 3_600;
        $snapshot = new ComponentSnapshot(Component::Apache, [
            'apache' => new CollectorResult('apache', ['uptime' => 86_400 * 400] + WebServerPayloads::apache(), ResultState::Stale, collectedAt: $read, expiresAt: Snapshots::NOW + 60),
        ]);

        self::assertSame('23 Apr 2025, 19:26 UTC', self::plain(self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))['uptime'][2]['Started']), 'with its year when it is another one');
    }

    public function testAVersionPastItsEndOfLifeSaysItOnItsCard(): void
    {
        $cycles = ['cycles' => ['2.4' => ['eol' => '2025-01-01', 'support' => '2025-01-01']]];
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache(), 'eol.apache-http-server' => $cycles]);
        $findings = self::findings($snapshot);

        $blocks = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertContains('apache.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertSame(['Version', ['End of life {bad}'], ['Version' => '2.4.62', 'Active support' => 'ended 1 Jan 2025', 'Security fixes' => 'ended 1 Jan 2025', 'OpenSSL' => '3.0.15']], self::plain(self::cards($blocks)[DetailCard::VERSION]));
    }

    public function testADetailSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $snapshot = Snapshots::of(Component::Apache, [], ['apache' => ResultState::Busy]);

        self::assertSame([['reading', 'More figures']], self::describe(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));
        self::assertSame([], self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache()], ['apache' => ResultState::Stale]);

        $blocks = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(self::ROWS, self::titles($blocks));
        self::assertSame([], self::ages($blocks));
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            self::detail()->sections(self::instance(Snapshots::of(Component::Apache, ['apache' => []])), [], Snapshots::NOW),
            self::detail()->sections(self::instance(Snapshots::of(Component::Apache, ['apache' => [
                'server_version' => ['Apache'],
                'uptime' => 'long',
                'workers' => 'some',
                'scoreboard' => ['W' => 'one', '_' => -3],
                'total_accesses' => 0,
                'total_bytes' => 'lots',
            ], 'eol.apache-http-server' => ['cycles' => 'soon']])), [], Snapshots::NOW),
        ]);

        $nothing = [
            DetailCard::VERSION => ['Version', [], ['Version' => '—']],
            'mpm' => ['MPM', [], ['MPM' => '—']],
            'uptime' => ['Uptime', [], ['Uptime' => '—']],
            'workers' => ['Workers', [], ['Busy workers' => '—', 'Requests per second' => '—', 'Time per request' => '—', 'Bytes per second' => '—', 'Bytes per request' => '—', 'Requests' => '—', 'Traffic' => '—']],
        ];

        self::assertSame($nothing, self::cards($empty));
        self::assertSame(['Requests' => '0'] + $nothing['workers'][2], ['Requests' => self::cards($odd)['workers'][2]['Requests']] + $nothing['workers'][2], 'a scoreboard without a slot draws no bar');
        self::assertSame(array_diff_key($nothing, ['workers' => true]), array_diff_key(self::cards($odd), ['workers' => true]));
        self::assertSame(self::ROWS, self::titles($empty));
        self::assertSame([null, null], [self::cardHints($empty)['mpm / MPM'], self::cardHints($empty)['workers / Slots'] ?? null]);
    }

    private static function detail(): ApacheDetail
    {
        return new ApacheDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }
}
