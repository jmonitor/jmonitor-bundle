<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ApacheDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;

final class ApacheDetailTest extends TestCase
{
    use DescribesSections;

    public function testApacheShowsItsWorkersTrafficServerAndScoreboard(): void
    {
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache(), 'eol.apache-http-server' => WebServerPayloads::cycles()]);

        $blocks = (new ApacheDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([
            ['box', 'Workers', ['Busy workers' => self::nb('3 / 50'), 'Used slots' => self::nb('3 / 400')]],
            ['box', 'Traffic', [
                'Requests' => '—',
                'Bytes' => '—',
                'Bytes per request' => self::nb('25 KB'),
                'Time per request' => self::nb('40.0 ms'),
            ]],
            ['box', 'Server', ['MPM' => 'event', 'Uptime' => self::nb('12 d 1 h')]],
            ['box', 'Scoreboard', [
                'Waiting for connection' => '47',
                'Reading request' => '1',
                'Sending reply' => '1',
                'Keepalive' => '1',
                'Open slot' => '350',
            ]],
        ], self::describe($blocks));

        $hints = self::hints($blocks);
        self::assertSame(self::nb('6 %'), $hints['Workers / Busy workers']);
        self::assertSame(self::nb('0.7 %'), $hints['Workers / Used slots']);
        self::assertSame(['Workers / Busy workers' => 6.0, 'Workers / Used slots' => 0.75], self::shares($blocks));
        self::assertSame([], self::settings($blocks));
        self::assertSame('at the next refresh', $hints['Traffic / Requests']);
        self::assertSame('at the next refresh', $hints['Traffic / Bytes']);
        self::assertSame('since Apache started', $hints['Traffic / Bytes per request']);
        self::assertSame('since Apache started', $hints['Traffic / Time per request']);
    }

    public function testTheTrafficOverTheLastSamplesSaysItsSpan(): void
    {
        $delta = Snapshots::delta(WebServerPayloads::apache(51_880, 1_325_056_000, 2_077.6), WebServerPayloads::apache());
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache()], deltas: ['apache' => $delta]);

        $blocks = (new ApacheDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame([
            'Requests' => self::nb('2.0 req/s'),
            'Bytes' => self::nb('100 KB') . '/s',
            'Bytes per request' => self::nb('50 KB'),
            'Time per request' => self::nb('20.0 ms'),
        ], self::describe($blocks)[1][2]);

        foreach (['Requests', 'Bytes', 'Bytes per request', 'Time per request'] as $label) {
            self::assertSame('over the last ' . self::nb('60 s'), self::hints($blocks)['Traffic / ' . $label], $label);
        }
    }

    public function testAShareAndItsCheckShowTheSameFigure(): void
    {
        $apache = WebServerPayloads::apache();
        $apache['scoreboard'] = ['_' => 249, 'W' => 2_251];
        $apache['workers'] = ['busy' => 2_251, 'idle' => 0];
        $snapshot = Snapshots::of(Component::Apache, ['apache' => $apache]);
        $findings = self::findings($snapshot);

        $blocks = (new ApacheDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['Busy workers' => self::nb('2251 / 2251') . ' [Info]', 'Used slots' => self::nb('2251 / 2500') . ' [Warning]'], self::describe($blocks)[0][2]);
        self::assertSame([self::nb('100 %'), self::nb('90 %')], [self::hints($blocks)['Workers / Busy workers'], self::hints($blocks)['Workers / Used slots']]);
        self::assertSame('warn', $blocks[0]->tone(), 'an Info mark frames nothing: the warning of the slots does');
        self::assertSame(
            'Apache workers take ' . self::nb('90 %') . ' of the slots (2251 of 2500)',
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'apache.workers'))[0]->sentence,
        );
    }

    public function testTheVersionAndItsEndOfSupportAreLeftToTheHeadOfThePageAndToItsCheck(): void
    {
        $cycles = ['cycles' => ['2.4' => ['eol' => '2025-01-01', 'support' => '2025-01-01']]];
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache(), 'eol.apache-http-server' => $cycles]);
        $findings = self::findings($snapshot);
        $blocks = (new ApacheDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertContains('apache.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertSame(['MPM' => 'event', 'Uptime' => self::nb('12 d 1 h')], self::describe($blocks)[2][2]);
        self::assertStringNotContainsString('2.4.62', json_encode(self::describe($blocks), \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('End of life', json_encode(self::describe($blocks), \JSON_THROW_ON_ERROR));
    }

    public function testABoxSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $snapshot = Snapshots::of(Component::Apache, [], ['apache' => ResultState::Busy]);

        self::assertSame([['reading', 'More figures']], self::describe((new ApacheDetail())->sections(self::instance($snapshot), [], Snapshots::NOW)));
        self::assertSame([], (new ApacheDetail())->sections(self::instance($snapshot), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache()], ['apache' => ResultState::Stale]);

        $blocks = (new ApacheDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['Workers', 'Traffic', 'Server', 'Scoreboard'], self::titles($blocks));
        self::assertSame([], self::ages($blocks));
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            (new ApacheDetail())->sections(self::instance(Snapshots::of(Component::Apache, ['apache' => []])), [], Snapshots::NOW),
            (new ApacheDetail())->sections(self::instance(Snapshots::of(Component::Apache, ['apache' => [
                'server_version' => ['Apache'],
                'uptime' => 'long',
                'workers' => 'some',
                'scoreboard' => ['W' => 'one', '_' => -3],
                'total_accesses' => 0,
                'total_bytes' => 'lots',
            ], 'eol.apache-http-server' => ['cycles' => 'soon']])), [], Snapshots::NOW),
        ]);

        $nothing = [
            ['box', 'Workers', ['Busy workers' => '—', 'Used slots' => '—']],
            ['box', 'Traffic', ['Requests' => '—', 'Bytes' => '—', 'Bytes per request' => '—', 'Time per request' => '—']],
            ['box', 'Server', ['MPM' => '—', 'Uptime' => '—']],
        ];

        self::assertSame($nothing, self::describe($empty));
        self::assertSame($nothing, self::describe($odd), 'a scoreboard without a slot is no box');
        self::assertSame([[], []], [self::shares($empty), self::shares($odd)]);
        self::assertSame([null, null], [self::hints($empty)['Workers / Busy workers'], self::hints($empty)['Workers / Used slots']]);
    }
}
