<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\MysqlDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\Delta;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\DatabasePayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;

final class MysqlDetailTest extends TestCase
{
    use DescribesSections;

    public function testAServerShowsItsUsageTrafficEngineSettingsDatabaseAndSlowestQueries(): void
    {
        $snapshot = self::snapshot();

        $blocks = (new MysqlDetail())->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([
            ['box', 'Usage', ['Connections' => self::nb('30 / 100'), 'Buffer pool' => self::nb('87.5 %')]],
            ['box', 'Traffic', [
                'Queries' => '—',
                'Running threads' => '3',
                'Peak connections' => '45',
                'Slow queries' => '12',
            ]],
            ['box', 'InnoDB', [
                'Buffer pool hit rate' => self::nb('99 %'),
                'Disk reads' => '—',
                'Disk writes' => '—',
            ]],
            ['box', 'Temporary tables and locks', [
                'Temporary tables on disk' => self::nb('13.3 %'),
                'Table lock waits' => self::nb('0.2 %'),
            ]],
            ['box', 'Settings', [
                'max_connections' => '100',
                'innodb_buffer_pool_size' => self::nb('128 MB'),
                'wait_timeout' => self::nb('8 h'),
                'slow_query_log' => 'on',
                'long_query_time' => self::nb('1 s'),
                'Character set' => 'utf8mb4',
                'Time zone' => 'SYSTEM (UTC)',
                'Uptime' => self::nb('1 d'),
            ]],
            ['box', 'Database · shop', ['Data' => self::nb('50 MB'), 'Indexes' => self::nb('10 MB'), 'Total' => self::nb('60 MB')]],
            ['table', 'Slowest queries', ['SELECT * FROM `order` WHERE `status` = ? | 120 | ' . self::nb('300 ms') . ' | ' . self::nb('1.2 s') . ' | ' . self::nb('36 s')]],
        ], self::describe($blocks));

        $hints = self::hints($blocks);
        self::assertSame(self::nb('30 %'), $hints['Usage / Connections']);
        self::assertSame('of ' . self::nb('128 MB'), $hints['Usage / Buffer pool']);
        self::assertSame(['Usage / Connections' => 30.0, 'Usage / Buffer pool' => 87.5], self::shares($blocks));
        self::assertSame(
            ['Settings / max_connections', 'Settings / innodb_buffer_pool_size', 'Settings / wait_timeout', 'Settings / slow_query_log', 'Settings / long_query_time'],
            self::settings($blocks),
        );
        self::assertSame('at the next refresh', $hints['Traffic / Queries']);
        self::assertSame('since the server started', $hints['Traffic / Peak connections']);
        self::assertSame('longer than ' . self::nb('1 s') . ', since the server started', $hints['Traffic / Slow queries']);
        self::assertSame('since the server started', $hints['InnoDB / Buffer pool hit rate']);
        self::assertSame('since the server started', $hints['Temporary tables and locks / Temporary tables on disk']);
        self::assertArrayNotHasKey('Settings / Version', $hints);
        self::assertSame('MySQL Community Server - GPL', (new MysqlDetail())->versionComment(self::connection($snapshot), Snapshots::NOW), 'the comment of the version goes to the head of the page');
        self::assertSame('utf8mb4_0900_ai_ci', $hints['Settings / Character set']);

        $table = $blocks[6];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame(['the slowest on average since the server started', null, false, true], [$table->hint, $table->note, $table->counted, $table->titled], 'its note is read on hover of its title, which shows no count');
        self::assertSame(['query', 'executions', 'average', 'max', 'total'], array_map(static fn(Column $column): string => $column->id, $table->columns));
        self::assertSame(['Query', 'Executions', 'Average', 'Max', 'Total'], array_map(static fn(Column $column): string => $column->label, $table->columns));
        self::assertEquals(new Cell('SELECT * FROM `order` WHERE `status` = ?', kind: 'sql'), $table->rows[0]->cells['query']);
    }

