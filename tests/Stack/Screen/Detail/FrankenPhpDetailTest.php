<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\FrankenPhpDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;

final class FrankenPhpDetailTest extends TestCase
{
    use DescribesSections;

    public function testFrankenPhpShowsItsThreadsItsServerAndItsWorkers(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker(), 'frankenphp.version' => ['version' => '1.13.0']]);

        $blocks = (new FrankenPhpDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([
            ['box', 'Threads', ['Busy' => self::nb('1 / 4')]],
            ['box', 'Server', ['Mode' => 'Worker', 'Queue' => '0']],
            ['table', 'Workers', [
                '/app/public/index.php | 2 | 8 | — | ' . self::nb('12.6 ms') . ' | 0 | 1 | 3',
                'api | 4 | 4 | — | ' . self::nb('20.0 ms') . ' | 2 | 0 | 0',
            ]],
        ], self::describe($blocks));
        self::assertSame(self::nb('25 %') . ', 12 threads run the workers', self::hints($blocks)['Threads / Busy']);
        self::assertSame(['Threads / Busy' => 25.0], self::shares($blocks));

        $table = $blocks[2];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame([false, true, null, null], [$table->counted, $table->titled, $table->note, $table->hint], 'its line of title, without its count');
        self::assertSame(
            ['worker' => 'Worker', 'busy' => 'Busy', 'ready' => 'Ready', 'requests' => 'Requests', 'time' => 'Avg time', 'queue' => 'Queue', 'crashes' => 'Crashes', 'restarts' => 'Restarts'],
            array_combine(array_map(static fn(Column $column): string => $column->id, $table->columns), array_map(static fn(Column $column): string => $column->label, $table->columns)),
        );
        self::assertSame([null], array_unique(array_map(static fn(Column $column): ?string => $column->sort, $table->columns)));
        self::assertSame([['data-jm-worker' => '/app/public/index.php'], ['data-jm-worker' => 'api']], array_map(static fn(Row $row): array => $row->attributes, $table->rows));
        self::assertSame('worker', $table->noun);
    }

    public function testTheRequestsOfAWorkerAreARate(): void
    {
        $previous = WebServerPayloads::frankenphpWorker();
        $previous['workers'][0]['worker_request_count'] = 9_400;
        $previous['workers'][0]['worker_request_time'] = 119.5;
        $delta = Snapshots::delta($previous, WebServerPayloads::frankenphpWorker());
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()], deltas: ['frankenphp' => $delta]);

        $rows = self::describe((new FrankenPhpDetail())->sections(self::instance($snapshot), [], Snapshots::NOW))[2][2];

        self::assertSame('/app/public/index.php | 2 | 8 | ' . self::nb('10.0 req/s') . ' | ' . self::nb('10.0 ms') . ' | 0 | 1 | 3', $rows[0]);
    }

    public function testARaisedCheckMarksTheQueue(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['queue_depth' => 2] + WebServerPayloads::frankenphpClassic()]);

        self::assertSame('2 [Warning]', self::describe((new FrankenPhpDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))[1][2]['Queue']);
    }

    public function testClassicModeHasNoWorkersTable(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic(), 'frankenphp.version' => ['version' => '1.13.0']]);

        $blocks = (new FrankenPhpDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([
            ['box', 'Threads', ['Busy' => self::nb('3 / 16')]],
            ['box', 'Server', ['Mode' => 'Classic', 'Queue' => '0']],
        ], self::describe($blocks));
        self::assertSame(self::nb('18.7 %'), self::hints($blocks)['Threads / Busy']);
        self::assertSame(['Threads / Busy' => 18.75], self::shares($blocks));
    }

    public function testAVersionThatCouldNotBeReadLeavesNoTraceInTheBoxes(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpClassic()], ['frankenphp.version' => ResultState::Failed]);
        $findings = self::findings($snapshot);

        $blocks = (new FrankenPhpDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['Threads', 'Server'], self::titles($blocks));
        self::assertSame(['Mode' => 'Classic', 'Queue' => '0'], self::describe($blocks)[1][2]);
        self::assertSame(['frankenphp.version.failed'], array_map(static fn(Finding $finding): string => $finding->id, $findings), 'its check tells the failure');
    }

    public function testABoxSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, [], ['frankenphp' => ResultState::Pending, 'frankenphp.version' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures']], self::describe((new FrankenPhpDetail())->sections(self::instance($snapshot), [], Snapshots::NOW)));
        self::assertSame([], (new FrankenPhpDetail())->sections(self::instance($snapshot), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp' => WebServerPayloads::frankenphpWorker()], ['frankenphp' => ResultState::Stale]);

        $blocks = (new FrankenPhpDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['Threads', 'Server', 'Workers'], self::titles($blocks));
        self::assertSame([], self::ages($blocks));
    }

    public function testAStatusPageThatCouldNotBeReadLeavesItsReasonToItsCheck(): void
    {
        $snapshot = Snapshots::of(Component::FrankenPhp, ['frankenphp.version' => ['version' => '1.13.0']], ['frankenphp' => ResultState::Failed]);

        self::assertSame([], (new FrankenPhpDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW));
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            (new FrankenPhpDetail())->sections(self::instance(Snapshots::of(Component::FrankenPhp, ['frankenphp' => []])), [], Snapshots::NOW),
            (new FrankenPhpDetail())->sections(self::instance(Snapshots::of(Component::FrankenPhp, [
                'frankenphp' => ['mode' => 'worker', 'busy_threads' => 'many', 'total_threads' => [16], 'queue_depth' => null, 'workers' => [
                    'nope',
                    ['name' => ['x'], 'busy_workers' => 'two', 'worker_request_time' => 'slow'],
                ]],
                'frankenphp.version' => ['version' => ['1.13.0']],
            ])), [], Snapshots::NOW),
        ]);

        self::assertSame([
            ['box', 'Threads', ['Busy' => '—']],
            ['box', 'Server', ['Mode' => '—', 'Queue' => '—']],
        ], self::describe($empty));
        self::assertSame([
            ['box', 'Threads', ['Busy' => '—']],
            ['box', 'Server', ['Mode' => 'Worker', 'Queue' => '—']],
            ['table', 'Workers', [' | — | — | — | — | — | — | —']],
        ], self::describe($odd));
        self::assertSame([[], []], [self::shares($empty), self::shares($odd)]);

        $idle = (new FrankenPhpDetail())->sections(self::instance(Snapshots::of(Component::FrankenPhp, ['frankenphp' => ['workers' => []] + WebServerPayloads::frankenphpWorker()])), [], Snapshots::NOW);
        self::assertSame(['Threads', 'Server'], self::titles($idle), 'a table without a row is not rendered');
    }
}
