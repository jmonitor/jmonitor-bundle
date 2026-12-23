<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\FrankenPhpDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\Sections;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class FrankenPhpDetailTest extends TestCase
{
    use DescribesSections;

    private const VERSION = ['version' => '1.13.0', 'caddy' => '2.11.7'];
    private const INDEX = 'workers-6a1f693c';
    private const API = 'workers-ad05d80f';

    public function testWorkerModeShowsItsThreadsThenOneCardPerScript(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker(), 'frankenphp.version' => self::VERSION]);

        $blocks = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['cards: version, mode, threads, information', 'cards: ' . self::INDEX, 'cards: ' . self::API], self::titles($blocks));
        self::assertSame([
            DetailCard::VERSION => ['Version', [], ['Version' => '1.13.0', 'Caddy' => '2.11.7']],
            'mode' => ['Execution mode', [], ['Mode' => 'Worker']],
            'threads' => ['Threads', [], [
                'Total threads' => '16',
                'Threads' => 'Workers 12 | Busy 1 | Idle 3 (info)',
                'Queue' => '0 {ok}',
            ]],
            'information' => ['FrankenPHP information', [], [
                'Uptime' => self::nb('1 d 3 h'),
                'Started' => Sections::moment(Snapshots::NOW - 99_960, Snapshots::NOW),
                'Memory' => self::nb('181 MB'),
            ]],
            self::INDEX => ['Workers · index.php', [], [
                'Busy workers' => self::nb('25 %') . ' (ok, Available capacity, ' . self::nb('2 / 8') . ')',
                'Queue' => '0 {ok}',
                'Ready' => self::nb('8 / 8'),
                'Requests per second' => '—',
                'Time per request' => self::nb('12.6 ms'),
                'Recent crashes' => '—',
                'Crashes' => '1 [Info]',
                'Restarts' => '3',
            ]],
            self::API => ['Workers · api', [], [
                'Busy workers' => self::nb('100 %') . ' (warn, Requests waiting, ' . self::nb('4 / 4') . ')',
                'Queue' => '2 [Warning]',
                'Ready' => self::nb('4 / 4'),
                'Requests per second' => '—',
                'Time per request' => self::nb('20.0 ms'),
                'Recent crashes' => '—',
                'Crashes' => '0 {ok}',
                'Restarts' => '0',
            ]],
        ], self::cards($blocks));

        $hints = self::cardHints($blocks);
        self::assertSame('the web server FrankenPHP is built on', $hints['version / Caddy']);
        self::assertSame('running the workers: a worker holds its thread, busy or not', $hints['threads / Threads / Workers']);
        self::assertSame('the resident memory of the FrankenPHP process, PHP included', $hints['information / Memory']);
        self::assertSame('at the next refresh', $hints[self::INDEX . ' / Requests per second']);
        self::assertSame('since FrankenPHP started', $hints[self::INDEX . ' / Time per request']);
        self::assertSame('at the next refresh', $hints[self::INDEX . ' / Recent crashes']);

        $cards = self::byKey($blocks);
        self::assertSame([true, false, false, false], [$cards['information']->aside, $cards['threads']->aside, $cards['mode']->aside, $cards[self::INDEX]->aside], 'only what the process says of itself goes beside the checks');
        self::assertSame(['/app/public/index.php', null], [$cards[self::INDEX]->hint, $cards[self::API]->hint], 'a title that shortens a path keeps the whole of it');
        self::assertSame([[3, 2, 2], [3, 2, 2]], array_map(static fn(DetailCard $card): array => array_map(static fn(DetailZone $zone): int => $zone->weight, $card->zones), [$cards[self::INDEX], $cards[self::API]]));
    }

    public function testTwoScriptsOfTheSameFileAreNamedByTheirPath(): void
    {
        $payload = WebServerPayloads::frankenphpWorker();
        $payload['workers'][1]['name'] = '/app/api/index.php';
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => $payload]);

        $cards = self::byKey(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW));

        self::assertSame(
            ['Workers · /app/public/index.php', null, 'Workers · /app/api/index.php', null],
            [$cards[self::INDEX]->title, $cards[self::INDEX]->hint, $cards[self::key('/app/api/index.php')]->title, $cards[self::key('/app/api/index.php')]->hint],
        );
    }

    public function testTheRequestsOfAScriptAreARate(): void
    {
        $previous = WebServerPayloads::frankenphpWorker();
        $previous['workers'][0]['worker_request_count'] = 9_400;
        $previous['workers'][0]['worker_request_time'] = 119.5;
        $delta = Snapshots::delta($previous, WebServerPayloads::frankenphpWorker());
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()], deltas: ['frankenphp' => $delta]);

        $blocks = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame([self::nb('10.0 req/s'), self::nb('10.0 ms')], [self::cards($blocks)[self::INDEX][2]['Requests per second'], self::cards($blocks)[self::INDEX][2]['Time per request']]);
        self::assertSame(['over the last ' . self::nb('60 s'), 'over the last ' . self::nb('60 s')], [self::cardHints($blocks)[self::INDEX . ' / Requests per second'], self::cardHints($blocks)[self::INDEX . ' / Time per request']]);
        self::assertSame(self::nb('0.00 req/s'), self::cards($blocks)[self::API][2]['Requests per second'], 'each script has its own');
    }

    public function testARaisedCheckMarksTheQueueAndItsLevel(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['queue_depth' => 2, 'busy_threads' => 16] + WebServerPayloads::frankenphpClassic()]);
        $threads = self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))['threads'][2];

        self::assertSame(['2 [Warning]', self::nb('100 %') . ' (warn, Requests waiting, ' . self::nb('16 / 16') . ')'], [$threads['Queue'], $threads['Busy threads']]);

        $worker = Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['queue_depth' => 2] + WebServerPayloads::frankenphpWorker()]);
        $threads = self::cards(self::detail()->sections(self::instance($worker), self::findings($worker), Snapshots::NOW))['threads'][2];

        self::assertSame(['2 [Warning]', 'Workers 12 | Busy 1 | Idle 3 (warn)'], [$threads['Queue'], $threads['Threads']]);
    }

    public function testWorkersTakingEveryThreadLeaveNoneToShare(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['total_threads' => 12, 'busy_threads' => 12] + WebServerPayloads::frankenphpWorker()]);
        $threads = self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW, false))['threads'][2];

        self::assertSame(['12', 'Workers 12 | Busy 0 | Idle 0 (info)'], [$threads['Total threads'], $threads['Threads']]);
    }

    public function testALevelWithNothingIdleAndNoQueueIsNotAProblem(): void
    {
        $payload = WebServerPayloads::frankenphpWorker();
        $payload['workers'][1]['worker_queue_depth'] = 0;
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => $payload]);
        $cards = self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW));

        self::assertSame(self::nb('100 %') . ' (info, No idle worker, ' . self::nb('4 / 4') . ')', $cards[self::API][2]['Busy workers']);

        $classic = Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['busy_threads' => 16] + WebServerPayloads::frankenphpClassic()]);

        self::assertSame(self::nb('100 %') . ' (info, No idle thread, ' . self::nb('16 / 16') . ')', self::cards(self::detail()->sections(self::instance($classic), self::findings($classic), Snapshots::NOW))['threads'][2]['Busy threads']);
    }

    public function testAQueueOfOneScriptLeavesTheOtherAlone(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()]);
        $cards = self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW));

        self::assertSame(['0 {ok}', '2 [Warning]'], [$cards[self::INDEX][2]['Queue'], $cards[self::API][2]['Queue']]);
        self::assertStringContainsString('ok, Available capacity', $cards[self::INDEX][2]['Busy workers']);
    }

    public function testRequestsThatWaitAreNotDrawnAsBusyWorkers(): void
    {
        $payload = WebServerPayloads::frankenphpWorker();
        $payload['workers'][1]['busy_workers'] = 17;
        $payload['workers'][1]['worker_queue_depth'] = 13;
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => $payload]);

        self::assertSame(
            self::nb('100 %') . ' (warn, Requests waiting, ' . self::nb('4 / 4') . ')',
            self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))[self::API][2]['Busy workers'],
        );
    }

    public function testCountsLeftOutOfTheChecksAreNotSaidToBeFine(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()]);
        $detail = new FrankenPhpDetail(new StackChecks(['frankenphp.queue', 'frankenphp.worker_queue', 'frankenphp.worker_crashes'], false, new MockClock('@' . Snapshots::NOW)));
        $cards = self::cards($detail->sections(self::instance($snapshot), [], Snapshots::NOW));

        self::assertSame(['0', '0', '2', '1', '0'], [$cards['threads'][2]['Queue'], $cards[self::INDEX][2]['Queue'], $cards[self::API][2]['Queue'], $cards[self::INDEX][2]['Crashes'], $cards[self::API][2]['Crashes']]);
        self::assertSame(
            [self::nb('25 %') . ' (info, ' . self::nb('2 / 8') . ')', self::nb('100 %') . ' (info, No idle worker, ' . self::nb('4 / 4') . ')'],
            [$cards[self::INDEX][2]['Busy workers'], $cards[self::API][2]['Busy workers']],
        );
    }

    public function testClassicModeGaugesItsThreadsAndReadsItsRequestsFromCaddy(): void
    {
        $previous = ['requests' => 11_400, 'request_seconds' => 174.0, 'timed_requests' => 11_400] + WebServerPayloads::frankenphpClassic();
        $snapshot = Snapshots::of(
            Component::FrankenPhp,
            ['frankenphp' => WebServerPayloads::frankenphpClassic(), 'frankenphp.version' => self::VERSION],
            deltas: ['frankenphp' => Snapshots::delta($previous, WebServerPayloads::frankenphpClassic())],
        );

        $blocks = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['cards: version, mode, information', 'cards: threads'], self::titles($blocks));
        self::assertSame(['Mode' => 'Classic'], self::cards($blocks)['mode'][2]);
        self::assertSame([
            'Busy threads' => self::nb('18.7 %') . ' (ok, Available capacity, ' . self::nb('3 / 16') . ')',
            'Queue' => '0 {ok}',
            'Requests per second' => self::nb('10.0 req/s'),
            'Time per request' => self::nb('10.0 ms'),
            'Requests' => '12,000',
        ], self::cards($blocks)['threads'][2]);
        self::assertSame('over the last ' . self::nb('60 s'), self::cardHints($blocks)['threads / Time per request']);
        self::assertSame([3, 2, 2], array_map(static fn(DetailZone $zone): int => $zone->weight, self::byKey($blocks)['threads']->zones));

        $first = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic()]);
        $threads = self::cards(self::detail()->sections(self::instance($first), [], Snapshots::NOW))['threads'][2];

        self::assertSame(['—', self::nb('15.0 ms')], [$threads['Requests per second'], $threads['Time per request']]);
    }

    public function testAnExportThatSaysNothingOfTheProcessHasNoInformationCard(): void
    {
        $silent = ['started_at' => null, 'memory' => null];
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => $silent + WebServerPayloads::frankenphpWorker(), 'frankenphp.version' => self::VERSION]);

        self::assertSame(['cards: version, mode, threads', 'cards: ' . self::INDEX, 'cards: ' . self::API], self::titles(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));

        $ahead = Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['started_at' => Snapshots::NOW + 30] + WebServerPayloads::frankenphpClassic()]);

        self::assertSame(
            ['Uptime' => '—', 'Memory' => self::nb('181 MB')],
            self::cards(self::detail()->sections(self::instance($ahead), [], Snapshots::NOW, false))['information'][2],
            'a start later than the read gives no uptime',
        );
    }

    public function testAVersionThatCouldNotBeReadLeavesItsReasonToItsCheck(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic()], ['frankenphp.version' => ResultState::Failed]);
        $findings = self::findings($snapshot);

        $blocks = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['cards: mode, information', 'cards: threads'], self::titles($blocks), 'a version that could not be read has no card');
        self::assertSame(['frankenphp.version.failed'], array_map(static fn(Finding $finding): string => $finding->id, $findings), 'its check tells the failure');
    }

    public function testADetailSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, [], ['frankenphp' => ResultState::Pending, 'frankenphp.version' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures']], self::describe(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));
        self::assertSame([], self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker(), 'frankenphp.version' => self::VERSION], ['frankenphp' => ResultState::Stale]);

        $blocks = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['cards: version, mode, threads, information', 'cards: ' . self::INDEX, 'cards: ' . self::API], self::titles($blocks));
        self::assertSame([], self::ages($blocks));
        self::assertSame(self::nb('1 d 3 h'), self::cards(self::detail()->sections(self::instance(Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()])), [], Snapshots::NOW, false))['information'][2]['Uptime']);
        self::assertSame(self::nb('1 d 2 h'), self::cards($blocks)['information'][2]['Uptime'], 'read ' . Snapshots::STALE_AGE . ' seconds earlier: the uptime is the one of the read, not of the display');
    }

    public function testAStatusPageThatCouldNotBeReadLeavesItsReasonToItsCheck(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp.version' => self::VERSION], ['frankenphp' => ResultState::Failed]);

        self::assertSame(['cards: version'], self::titles(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)), 'the version read apart keeps its card');
    }

    public function testAVersionNeverReadSaysReadingOnceAfterTheRows(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic()], ['frankenphp.version' => ResultState::Pending]);

        self::assertSame(['cards: mode, information', 'cards: threads', 'reading'], self::titles(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));
        self::assertSame(['cards: mode, information', 'cards: threads'], self::titles(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW, false)));
    }

    public function testAnOutdatedVersionSaysItsAgeOnItsCard(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic(), 'frankenphp.version' => self::VERSION], ['frankenphp.version' => ResultState::Stale]);

        self::assertSame(['version'], array_keys(self::ages(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))));
    }

    public function testAVersionReadWithoutCaddyShowsTheVersionAlone(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic(), 'frankenphp.version' => ['version' => '1.13.0']]);

        self::assertSame(['Version' => '1.13.0'], self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))['version'][2]);
    }

    public function testRecentCrashesCarryTheWarningAndTheTotalItsInfo(): void
    {
        $previous = WebServerPayloads::frankenphpWorker();
        $previous['workers'][0]['worker_crashes'] = 0;
        $delta = Snapshots::delta($previous, WebServerPayloads::frankenphpWorker());
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()], deltas: ['frankenphp' => $delta]);

        $blocks = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);
        $cards = self::cards($blocks);

        self::assertSame(['1 [Warning]', '1'], [$cards[self::INDEX][2]['Recent crashes'], $cards[self::INDEX][2]['Crashes']]);
        self::assertSame(['0 {ok}', '0 {ok}'], [$cards[self::API][2]['Recent crashes'], $cards[self::API][2]['Crashes']], 'the script that did not crash is not marked');
        self::assertSame('over the last ' . self::nb('60 s'), self::cardHints($blocks)[self::INDEX . ' / Recent crashes']);

        $steady = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()], deltas: ['frankenphp' => Snapshots::delta(WebServerPayloads::frankenphpWorker(), WebServerPayloads::frankenphpWorker())]);
        $cards = self::cards(self::detail()->sections(self::instance($steady), self::findings($steady), Snapshots::NOW));

        self::assertSame(['0 {ok}', '1 [Info]'], [$cards[self::INDEX][2]['Recent crashes'], $cards[self::INDEX][2]['Crashes']]);
        self::assertSame(['0 {ok}', '0 {ok}'], [$cards[self::API][2]['Recent crashes'], $cards[self::API][2]['Crashes']]);
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            self::detail()->sections(self::instance(Snapshots::of(Component::FrankenPhp, ['frankenphp' => [], 'frankenphp.version' => []])), [], Snapshots::NOW),
            self::detail()->sections(self::instance(Snapshots::of(Component::FrankenPhp, [
                'frankenphp' => ['mode' => 'worker', 'busy_threads' => 'many', 'total_threads' => [16], 'queue_depth' => null, 'started_at' => 'yesterday', 'memory' => [1], 'requests' => 'many', 'workers' => [
                    'nope',
                    ['name' => ['x'], 'busy_workers' => 'two', 'worker_request_time' => 'slow'],
                ]],
                'frankenphp.version' => ['version' => ['1.13.0'], 'caddy' => ['2.11.7']],
            ])), [], Snapshots::NOW),
        ]);

        self::assertSame(['cards: version, mode', 'cards: threads'], self::titles($empty));
        self::assertSame([
            DetailCard::VERSION => ['Version', [], ['Version' => '—']],
            'mode' => ['Execution mode', [], ['Mode' => '—']],
            'threads' => ['Threads', [], ['Busy threads' => '— (info)', 'Queue' => '—', 'Requests per second' => '—', 'Time per request' => '—', 'Requests' => '—']],
        ], self::cards($empty));
        self::assertSame([
            'threads' => ['Threads', [], ['Total threads' => '—', 'Queue' => '—']],
            self::key('') => ['Workers', [], [
                'Busy workers' => '— (info)',
                'Queue' => '—',
                'Ready' => '—',
                'Requests per second' => '—',
                'Time per request' => '—',
                'Recent crashes' => '—',
                'Crashes' => '—',
                'Restarts' => '—',
            ]],
        ], array_slice(self::cards($odd), 2));

        $idle = self::detail()->sections(self::instance(Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['workers' => []] + WebServerPayloads::frankenphpWorker(), 'frankenphp.version' => self::VERSION])), [], Snapshots::NOW);
        self::assertSame(['cards: version, mode, information', 'cards: threads'], self::titles($idle), 'a worker mode without a worker gauges its threads');
        self::assertSame(self::nb('81.2 %') . ' (ok, Available capacity, ' . self::nb('13 / 16') . ')', self::cards($idle)['threads'][2]['Busy threads']);
    }

    /**
     * @param list<mixed> $blocks
     *
     * @return array<string, DetailCard>
     */
    private static function byKey(array $blocks): array
    {
        $cards = [];

        foreach (self::detailCards($blocks) as $card) {
            $cards[$card->key] = $card;
        }

        return $cards;
    }

    public function testTheCardOfAScriptIsKeyedByItsName(): void
    {
        self::assertSame([self::INDEX, self::API], [self::key('/app/public/index.php'), self::key('api')]);
    }

    private static function key(string $worker): string
    {
        return 'workers-' . hash('crc32b', $worker);
    }

    private static function detail(): FrankenPhpDetail
    {
        return new FrankenPhpDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }
}
