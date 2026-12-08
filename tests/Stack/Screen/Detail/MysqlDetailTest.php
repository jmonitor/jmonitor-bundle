<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\MysqlDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\Delta;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\DatabasePayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MysqlDetailTest extends TestCase
{
    use DescribesSections;

    private const ROWS = ['cards: version, settings, information', 'cards: traffic', 'cards: innodb', 'cards: efficiency'];

    public function testAServerShowsItsVersionSettingsTrafficEngineDatabaseAndSlowestQueries(): void
    {
        $snapshot = self::snapshot();

        $sections = self::detail()->sections(self::connection($snapshot, new Server('db.internal:3306', 'db.internal:3306')), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([...self::ROWS, 'cards: database', 'Slowest queries'], self::titles($sections));
        self::assertSame([
            'version' => ['Version', ['Active support {ok}'], ['Version' => '8.4.0 (MySQL Community Server - GPL)']],
            'settings' => ['Settings', [], [
                'innodb_buffer_pool_size' => '128 MB',
                'tmp_table_size' => '16 MB',
                'max_heap_table_size' => '16 MB',
                'join_buffer_size' => '256 KB',
                'sort_buffer_size' => '256 KB',
                'table_open_cache' => '4,000',
                'max_connections' => '100',
                'wait_timeout' => '8 h',
                'thread_cache_size' => '9',
                'slow_query_log' => 'on {ok}',
                'long_query_time' => '1 s',
                'log_bin' => 'on',
                'character_set_server' => 'utf8mb4',
                'collation_server' => 'utf8mb4_0900_ai_ci',
            ]],
            'information' => ['MySQL information', [], [
                'Address' => 'db.internal:3306',
                'Server time' => '2025-10-09 08:53 UTC',
                'Time zone' => 'SYSTEM',
                'System time zone' => 'UTC',
                'Uptime' => '1 d',
            ]],
            'traffic' => ['Traffic and pressure', [], [
                'Connection usage' => '30 % (ok, Available capacity, 30 / 100)',
                'Running' => '3',
                'Peak' => '45 / 100',
                'Aborted' => '2',
                'Queries' => '—',
                'Count' => '12 {warn}',
                'slow_query_log' => 'on {ok}',
                'long_query_time' => '1 s',
            ]],
            'innodb' => ['InnoDB engine', [], [
                'Buffer pool usage' => '87.5 % (info)',
                'Buffer pool hit rate' => '99 % (ok, Optimal)',
                'Reads' => '—',
                'Writes' => '—',
            ]],
            'efficiency' => ['Efficiency and friction', [], [
                'Temporary tables on disk' => '13.3 % (ok, Mostly in memory, 20 / 150)',
                'Table lock waits' => '0.2 % (info, 3 / 1,100)',
                'Thread cache misses' => '0.6 % (info, 7 / 1,100)',
            ]],
            'database' => ['Database · shop', [], ['Data' => '50 MB', 'Indexes' => '10 MB', 'Total' => '60 MB']],
        ], self::plain(self::cards($sections)));

        $hints = self::plain(self::cardHints($sections));
        self::assertSame('at the next refresh', $hints['traffic / Queries']);
        self::assertSame('since the server started', $hints['traffic / Peak']);
        self::assertSame('longer than 1 s, since the server started', $hints['traffic / Count']);
        self::assertSame('since the server started', $hints['innodb / Buffer pool hit rate']);
        self::assertSame('since the server started', $hints['efficiency / Temporary tables on disk']);
        self::assertSame('threads created for new connections since the server started', $hints['efficiency / Thread cache misses']);
        self::assertSame([2, 3, 3], array_map(static fn(DetailCard $card): int => $card->weight, array_slice(self::detailCards($sections), 0, 3)));
        self::assertSame([false, true, true], array_map(static fn(DetailCard $card): bool => $card->bounded, array_slice(self::detailCards($sections), 0, 3)), 'the settings and the information scroll');

        $table = $sections[5];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame(['the slowest on average since the server started', true], [$table->hint, $table->titled], 'its hint is read on hover of its title');
        self::assertSame(['query', 'executions', 'average', 'max', 'total'], array_map(static fn(Column $column): string => $column->id, $table->columns));
        self::assertSame(['Query', 'Executions', 'Average', 'Max', 'Total'], array_map(static fn(Column $column): string => $column->label, $table->columns));
        self::assertEquals(new Cell('SELECT * FROM `order` WHERE `status` = ?', kind: 'sql'), $table->rows[0]->cells['query']);
        self::assertSame(['SELECT * FROM `order` WHERE `status` = ? | 120 | 300 ms | 1.2 s | 36 s'], self::plain(self::describe([$table])[0][2]));
    }

    public function testTheRatesOfTheLastSamplesSayTheirWindow(): void
    {
        $previous = [
            'Questions' => '550', 'Innodb_buffer_pool_read_requests' => '100000', 'Innodb_buffer_pool_reads' => '1000', 'Innodb_data_reads' => '430', 'Innodb_data_writes' => '160',
            'Table_locks_waited' => '0', 'Table_locks_immediate' => '897',
        ];
        $snapshot = self::snapshot(deltas: ['mysql' => Snapshots::delta($previous, DatabasePayloads::mysqlStatus())]);

        $sections = self::detail()->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW);
        $cards = self::plain(self::cards($sections));
        $hints = self::plain(self::cardHints($sections));

        self::assertSame('10.0 q/s', $cards['traffic'][2]['Queries']);
        self::assertSame(['99 % (ok, Optimal)', '2.0 reads/s', '1.0 writes/s'], [$cards['innodb'][2]['Buffer pool hit rate'], $cards['innodb'][2]['Reads'], $cards['innodb'][2]['Writes']]);
        self::assertSame('1.4 % (ok, Minimal contention, 3 / 203)', $cards['efficiency'][2]['Table lock waits'], 'enough locks between the samples: its check judges it');
        self::assertSame('over the last 60 s', $hints['traffic / Queries']);
        self::assertSame('over the last 60 s', $hints['innodb / Buffer pool hit rate']);
        self::assertSame('over the last 60 s', $hints['efficiency / Table lock waits']);
    }

    public function testAGaugeWhoseCheckIsIgnoredIsOnlyAnInformation(): void
    {
        $snapshot = self::snapshot();
        $checks = new StackChecks(['mysql.connections', 'mysql.buffer_pool_hit_rate'], false, new MockClock('@' . Snapshots::NOW));

        $cards = self::plain(self::cards((new MysqlDetail($checks))->sections(self::connection($snapshot), [], Snapshots::NOW)));

        self::assertSame('30 % (info, 30 / 100)', $cards['traffic'][2]['Connection usage']);
        self::assertSame('99 % (info)', $cards['innodb'][2]['Buffer pool hit rate']);
        self::assertSame('13.3 % (ok, Mostly in memory, 20 / 150)', $cards['efficiency'][2]['Temporary tables on disk']);
    }

    public function testARateSinceTheStartOfAServerJustStartedIsNotJudged(): void
    {
        $snapshot = self::snapshot(['mysql' => ['Uptime' => '600'] + DatabasePayloads::mysqlStatus()]);

        $cards = self::plain(self::cards(self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW)));

        self::assertSame('99 % (info)', $cards['innodb'][2]['Buffer pool hit rate']);
        self::assertSame('13.3 % (info, 20 / 150)', $cards['efficiency'][2]['Temporary tables on disk']);
    }

    public function testMoreReadsFromTheDiskThanRequestsShowNoHitRate(): void
    {
        $status = ['Uptime' => '3600', 'Innodb_buffer_pool_read_requests' => '19', 'Innodb_buffer_pool_reads' => '148'] + DatabasePayloads::mysqlStatus();
        $snapshot = self::snapshot(['mysql' => $status]);
        $findings = self::findings($snapshot);

        $sections = self::detail()->sections(self::connection($snapshot), $findings, Snapshots::NOW);

        self::assertSame('— (info)', self::plain(self::cards($sections))['innodb'][2]['Buffer pool hit rate']);
        self::assertSame('too few reads yet', self::cardHints($sections)['innodb / Buffer pool hit rate']);
        self::assertSame([], array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'mysql.buffer_pool_hit_rate'));
    }

    public function testCountersTooLowSinceTheServerStartedLeaveTheirGaugesUnjudged(): void
    {
        $status = ['Innodb_buffer_pool_read_requests' => '232', 'Innodb_buffer_pool_reads' => '152', 'Created_tmp_tables' => '5', 'Created_tmp_disk_tables' => '2'] + DatabasePayloads::mysqlStatus();
        $snapshot = self::snapshot(['mysql' => $status]);
        $findings = self::findings($snapshot);

        $sections = self::detail()->sections(self::connection($snapshot), $findings, Snapshots::NOW);
        $cards = self::plain(self::cards($sections));

        self::assertSame('34.4 % (info)', $cards['innodb'][2]['Buffer pool hit rate']);
        self::assertSame('40 % (info, 2 / 5)', $cards['efficiency'][2]['Temporary tables on disk']);
        self::assertSame('since the server started', self::cardHints($sections)['innodb / Buffer pool hit rate']);
        self::assertSame([], array_filter($findings, static fn(Finding $finding): bool => in_array($finding->id, ['mysql.buffer_pool_hit_rate', 'mysql.disk_temporary_tables'], true)));
    }

    public function testARaisedCheckGivesItsToneToItsGauge(): void
    {
        $status = ['Threads_connected' => '96', 'Innodb_buffer_pool_reads' => '220000', 'Created_tmp_disk_tables' => '60'] + DatabasePayloads::mysqlStatus();
        $snapshot = self::snapshot(['mysql' => $status]);

        $cards = self::plain(self::cards(self::detail()->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW)));

        self::assertSame('96 % (bad, Connection limit risk, 96 / 100)', $cards['traffic'][2]['Connection usage']);
        self::assertSame('80 % (warn, Suboptimal)', $cards['innodb'][2]['Buffer pool hit rate']);
        self::assertSame('40 % (warn, Disk-heavy queries, 60 / 150)', $cards['efficiency'][2]['Temporary tables on disk']);
    }

    public function testASlowQueryLogThatIsOffAndNoSlowQueryWearTheirBadges(): void
    {
        $snapshot = self::snapshot([
            'mysql' => ['Slow_queries' => '0'] + DatabasePayloads::mysqlStatus(),
            'mysql.variables' => ['slow_query_log' => 'OFF', 'log_bin' => 'OFF'] + DatabasePayloads::mysqlVariables(),
        ]);

        $cards = self::plain(self::cards(self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW)));

        self::assertSame(['0 {ok}', 'off {warn}'], [$cards['traffic'][2]['Count'], $cards['traffic'][2]['slow_query_log']]);
        self::assertSame(['off {warn}', 'off'], [$cards['settings'][2]['slow_query_log'], $cards['settings'][2]['log_bin']]);
    }

    public function testAnEndedVersionSaysSoOnItsCardAndInItsCheck(): void
    {
        $variables = ['version' => '8.1.0'] + DatabasePayloads::mysqlVariables();
        $snapshot = self::snapshot(['mysql.variables' => $variables]);
        $findings = self::findings($snapshot);

        $card = self::plain(self::cards(self::detail()->sections(self::connection($snapshot), $findings, Snapshots::NOW)))['version'];

        self::assertContains('mysql.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertSame(['Version', ['End of life {bad}'], ['Version' => '8.1.0 (MySQL Community Server - GPL)']], $card);
    }

    public function testMariadbNamesItsCardsAndHasNoCachedSizes(): void
    {
        $variables = ['version' => '11.4.10-MariaDB-ubu2404', 'version_comment' => 'mariadb.org binary distribution'] + DatabasePayloads::mysqlVariables();

        $sections = self::detail()->sections(self::connection(self::snapshot(['mysql.variables' => $variables])), [], Snapshots::NOW);
        $cards = self::plain(self::cards($sections));

        self::assertSame(['Version', [], ['Version' => '11.4.10 (mariadb.org binary distribution)']], $cards['version'], 'no cycle of MariaDB is read');
        self::assertSame('MariaDB information', $cards['information'][0]);
        self::assertSame([], array_filter(self::cardHints($sections), static fn(?string $hint, string $key): bool => str_starts_with($key, 'database / ') && $hint !== null, \ARRAY_FILTER_USE_BOTH));
    }

    public function testAConnectionWithoutALimitShowsItsCountWithoutAShare(): void
    {
        $variables = DatabasePayloads::mysqlVariables();
        unset($variables['max_connections']);

        $sections = self::detail()->sections(self::connection(self::snapshot(['mysql.variables' => $variables])), [], Snapshots::NOW);
        $cards = self::plain(self::cards($sections));

        self::assertSame(['— (info, 30)', '45'], [$cards['traffic'][2]['Connection usage'], $cards['traffic'][2]['Peak']]);
        self::assertSame('connection limit unknown', self::cardHints($sections)['traffic / Connection usage']);
        self::assertSame('—', $cards['settings'][2]['max_connections']);
    }

    public function testAConnectionWithoutDatabaseHasNoDatabaseCard(): void
    {
        $snapshot = Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus(), 'mysql.variables' => DatabasePayloads::mysqlVariables()]);

        $sections = self::detail()->sections(new InstanceState('main', null, null, $snapshot), [], Snapshots::NOW);

        self::assertSame(self::ROWS, self::titles($sections));
        self::assertArrayNotHasKey('Address', self::cards($sections)['information'][2], 'an address is only told when it is known');
    }

    public function testTheDatabaseCardAndTableWaitForTheirSlowCollectors(): void
    {
        $snapshot = self::snapshot(states: ['mysql.sizes' => ResultState::Pending, 'mysql.slow_queries' => ResultState::Busy]);

        self::assertSame([...self::ROWS, 'reading', 'reading'], self::titles(self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW)), 'one per collector: the screen keeps a single one');
        self::assertSame(self::ROWS, self::titles(self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW, false)));
    }

    public function testWithoutPerformanceSchemaTheTableIsLeftOutAndItsCheckSaysWhy(): void
    {
        $reason = 'performance_schema is off on this server, so its slowest queries cannot be read.';
        $snapshot = self::snapshot(results: [new CollectorResult('mysql.slow_queries', [], ResultState::Failed, $reason, expiresAt: Snapshots::NOW + 600, failure: FailureKind::MissingPrerequisite)]);
        $findings = self::findings($snapshot);

        $sections = self::detail()->sections(self::connection($snapshot), $findings, Snapshots::NOW);

        self::assertSame([...self::ROWS, 'cards: database'], self::titles($sections), 'neither table nor notice');
        self::assertSame(
            [['mysql.slow_queries.failed', 'Info', 'The slowest queries could not be read', $reason]],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], $findings),
        );
    }

    public function testATableWithoutAQueryIsNotRendered(): void
    {
        $snapshot = self::snapshot(['mysql.slow_queries' => ['queries' => []]]);

        self::assertSame([...self::ROWS, 'cards: database'], self::titles(self::detail()->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW)));
    }

    public function testTheCachedSizesSaySoOnHoverOfTheirFigures(): void
    {
        $hints = self::cardHints(self::detail()->sections(self::connection(self::snapshot()), [], Snapshots::NOW));

        self::assertSame(
            ['as cached by MySQL, up to a day old', 'as cached by MySQL, up to a day old', 'as cached by MySQL, up to a day old'],
            [$hints['database / Data'], $hints['database / Indexes'], $hints['database / Total']],
        );
    }

    public function testAnUnreadableSettingOrServerLeavesTheRest(): void
    {
        $snapshot = self::snapshot(states: ['mysql.variables' => ResultState::Failed]);

        $sections = self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW);

        self::assertSame(['cards: traffic', 'cards: innodb', 'cards: efficiency', 'cards: database', 'Slowest queries'], self::titles($sections), 'the cards of the settings are left out, without a notice');
        self::assertSame(
            ['mysql.variables.failed', 'Info', 'The MySQL settings could not be read', Snapshots::FAILURE],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], self::findings($snapshot))[0],
        );

        $unreachable = new InstanceState('main', 'shop', 'Unknown Doctrine connection "main".', null);

        self::assertSame([], self::detail()->sections($unreachable, [], Snapshots::NOW));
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

        self::assertSame([], self::detail()->sections(self::connection($dead), [], Snapshots::NOW));
        self::assertSame(['mysql.failed' => 'Nothing answers.'], $causes($dead), 'the main check tells it once');
        self::assertSame([], self::detail()->sections(self::connection($denied), [], Snapshots::NOW));
        self::assertSame(['mysql.failed' => 'Nothing answers.', 'mysql.slow_queries.failed' => 'Access denied.'], $causes($denied));
        self::assertSame([...self::ROWS, 'Slowest queries'], self::titles(self::detail()->sections(self::connection($answering), [], Snapshots::NOW)), 'the server answers: only the sizes cannot be read');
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

        $sections = self::detail()->sections(self::connection($dead), [], Snapshots::NOW);

        self::assertSame(self::ROWS, self::titles($sections));
        self::assertSame([], self::ages($sections), 'the settings are as old as their server: nothing says it twice');
    }

    public function testARateWithoutSecondSampleIsOnlyPromisedWhileTheServerAnswers(): void
    {
        $answering = self::detail()->sections(self::connection(self::snapshot()), [], Snapshots::NOW);
        $dead = self::detail()->sections(self::connection(self::snapshot(results: [
            new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, 'Nothing answers.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ])), [], Snapshots::NOW);

        self::assertSame('at the next refresh', self::cardHints($answering)['traffic / Queries']);
        self::assertNull(self::cardHints($dead)['traffic / Queries']);
        self::assertSame('since the server started', self::cardHints($dead)['innodb / Buffer pool hit rate'], 'a rate since the start is still read');
    }

    public function testAnOutdatedTableSaysItsAgeLikeACardUnlessItIsAsOldAsItsServer(): void
    {
        $outdated = self::snapshot(states: ['mysql.slow_queries' => ResultState::Stale]);
        $table = self::detail()->sections(self::connection($outdated), [], Snapshots::NOW)[5];

        self::assertInstanceOf(Table::class, $table);
        self::assertNotNull($table->age);
        self::assertSame(['read ' . self::nb('1 h') . ' ago', null, null], [$table->age->text, $table->age->tone, $table->age->reason]);
        self::assertSame('the slowest on average since the server started', $table->hint, 'the rest of the table is kept');

        $fresh = self::detail()->sections(self::connection(self::snapshot()), [], Snapshots::NOW)[5];

        self::assertInstanceOf(Table::class, $fresh);
        self::assertNull($fresh->age);

        $stale = static fn(string $name, array $data): CollectorResult => new CollectorResult($name, $data, ResultState::Stale, 'Nothing answers.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable);
        $dead = self::snapshot(results: [$stale('mysql', DatabasePayloads::mysqlStatus()), $stale('mysql.slow_queries', DatabasePayloads::mysqlSlowQueries())]);
        $withItsServer = self::detail()->sections(self::connection($dead), [], Snapshots::NOW)[5];

        self::assertInstanceOf(Table::class, $withItsServer);
        self::assertNull($withItsServer->age, 'the head of the page says the age of the server once');
    }

    public function testAStaleSettingThatFailedOtherwiseSaysItsAgeAndItsReasonOnItsCards(): void
    {
        $other = new CollectorResult('mysql.variables', DatabasePayloads::mysqlVariables(), ResultState::Stale, 'Access denied.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Other);
        $dead = self::snapshot(results: [
            new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, 'Nothing answers.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
            $other,
        ]);

        $sections = self::detail()->sections(self::connection($dead), [], Snapshots::NOW);
        $age = ['read ' . self::nb('10 min') . ' ago', 'warn', 'Could not be read again: Access denied. (next try in ' . self::nb('5 min') . ')'];

        self::assertSame(self::ROWS, array_slice(self::titles($sections), 0, 4));
        self::assertSame(['version' => $age, 'settings' => $age, 'information' => $age], self::ages($sections));
    }

    public function testTheServerTimeOfOlderSettingsRunsOnSinceTheyWereRead(): void
    {
        $settings = self::snapshot(results: [
            new CollectorResult('mysql.variables', DatabasePayloads::mysqlVariables(), ResultState::Fresh, collectedAt: Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 3000),
        ]);

        $information = self::plain(self::cards(self::detail()->sections(self::connection($settings), [], Snapshots::NOW)))['information'][2];

        self::assertSame('2025-10-09 09:03 UTC', $information['Server time']);
    }

    public function testWhatIsShownIsEscapedByTheTemplatesNotHere(): void
    {
        $queries = ['queries' => [['text' => '<script>alert(1)</script>', 'executions' => 1, 'average_ms' => 1, 'max_ms' => 1, 'total_ms' => 1]]];
        $snapshot = self::snapshot(['mysql.slow_queries' => $queries]);

        $sections = self::detail()->sections(new InstanceState('main', '"><b>', null, $snapshot), [], Snapshots::NOW);

        self::assertSame('Database · "><b>', self::cards($sections)['database'][0]);
        $table = $sections[5];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame('<script>alert(1)</script>', $table->rows[0]->cells['query']->text);
    }

    private static function detail(): MysqlDetail
    {
        return new MysqlDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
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

    private static function connection(ComponentSnapshot $snapshot, ?Server $server = null): InstanceState
    {
        return new InstanceState(null, 'shop', null, $snapshot, $server);
    }
}
