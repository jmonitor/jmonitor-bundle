<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ApacheDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ApacheDetailTest extends TestCase
{
    use DescribesSections;

    private const ROWS = ['cards: version, server, workers', 'cards: traffic, scoreboard'];

    public function testApacheShowsItsVersionWorkersTrafficAndScoreboard(): void
    {
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache(), 'eol.apache-http-server' => WebServerPayloads::cycles()]);

        $blocks = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(self::ROWS, self::titles($blocks));
        self::assertSame([
            DetailCard::VERSION => ['Apache version', ['Active support {ok}'], ['Version' => '2.4.62']],
            'server' => ['Server', [], ['MPM' => 'event', 'Uptime' => self::nb('12 d 1 h')]],
            'workers' => ['Workers', [], [
                'Busy workers' => self::nb('6 %') . ' (info, ' . self::nb('3 / 50') . ')',
                'Used slots' => self::nb('0.7 %') . ' (ok, Available capacity, ' . self::nb('3 / 400') . ')',
            ]],
            'traffic' => ['Traffic', [], [
                'Requests per second' => '—',
                'Bytes per second' => '—',
                'Bytes per request' => self::nb('25 KB'),
                'Time per request' => self::nb('40.0 ms'),
            ]],
            'scoreboard' => ['Scoreboard', [], [
                'Waiting for connection' => '47',
                'Reading request' => '1',
                'Sending reply' => '1',
                'Keepalive' => '1',
                'Open slot' => '350',
            ]],
        ], self::cards($blocks));

        $hints = self::cardHints($blocks);
        self::assertSame('the multi-processing module', $hints['server / MPM']);
        self::assertSame('the slots of the scoreboard, which may hold more than MaxRequestWorkers', $hints['workers / Used slots']);
        self::assertSame(['at the next refresh', 'at the next refresh'], [$hints['traffic / Requests per second'], $hints['traffic / Bytes per second']]);
        self::assertSame(['since Apache started', 'since Apache started'], [$hints['traffic / Bytes per request'], $hints['traffic / Time per request']]);
    }

    public function testTheTrafficOverTheLastSamplesSaysItsSpan(): void
    {
        $delta = Snapshots::delta(WebServerPayloads::apache(51_880, 1_325_056_000, 2_077.6), WebServerPayloads::apache());
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache()], deltas: ['apache' => $delta]);

        $blocks = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame([
            'Requests per second' => self::nb('2.0 req/s'),
            'Bytes per second' => self::nb('100 KB') . '/s',
            'Bytes per request' => self::nb('50 KB'),
            'Time per request' => self::nb('20.0 ms'),
        ], self::cards($blocks)['traffic'][2]);

        foreach (['Requests per second', 'Bytes per second', 'Bytes per request', 'Time per request'] as $label) {
            self::assertSame('over the last ' . self::nb('60 s'), self::cardHints($blocks)['traffic / ' . $label], $label);
        }
    }

    public function testAGaugeAndItsCheckShowTheSameFigure(): void
    {
        $apache = WebServerPayloads::apache();
        $apache['scoreboard'] = ['_' => 249, 'W' => 2_251];
        $apache['workers'] = ['busy' => 2_251, 'idle' => 0];
        $snapshot = Snapshots::of(Component::Apache, ['apache' => $apache]);
        $findings = self::findings($snapshot);

        $blocks = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame([
            'Busy workers' => self::nb('100 %') . ' (info, ' . self::nb('2251 / 2251') . ')',
            'Used slots' => self::nb('90 %') . ' (warn, High load, ' . self::nb('2251 / 2500') . ')',
        ], self::cards($blocks)['workers'][2]);
        self::assertSame(
            'Apache workers take ' . self::nb('90 %') . ' of the slots (2251 of 2500)',
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'apache.workers'))[0]->sentence,
        );
    }

    public function testSlotsLeftOutOfTheChecksAreNotSaidToBeFine(): void
    {
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache()]);
        $detail = new ApacheDetail(new StackChecks(['apache.workers'], false, new MockClock('@' . Snapshots::NOW)));

        self::assertSame(self::nb('0.7 %') . ' (info, ' . self::nb('3 / 400') . ')', self::cards($detail->sections(self::instance($snapshot), [], Snapshots::NOW))['workers'][2]['Used slots']);
    }

    public function testAVersionPastItsEndOfLifeSaysItOnItsCard(): void
    {
        $cycles = ['cycles' => ['2.4' => ['eol' => '2025-01-01', 'support' => '2025-01-01']]];
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache(), 'eol.apache-http-server' => $cycles]);
        $findings = self::findings($snapshot);

        $blocks = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertContains('apache.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertSame(['Apache version', ['End of life {bad}'], ['Version' => '2.4.62']], self::cards($blocks)[DetailCard::VERSION]);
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
            DetailCard::VERSION => ['Apache version', [], ['Version' => '—']],
            'server' => ['Server', [], ['MPM' => '—', 'Uptime' => '—']],
            'workers' => ['Workers', [], ['Busy workers' => '— (info)', 'Used slots' => '— (info)']],
            'traffic' => ['Traffic', [], ['Requests per second' => '—', 'Bytes per second' => '—', 'Bytes per request' => '—', 'Time per request' => '—']],
        ];

        self::assertSame($nothing, self::cards($empty));
        self::assertSame($nothing, self::cards($odd), 'a scoreboard without a slot is no card');
        self::assertSame(['cards: version, server, workers', 'cards: traffic'], self::titles($empty));
    }

    private static function detail(): ApacheDetail
    {
        return new ApacheDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }
}
