<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\FrankenPhpDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class FrankenPhpDetailTest extends TestCase
{
    use DescribesSections;

    public function testFrankenPhpShowsItsThreadsItsWorkersAndTheirTable(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker(), 'frankenphp.version' => ['version' => '1.13.0']]);

        $blocks = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['cards: version, mode, threads, workers', 'Workers'], self::titles($blocks));
        self::assertSame([
            DetailCard::VERSION => ['FrankenPHP version', [], ['Version' => '1.13.0']],
            'mode' => ['Execution mode', [], ['Mode' => 'Worker']],
            'threads' => ['Threads', [], [
                'Busy request threads' => self::nb('25 %') . ' (info, ' . self::nb('1 / 4') . ')',
                'Total threads' => '16',
                'Worker threads' => '12',
                'Queue' => '0 {ok}',
            ]],
            'workers' => ['Workers', [], [
                'Requests per second' => '—',
                'Scripts' => '2',
                'Queue' => '2 [Warning]',
                'Ready workers' => self::nb('12 / 12'),
                'Recent crashes' => '—',
                'Crashes' => '1 [Info]',
                'Restarts' => '3',
            ]],
        ], self::cards($blocks));

        $hints = self::cardHints($blocks);
        self::assertSame('12 threads run the workers', $hints['threads / Busy request threads']);
        self::assertSame('at the next refresh', $hints['workers / Requests per second']);
        self::assertSame('at the next refresh', $hints['workers / Recent crashes']);

        self::assertSame(['table', 'Workers', [
            '/app/public/index.php | 2 | 8 | — | ' . self::nb('12.6 ms') . ' | 0 | 1 | 3',
            'api | 4 | 4 | — | ' . self::nb('20.0 ms') . ' | 2 | 0 | 0',
        ]], self::describe([$blocks[1]])[0]);

        $table = $blocks[1];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame([true, null], [$table->titled, $table->hint], 'its line of title');
        self::assertSame(
            ['worker' => 'Worker', 'busy' => 'Busy', 'ready' => 'Ready', 'requests' => 'Requests', 'time' => 'Avg time', 'queue' => 'Queue', 'crashes' => 'Crashes', 'restarts' => 'Restarts'],
            array_combine(array_map(static fn(Column $column): string => $column->id, $table->columns), array_map(static fn(Column $column): string => $column->label, $table->columns)),
        );
        self::assertSame([null], array_unique(array_map(static fn(Column $column): ?string => $column->sort, $table->columns)));
        self::assertSame([['data-jm-worker' => '/app/public/index.php'], ['data-jm-worker' => 'api']], array_map(static fn(Row $row): array => $row->attributes, $table->rows));
        self::assertSame('worker', $table->noun);
    }

    public function testTheRequestsOfTheWorkersAreARate(): void
    {
        $previous = WebServerPayloads::frankenphpWorker();
        $previous['workers'][0]['worker_request_count'] = 9_400;
        $previous['workers'][0]['worker_request_time'] = 119.5;
        $delta = Snapshots::delta($previous, WebServerPayloads::frankenphpWorker());
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()], deltas: ['frankenphp' => $delta]);

        $blocks = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(self::nb('10.0 req/s'), self::cards($blocks)['workers'][2]['Requests per second']);
        self::assertSame('over the last ' . self::nb('60 s'), self::cardHints($blocks)['workers / Requests per second']);
        self::assertSame('/app/public/index.php | 2 | 8 | ' . self::nb('10.0 req/s') . ' | ' . self::nb('10.0 ms') . ' | 0 | 1 | 3', self::describe([$blocks[1]])[0][2][0]);
    }

    public function testARaisedCheckMarksTheQueue(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['queue_depth' => 2] + WebServerPayloads::frankenphpClassic()]);

        self::assertSame('2 [Warning]', self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))['threads'][2]['Queue']);
    }

    public function testCountsLeftOutOfTheChecksAreNotSaidToBeFine(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()]);
        $detail = new FrankenPhpDetail(new StackChecks(['frankenphp.queue', 'frankenphp.worker_queue', 'frankenphp.worker_crashes'], false, new MockClock('@' . Snapshots::NOW)));
        $cards = self::cards($detail->sections(self::instance($snapshot), [], Snapshots::NOW));

        self::assertSame(['0', '2', '1'], [$cards['threads'][2]['Queue'], $cards['workers'][2]['Queue'], $cards['workers'][2]['Crashes']]);
    }

    public function testClassicModeHasNoWorkers(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic(), 'frankenphp.version' => ['version' => '1.13.0']]);

        $blocks = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['cards: version, mode, threads'], self::titles($blocks));
        self::assertSame(['Mode' => 'Classic'], self::cards($blocks)['mode'][2]);
        self::assertSame([
            'Busy threads' => self::nb('18.7 %') . ' (info, ' . self::nb('3 / 16') . ')',
            'Total threads' => '16',
            'Queue' => '0 {ok}',
        ], self::cards($blocks)['threads'][2]);
        self::assertNull(self::cardHints($blocks)['threads / Busy threads']);
    }

    public function testAVersionThatCouldNotBeReadLeavesItsReasonToItsCheck(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic()], ['frankenphp.version' => ResultState::Failed]);
        $findings = self::findings($snapshot);

        $blocks = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['cards: mode, threads'], self::titles($blocks), 'a version that could not be read has no card');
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
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker(), 'frankenphp.version' => ['version' => '1.13.0']], ['frankenphp' => ResultState::Stale]);

        $blocks = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['cards: version, mode, threads, workers', 'Workers'], self::titles($blocks));
        self::assertSame([], self::ages($blocks));
    }

    public function testAStatusPageThatCouldNotBeReadLeavesItsReasonToItsCheck(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp.version' => ['version' => '1.13.0']], ['frankenphp' => ResultState::Failed]);

        self::assertSame(['cards: version'], self::titles(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)), 'the version read apart keeps its card');
    }

    public function testAVersionNeverReadSaysReadingOnceAfterTheRow(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic()], ['frankenphp.version' => ResultState::Pending]);

        self::assertSame(['cards: mode, threads', 'reading'], self::titles(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));
        self::assertSame(['cards: mode, threads'], self::titles(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW, false)));
    }

    public function testAnOutdatedVersionSaysItsAgeOnItsCard(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic(), 'frankenphp.version' => ['version' => '1.13.0']], ['frankenphp.version' => ResultState::Stale]);

        self::assertSame(['version'], array_keys(self::ages(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))));
    }

    public function testRecentCrashesCarryTheWarningAndTheTotalItsInfo(): void
    {
        $previous = WebServerPayloads::frankenphpWorker();
        $previous['workers'][0]['worker_crashes'] = 0;
        $delta = Snapshots::delta($previous, WebServerPayloads::frankenphpWorker());
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()], deltas: ['frankenphp' => $delta]);

        $blocks = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);
        $workers = self::cards($blocks)['workers'][2];

        self::assertSame(['1 [Warning]', '1'], [$workers['Recent crashes'], $workers['Crashes']]);
        self::assertSame('over the last ' . self::nb('60 s'), self::cardHints($blocks)['workers / Recent crashes']);

        $steady = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()], deltas: ['frankenphp' => Snapshots::delta(WebServerPayloads::frankenphpWorker(), WebServerPayloads::frankenphpWorker())]);
        $workers = self::cards(self::detail()->sections(self::instance($steady), self::findings($steady), Snapshots::NOW))['workers'][2];

        self::assertSame(['0 {ok}', '1 [Info]'], [$workers['Recent crashes'], $workers['Crashes']]);
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            self::detail()->sections(self::instance(Snapshots::of(Component::FrankenPhp, ['frankenphp' => [], 'frankenphp.version' => []])), [], Snapshots::NOW),
            self::detail()->sections(self::instance(Snapshots::of(Component::FrankenPhp, [
                'frankenphp' => ['mode' => 'worker', 'busy_threads' => 'many', 'total_threads' => [16], 'queue_depth' => null, 'workers' => [
                    'nope',
                    ['name' => ['x'], 'busy_workers' => 'two', 'worker_request_time' => 'slow'],
                ]],
                'frankenphp.version' => ['version' => ['1.13.0']],
            ])), [], Snapshots::NOW),
        ]);

        self::assertSame([
            DetailCard::VERSION => ['FrankenPHP version', [], ['Version' => '—']],
            'mode' => ['Execution mode', [], ['Mode' => '—']],
            'threads' => ['Threads', [], ['Busy threads' => '— (info)', 'Total threads' => '—', 'Queue' => '—']],
        ], self::cards($empty));
        self::assertSame([
            'threads' => ['Threads', [], ['Busy threads' => '— (info)', 'Total threads' => '—', 'Queue' => '—']],
            'workers' => ['Workers', [], [
                'Requests per second' => '—',
                'Scripts' => '1',
                'Queue' => '—',
                'Ready workers' => '—',
                'Recent crashes' => '—',
                'Crashes' => '—',
                'Restarts' => '—',
            ]],
        ], array_slice(self::cards($odd), 2));
        self::assertSame(['table', 'Workers', [' | — | — | — | — | — | — | —']], self::describe([$odd[1]])[0]);

        $idle = self::detail()->sections(self::instance(Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['workers' => []] + WebServerPayloads::frankenphpWorker(), 'frankenphp.version' => ['version' => '1.13.0']])), [], Snapshots::NOW);
        self::assertSame(['cards: version, mode, threads'], self::titles($idle), 'a worker mode without a worker has neither card nor table of workers');
    }

    private static function detail(): FrankenPhpDetail
    {
        return new FrankenPhpDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }
}