    public function testTheRatesOfTheLastSamplesSayTheirWindow(): void
    {
        $previous = ['Questions' => '550', 'Innodb_buffer_pool_read_requests' => '100000', 'Innodb_buffer_pool_reads' => '1000', 'Innodb_data_reads' => '430', 'Innodb_data_writes' => '160'];
        $snapshot = self::snapshot(deltas: ['mysql' => Snapshots::delta($previous, DatabasePayloads::mysqlStatus())]);

        $blocks = (new MysqlDetail())->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['Queries' => self::nb('10.0 q/s'), 'Running threads' => '3', 'Peak connections' => '45', 'Slow queries' => '12'], self::describe($blocks)[1][2]);
        self::assertSame(['Buffer pool hit rate' => self::nb('99 %'), 'Disk reads' => self::nb('2.0 reads/s'), 'Disk writes' => self::nb('1.0 writes/s')], self::describe($blocks)[2][2]);
        $hints = self::hints($blocks);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['Traffic / Queries']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['InnoDB / Buffer pool hit rate']);
    }

    public function testTheDatabaseBoxAndTableWaitForTheirSlowCollectors(): void
    {
        $snapshot = self::snapshot(states: ['mysql.sizes' => ResultState::Pending, 'mysql.slow_queries' => ResultState::Busy]);

        $blocks = (new MysqlDetail())->sections(self::connection($snapshot), [], Snapshots::NOW);

        self::assertCount(7, $blocks);
        self::assertSame([['reading', 'More figures'], ['reading', 'More figures']], array_slice(self::describe($blocks), -2), 'one per collector: the screen keeps a single one');
        self::assertSame(
            ['Usage', 'Traffic', 'InnoDB', 'Temporary tables and locks', 'Settings'],
            self::titles((new MysqlDetail())->sections(self::connection($snapshot), [], Snapshots::NOW, false)),
        );
    }

    public function testWithoutPerformanceSchemaTheTableIsLeftOutAndItsCheckSaysWhy(): void
    {
        $reason = 'performance_schema is off on this server, so its slowest queries cannot be read.';
        $snapshot = self::snapshot(results: [new CollectorResult('mysql.slow_queries', [], ResultState::Failed, $reason, expiresAt: Snapshots::NOW + 600, failure: FailureKind::MissingPrerequisite)]);
        $findings = self::findings($snapshot);

        $blocks = (new MysqlDetail())->sections(self::connection($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['Usage', 'Traffic', 'InnoDB', 'Temporary tables and locks', 'Settings', 'Database · shop'], self::titles($blocks), 'neither table nor notice');
        self::assertSame(
            [['mysql.slow_queries.failed', 'Info', 'The slowest queries could not be read', $reason]],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], $findings),
        );
    }

    public function testATableWithoutAQueryIsNotRendered(): void
    {
        $snapshot = self::snapshot(['mysql.slow_queries' => ['queries' => []]]);

        $blocks = (new MysqlDetail())->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['Usage', 'Traffic', 'InnoDB', 'Temporary tables and locks', 'Settings', 'Database · shop'], self::titles($blocks));
    }

    public function testTheCachedSizesSaySoOnHoverOfTheTitleOfTheirBox(): void
    {
        $mysql = (new MysqlDetail())->sections(self::connection(self::snapshot()), [], Snapshots::NOW)[5];

        self::assertInstanceOf(FigureBox::class, $mysql);
        self::assertSame('As cached by MySQL, up to a day old', $mysql->hint);

        $variables = ['version' => '11.4.10-MariaDB-ubu2404', 'version_comment' => 'mariadb.org binary distribution'] + DatabasePayloads::mysqlVariables();
        $instance = self::connection(self::snapshot(['mysql.variables' => $variables]));
        $mariadb = (new MysqlDetail())->sections($instance, [], Snapshots::NOW)[5];

        self::assertInstanceOf(FigureBox::class, $mariadb);
        self::assertSame('Database · shop', $mariadb->title);
        self::assertNull($mariadb->hint);
        self::assertSame('mariadb.org binary distribution', (new MysqlDetail())->versionComment($instance, Snapshots::NOW));
        self::assertNull((new MysqlDetail())->versionComment(new InstanceState('main', 'shop', 'Unknown Doctrine connection "main".', null), Snapshots::NOW));
        self::assertNull((new MysqlDetail())->versionComment(self::connection(self::snapshot(states: ['mysql.variables' => ResultState::Failed])), Snapshots::NOW));
    }

    public function testAFigureCarriesTheMarkOfItsCheck(): void
    {
        $status = ['Threads_connected' => '96', 'Innodb_buffer_pool_reads' => '22000', 'Created_tmp_disk_tables' => '60'] + DatabasePayloads::mysqlStatus();
        $snapshot = self::snapshot(['mysql' => $status]);

        $blocks = (new MysqlDetail())->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW);
        $described = self::describe($blocks);

        self::assertSame(self::nb('96 / 100') . ' [Critical]', $described[0][2]['Connections']);
        self::assertSame(self::nb('96 %'), self::hints($blocks)['Usage / Connections']);
        self::assertSame(['bad', null, 'warn', 'warn'], array_map(static fn(FigureBox $box): ?string => $box->tone(), array_slice($blocks, 0, 4)));
        self::assertSame(self::nb('80 %') . ' [Warning]', $described[2][2]['Buffer pool hit rate']);
        self::assertSame(self::nb('40 %') . ' [Warning]', $described[3][2]['Temporary tables on disk']);
        self::assertSame(self::nb('0.2 %'), $described[3][2]['Table lock waits']);
    }

    public function testAnEndedVersionIsLeftToTheHeadOfThePageAndToItsCheck(): void
    {
        $variables = ['version' => '8.1.0'] + DatabasePayloads::mysqlVariables();
        $snapshot = self::snapshot(['mysql.variables' => $variables]);
        $findings = self::findings($snapshot);

        $shown = json_encode(self::describe((new MysqlDetail())->sections(self::connection($snapshot), $findings, Snapshots::NOW)), \JSON_THROW_ON_ERROR);

        self::assertContains('mysql.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertStringNotContainsString('8.1.0', $shown);
        self::assertStringNotContainsString('End of life', $shown);
    }

    public function testAConnectionWithoutALimitShowsItsCountWithoutABar(): void
    {
        $variables = DatabasePayloads::mysqlVariables();
        unset($variables['max_connections']);
        $blocks = (new MysqlDetail())->sections(self::connection(self::snapshot(['mysql.variables' => $variables])), [], Snapshots::NOW);

        self::assertSame('30', self::describe($blocks)[0][2]['Connections']);
        self::assertSame('connection limit unknown', self::hints($blocks)['Usage / Connections']);
        self::assertSame(['Usage / Buffer pool'], array_keys(self::shares($blocks)));
    }

    public function testAConnectionWithoutDatabaseHasNoDatabaseBox(): void
    {
        $snapshot = Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus(), 'mysql.variables' => DatabasePayloads::mysqlVariables()]);

        $blocks = (new MysqlDetail())->sections(new InstanceState('main', null, null, $snapshot), [], Snapshots::NOW);

        self::assertSame(['Usage', 'Traffic', 'InnoDB', 'Temporary tables and locks', 'Settings'], self::titles($blocks));
    }

    public function testAnUnreadableSettingOrServerLeavesTheRest(): void
    {
        $snapshot = self::snapshot(states: ['mysql.variables' => ResultState::Failed]);

        $blocks = (new MysqlDetail())->sections(self::connection($snapshot), [], Snapshots::NOW);

        self::assertSame(['Usage', 'Traffic', 'InnoDB', 'Temporary tables and locks', 'Database · shop', 'Slowest queries'], self::titles($blocks), 'the box of the settings is left out, without a notice');
        self::assertSame(
            ['mysql.variables.failed', 'Info', 'The MySQL settings could not be read', Snapshots::FAILURE],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], self::findings($snapshot))[0],
        );

        $unreachable = new InstanceState('main', 'shop', 'Unknown Doctrine connection "main".', null);

        self::assertSame([], (new MysqlDetail())->sections($unreachable, [], Snapshots::NOW));
    }

    public function testADeadServerShowsNothingOfItsOwnFailure(): void
    {
        $unreachable = static fn(string $name): CollectorResult => new CollectorResult($name, [], ResultState::Failed, 'Nothing answers.', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable);
        $dead = new ComponentSnapshot(Component::Mysql, [
            'mysql' => $unreachable('mysql'),
            'mysql.variables' => $unreachable('mysql.variables'),
            'mysql.sizes' => $unreachable('mysql.sizes'),
            'mysql.slow_queries' => $unreachable('mysql.slow_queries'),
        ]);
        $denied = new ComponentSnapshot(Component::Mysql, [
            ...$dead->results,
            'mysql.slow_queries' => new CollectorResult('mysql.slow_queries', [], ResultState::Failed, 'Access denied.', expiresAt: Snapshots::NOW + 3_600, failure: FailureKind::MissingPrerequisite),
        ]);
        $answering = self::snapshot(results: [$unreachable('mysql.sizes')]);

        $causes = static fn(ComponentSnapshot $snapshot): array => array_column(array_map(static fn(Finding $finding): array => [$finding->id, $finding->cause], self::findings($snapshot)), 1, 0);

        self::assertSame([], (new MysqlDetail())->sections(self::connection($dead), [], Snapshots::NOW));
        self::assertSame(['mysql.failed' => 'Nothing answers.'], $causes($dead), 'the main check tells it once');
        self::assertSame([], (new MysqlDetail())->sections(self::connection($denied), [], Snapshots::NOW));
        self::assertSame(['mysql.failed' => 'Nothing answers.', 'mysql.slow_queries.failed' => 'Access denied.'], $causes($denied));
        self::assertSame(['Usage', 'Traffic', 'InnoDB', 'Temporary tables and locks', 'Settings', 'Slowest queries'], self::titles((new MysqlDetail())->sections(self::connection($answering), [], Snapshots::NOW)), 'the server answers: only the sizes cannot be read');
        self::assertSame(['mysql.sizes.failed' => 'Nothing answers.'], $causes($answering));
    }

    public function testADeadServerLeavesTheAgeOfItsFiguresToTheHeadOfThePage(): void
    {
        $stale = static fn(string $name, array $data): CollectorResult => new CollectorResult($name, $data, ResultState::Stale, 'Nothing answers.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable);
        $unreachable = static fn(string $name): CollectorResult => new CollectorResult($name, [], ResultState::Failed, 'Nothing answers.', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable);
        $dead = new ComponentSnapshot(Component::Mysql, [
            'mysql' => $stale('mysql', DatabasePayloads::mysqlStatus()),
            'mysql.variables' => $stale('mysql.variables', DatabasePayloads::mysqlVariables()),
            'mysql.sizes' => $unreachable('mysql.sizes'),
            'mysql.slow_queries' => $unreachable('mysql.slow_queries'),
        ]);

        $blocks = (new MysqlDetail())->sections(self::connection($dead), [], Snapshots::NOW);

        self::assertSame(['Usage', 'Traffic', 'InnoDB', 'Temporary tables and locks', 'Settings'], self::titles($blocks));
        self::assertSame([], self::ages($blocks), 'the settings are as old as their server: nothing says it twice');
    }

    public function testARateWithoutSecondSampleIsOnlyPromisedWhileTheServerAnswers(): void
    {
        $answering = (new MysqlDetail())->sections(self::connection(self::snapshot()), [], Snapshots::NOW);
        $dead = (new MysqlDetail())->sections(self::connection(self::snapshot(results: [
            new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, 'Nothing answers.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ])), [], Snapshots::NOW);

        self::assertSame('at the next refresh', self::hints($answering)['Traffic / Queries']);
        self::assertNull(self::hints($dead)['Traffic / Queries']);
        self::assertSame('since the server started', self::hints($dead)['InnoDB / Buffer pool hit rate'], 'a rate since the start is still read');
    }

    public function testAnOutdatedTableSaysItsAgeLikeABoxUnlessItIsAsOldAsItsServer(): void
    {
        $outdated = self::snapshot(states: ['mysql.slow_queries' => ResultState::Stale]);
        $table = (new MysqlDetail())->sections(self::connection($outdated), [], Snapshots::NOW)[6];

        self::assertInstanceOf(Table::class, $table);
        self::assertNotNull($table->age);
        self::assertSame(['read ' . self::nb('1 h') . ' ago', null, null], [$table->age->text, $table->age->tone, $table->age->reason]);
        self::assertSame(['the slowest on average since the server started', false], [$table->hint, $table->counted], 'the rest of the table is kept');

        $fresh = (new MysqlDetail())->sections(self::connection(self::snapshot()), [], Snapshots::NOW)[6];

        self::assertInstanceOf(Table::class, $fresh);
        self::assertNull($fresh->age);

        $stale = static fn(string $name, array $data): CollectorResult => new CollectorResult($name, $data, ResultState::Stale, 'Nothing answers.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable);
        $dead = self::snapshot(results: [$stale('mysql', DatabasePayloads::mysqlStatus()), $stale('mysql.slow_queries', DatabasePayloads::mysqlSlowQueries())]);
        $withItsServer = (new MysqlDetail())->sections(self::connection($dead), [], Snapshots::NOW)[6];

        self::assertInstanceOf(Table::class, $withItsServer);
        self::assertNull($withItsServer->age, 'the head of the page says the age of the server once');
    }

    public function testAStaleSettingThatFailedOtherwiseSaysItsAgeAndItsReasonOnItsBox(): void
    {
        $other = new CollectorResult('mysql.variables', DatabasePayloads::mysqlVariables(), ResultState::Stale, 'Access denied.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Other);
        $dead = self::snapshot(results: [
            new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, 'Nothing answers.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
            $other,
        ]);

        $blocks = (new MysqlDetail())->sections(self::connection($dead), [], Snapshots::NOW);

        self::assertSame(['Usage', 'Traffic', 'InnoDB', 'Temporary tables and locks', 'Settings'], array_slice(self::titles($blocks), 0, 5));
        self::assertSame(
            ['Settings' => ['read ' . self::nb('10 min') . ' ago', 'warn', 'Could not be read again: Access denied. (next try in ' . self::nb('5 min') . ')']],
            self::ages($blocks),
        );
    }

    public function testWhatIsShownIsEscapedByTheTemplatesNotHere(): void
    {
        $queries = ['queries' => [['text' => '<script>alert(1)</script>', 'executions' => 1, 'average_ms' => 1, 'max_ms' => 1, 'total_ms' => 1]]];
        $snapshot = self::snapshot(['mysql.slow_queries' => $queries]);

        $blocks = (new MysqlDetail())->sections(new InstanceState('main', '"><b>', null, $snapshot), [], Snapshots::NOW);

        self::assertSame('Database · "><b>', self::titles($blocks)[5]);
        $table = $blocks[6];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame('<script>alert(1)</script>', $table->rows[0]->cells['query']->text);
    }

    /**
     * @param array<string, array<string, mixed>> $data     replaces the payload of these collectors
     * @param array<string, ResultState>          $states
     * @param array<string, Delta>                $deltas
     * @param list<CollectorResult>               $results  replace the results of their collectors
     */
    private static function snapshot(array $data = [], array $states = [], array $deltas = [], array $results = []): ComponentSnapshot
    {
        $snapshot = Snapshots::of(Component::Mysql, $data + [
            'mysql' => DatabasePayloads::mysqlStatus(),
            'mysql.variables' => DatabasePayloads::mysqlVariables(),
            'mysql.sizes' => DatabasePayloads::mysqlSizes(),
            'mysql.slow_queries' => DatabasePayloads::mysqlSlowQueries(),
            'eol.mysql' => Snapshots::cycles(),
        ], $states, $deltas);

        foreach ($results as $result) {
            $snapshot = new ComponentSnapshot(Component::Mysql, [...$snapshot->results, $result->name => $result]);
        }

        return $snapshot;
    }

    private static function connection(ComponentSnapshot $snapshot): InstanceState
    {
        return new InstanceState(null, 'shop', null, $snapshot);
    }
}
