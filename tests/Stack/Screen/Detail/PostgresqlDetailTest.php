<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\PostgresqlDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\Delta;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\DatabasePayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class PostgresqlDetailTest extends TestCase
{
    use DescribesSections;

    private const FIRST = 'cards: version, information, config, uptime, database';
    private const SECTIONS = [self::FIRST, 'cards: connections', 'Blocked sessions', 'cards: transactions', 'cards: cache, tables', 'Slowest queries'];
    private const LIMITED = 'notice: This role cannot read the sessions of other roles';

    public function testADatabaseShowsItsSectionsInOrder(): void
    {
        $snapshot = self::snapshot();

        $sections = self::detail()->sections(self::connection($snapshot, new Server('db1:5432', 'db1:5432')), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(self::SECTIONS, self::titles($sections));
        self::assertSame([
            'version' => ['Version', ['Active support {ok}'], ['Version' => '17.2', 'Active support' => 'until 8 Nov 2029', 'Security fixes' => 'until 8 Nov 2029']],
            'information' => ['PostgreSQL information', [], ['Address' => 'db1:5432', 'Server time' => '28 May, 20:26 UTC', 'Time zone' => 'Etc/UTC']],
            'config' => ['Config', [], [
                'shared_buffers' => '128 MB',
                'effective_cache_size' => '4 GB',
                'work_mem' => '4 MB',
                'maintenance_work_mem' => '64 MB',
                'max_connections' => '100',
                'wal_level' => 'replica',
                'max_wal_size' => '1 GB',
                'checkpoint_completion_target' => '0.9',
                'random_page_cost' => '4',
                'effective_io_concurrency' => '1',
                'autovacuum' => 'on {ok}',
                'autovacuum_vacuum_scale_factor' => '0.2',
                'track_counts' => 'on {ok}',
                'log_min_duration_statement' => '1,000 ms',
            ]],
            'uptime' => ['Uptime', [], ['Uptime' => '3 d 2 h', 'Started' => '25 May, 18:26 UTC']],
            'database' => ['Database · shop', [], ['Size' => '80 MB', 'Data' => '40 MB', 'Indexes' => '20 MB']],
            'connections' => ['Connections', [], [
                'Connection usage' => '37 % (ok, Available capacity)',
                'Connections' => 'This database 7 | Other databases 30 | Limit 100 (ok)',
                'Active' => '2',
                'Idle' => '4',
                'Idle in a transaction' => '1 (oldest 5 min 40 s) [Warning]',
                'Blocked sessions' => '1 (longest 45 s) [Warning]',
                'Oldest transaction' => '5 min 40 s',
                'Hidden sessions' => '0',
            ]],
            'transactions' => ['Transactions', [], [
                'Transactions per second' => '—',
                'Rows written' => '—',
                'Rollbacks' => '0.1 % (120 / 125,120)',
                'Inserted' => '5,000',
                'Updated' => '2,500',
                'Deleted' => '300',
                'Temporary files' => '3 {warn} (6 MB)',
                'Deadlocks' => '1 {bad}',
            ]],
            'cache' => ['Shared buffers', [], ['Hit rate' => '99 % (ok, Optimal)', 'Misses' => '4,000', 'Disk reads' => '—']],
            'tables' => ['Tables · public', [], [
                'Tables' => '12',
                'Dead rows' => '1.5 % (4,000 / 254,000)',
                'Index scans' => '99.6 % (90,000 / 90,300)',
            ]],
        ], self::plain(self::cards($sections)));

        $hints = self::plain(self::cardHints($sections));
        self::assertSame(['every database of the server', 'every database of the server'], [$hints['connections / Connection usage'], $hints['connections / Connections']]);
        self::assertSame(['2 active · 4 idle · 1 idle in transaction', 'max_connections'], [$hints['connections / Connections / This database'], $hints['connections / Connections / Limit']]);
        self::assertSame('at the next refresh', $hints['transactions / Transactions per second']);
        self::assertSame('at the next refresh', $hints['transactions / Rows written']);
        self::assertSame('since the statistics were reset', $hints['transactions / Rollbacks']);
        self::assertSame('since the statistics were reset', $hints['transactions / Deadlocks']);
        self::assertSame('written by the sorts and the joins that did not fit in work_mem, since the statistics were reset', $hints['transactions / Temporary files']);
        self::assertSame('since the statistics were reset', $hints['cache / Hit rate']);
        self::assertSame('blocks read from outside shared_buffers since the statistics were reset', $hints['cache / Misses']);
        self::assertSame('the longest for 45 s', $hints['connections / Blocked sessions']);
        self::assertSame('the oldest for 5 min 40 s', $hints['connections / Idle in a transaction']);
        self::assertSame('scans of the tables that went through an index, since the statistics were reset', $hints['tables / Index scans']);
        self::assertSame('every schema included', $hints['database / Size']);
        self::assertSame('the tables of the schema, without their indexes', $hints['database / Data']);
        self::assertSame(
            ['information', 'config'],
            array_values(array_map(static fn(DetailCard $card): string => $card->key, array_filter(self::detailCards($sections), static fn(DetailCard $card): bool => $card->aside))),
            'the settings stand beside the rest, with the checks',
        );

        $blocked = $sections[2];
        self::assertInstanceOf(Table::class, $blocked);
        self::assertSame(['Session', 'Waiting for', 'Blocked by', 'State of the blocker'], array_map(static fn(Column $column): string => $column->label, $blocked->columns));
        self::assertSame([true, null], [$blocked->titled, $blocked->hint]);
        self::assertSame(['4242 | 45 s | 4100 | idle in transaction'], self::plain(self::describe([$blocked])[0][2]));

        $slowest = $sections[5];
        self::assertInstanceOf(Table::class, $slowest);
        self::assertSame(['the slowest on average since the statistics were reset', true], [$slowest->hint, $slowest->titled], 'its hint is read on hover of its title');
        self::assertSame(['Query', 'Runs', 'Average', 'Max', 'Total'], array_map(static fn(Column $column): string => $column->label, $slowest->columns));
    }

    public function testTheRatesOfTheLastSamplesSayTheirWindow(): void
    {
        $previous = ['database_stats' => [
            'xact_commit' => 124_400,
            'xact_rollback' => 0,
            'blks_hit' => 336_000,
            'blks_read' => 3_880,
            'tup_inserted' => 4_400,
            'tup_updated' => 2_200,
            'tup_deleted' => 0,
        ]];
        $snapshot = self::snapshot(deltas: ['postgresql' => Snapshots::delta($previous, DatabasePayloads::postgresqlActivity())]);

        $sections = self::detail()->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW);
        $cards = self::plain(self::cards($sections));
        $hints = self::plain(self::cardHints($sections));

        self::assertSame(['12.0 tx/s', '16.6 % (120 / 720) [High rollback rate]', '20.0 rows/s'], [$cards['transactions'][2]['Transactions per second'], $cards['transactions'][2]['Rollbacks'], $cards['transactions'][2]['Rows written']]);
        self::assertSame(['99.8 % (ok, Optimal)', '120', '2.0 blocks/s'], [$cards['cache'][2]['Hit rate'], $cards['cache'][2]['Misses'], $cards['cache'][2]['Disk reads']]);
        foreach (['transactions / Transactions per second', 'transactions / Rollbacks', 'transactions / Rows written', 'cache / Hit rate', 'cache / Disk reads'] as $key) {
            self::assertSame('over the last 60 s', $hints[$key], $key);
        }
        self::assertSame('blocks read from outside shared_buffers over the last 60 s', $hints['cache / Misses']);
    }

    public function testAGaugeWhoseCheckIsIgnoredIsOnlyAnInformation(): void
    {
        $previous = ['database_stats' => ['xact_commit' => 124_400, 'xact_rollback' => 0, 'blks_hit' => 336_000, 'blks_read' => 3_880]];
        $snapshot = self::snapshot(deltas: ['postgresql' => Snapshots::delta($previous, DatabasePayloads::postgresqlActivity())]);
        $checks = new StackChecks(['postgresql.rollbacks', 'postgresql.cache_hit_rate', 'postgresql.autovacuum_off'], false, new MockClock('@' . Snapshots::NOW));

        $cards = self::plain(self::cards((new PostgresqlDetail($checks))->sections(self::connection($snapshot), [], Snapshots::NOW)));

        self::assertSame('16.6 % (120 / 720)', $cards['transactions'][2]['Rollbacks']);
        self::assertSame('99.8 % (info)', $cards['cache'][2]['Hit rate']);
        self::assertSame(['on {neutral}', 'on {neutral}'], [$cards['config'][2]['autovacuum'], $cards['config'][2]['track_counts']]);
    }

    public function testADurationIsWrittenAsTheSentenceOfItsCheck(): void
    {
        $snapshot = self::snapshot();
        $findings = self::findings($snapshot);
        $sentences = array_column(array_map(static fn(Finding $finding): array => [$finding->id, $finding->sentence], $findings), 1, 0);

        $hints = self::cardHints(self::detail()->sections(self::connection($snapshot), $findings, Snapshots::NOW));

        self::assertStringEndsWith(substr((string) $hints['connections / Idle in a transaction'], strlen('the oldest ')), $sentences['postgresql.idle_in_transaction']);
        self::assertStringEndsWith(substr((string) $hints['connections / Blocked sessions'], strlen('the longest ')), $sentences['postgresql.blocked_sessions']);
    }

    public function testARaisedCheckGivesItsToneToItsGaugeAndItsMarkToItsFigure(): void
    {
        $activity = ['server_connections' => 96] + DatabasePayloads::postgresqlActivity();
        $database = DatabasePayloads::postgresqlDatabase();
        $database['tables'] = ['dead_tuples' => 30_000, 'live_tuples' => 70_000] + $database['tables'];
        $snapshot = self::snapshot([
            'postgresql' => $activity,
            'postgresql.database' => $database,
            'postgresql.settings' => ['autovacuum' => 'off', 'server_version' => '13.18 (Debian 13.18-1.pgdg120+1)'] + DatabasePayloads::postgresqlSettings(),
        ]);

        $findings = self::findings($snapshot);
        $cards = self::plain(self::cards(self::detail()->sections(self::connection($snapshot), $findings, Snapshots::NOW)));

        self::assertSame('96 % (bad, Connection limit risk)', $cards['connections'][2]['Connection usage']);
        self::assertSame('This database 7 | Other databases 89 | Limit 100 (bad)', $cards['connections'][2]['Connections']);
        self::assertSame('30 % (30,000 / 100,000) [Warning]', $cards['tables'][2]['Dead rows']);
        self::assertSame(['off [Critical]', 'on {ok}'], [$cards['config'][2]['autovacuum'], $cards['config'][2]['track_counts']]);
        self::assertContains('postgresql.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertSame(['Version', ['End of life {bad}'], ['Version' => '13.18 (Debian 13.18-1.pgdg120+1)', 'Active support' => 'ended 13 Nov 2025', 'Security fixes' => 'ended 13 Nov 2025']], $cards['version']);
    }

    public function testConnectionsWithoutAKnownLimitShowTheirCountWithoutAShare(): void
    {
        $settings = DatabasePayloads::postgresqlSettings();
        unset($settings['max_connections']);
        $sections = self::detail()->sections(self::connection(self::snapshot(['postgresql.settings' => $settings])), [], Snapshots::NOW);

        $connections = self::plain(self::cards($sections))['connections'][2];

        self::assertSame(['— (info)', '37', '7'], [$connections['Connection usage'], $connections['Open'], $connections['This database']]);
        self::assertArrayNotHasKey('Connections', $connections, 'no bar without a limit');
        self::assertSame('every database of the server, connection limit unknown', self::cardHints($sections)['connections / Connection usage']);
        self::assertSame('2 active · 4 idle · 1 idle in transaction', self::plain(self::cardHints($sections))['connections / This database']);
    }

    public function testALogOfEveryStatementOrOfNoneIsWrittenAsSuch(): void
    {
        $off = self::plain(self::cards(self::detail()->sections(self::connection(self::snapshot(['postgresql.settings' => ['log_min_duration_statement' => '-1'] + DatabasePayloads::postgresqlSettings()])), [], Snapshots::NOW)));
        $all = self::plain(self::cards(self::detail()->sections(self::connection(self::snapshot(['postgresql.settings' => ['log_min_duration_statement' => '0'] + DatabasePayloads::postgresqlSettings()])), [], Snapshots::NOW)));

        self::assertSame('off {warn}', $off['config'][2]['log_min_duration_statement']);
        self::assertSame('0 ms', $all['config'][2]['log_min_duration_statement']);
    }

    public function testTheBlockedSessionsTableHoldsNoQueryText(): void
    {
        $activity = DatabasePayloads::postgresqlActivity();
        $activity['sessions']['blocked_queries'] = [[
            'blocked_pid' => 4242,
            'wait_seconds' => 45,
            'blocked_query_sample' => "UPDATE account SET password = 's3cret' WHERE id = 7",
            'blocking_pid' => 4100,
            'blocking_query_sample' => "UPDATE account SET email = 'jane@example.com' WHERE id = 7",
            'blocking_state' => 'idle in transaction',
        ]];
        $snapshot = self::snapshot(['postgresql' => $activity]);

        $sections = self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW);
        $table = $sections[2];

        self::assertInstanceOf(Table::class, $table);
        self::assertSame(['pid', 'wait', 'blocking_pid', 'blocking_state'], array_map(static fn(Column $column): string => $column->id, $table->columns));
        $shown = serialize($sections);
        self::assertStringNotContainsString('s3cret', $shown);
        self::assertStringNotContainsString('jane@example.com', $shown);
        self::assertStringNotContainsString('UPDATE', $shown);
    }

    public function testASessionWaitingForTwoOthersIsCountedOnce(): void
    {
        $activity = DatabasePayloads::postgresqlActivity();
        $activity['sessions']['blocked_queries'][] = ['blocked_pid' => 4242, 'wait_seconds' => 45, 'blocking_pid' => 4101, 'blocking_state' => 'active'];
        $snapshot = self::snapshot(['postgresql' => $activity]);

        $sections = self::detail()->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame('1 (longest 45 s) [Warning]', self::plain(self::cards($sections))['connections'][2]['Blocked sessions']);
        self::assertCount(2, self::describe([$sections[2]])[0][2], 'a row for each session it waits for');
    }

    public function testWithoutBlockedSessionTheTableIsNotRendered(): void
    {
        $activity = DatabasePayloads::postgresqlActivity();
        $activity['sessions'] = ['blocked_count' => 0, 'blocked_queries' => []] + $activity['sessions'];
        $limited = $activity;
        $limited['hidden_sessions'] = 2;

        $empty = self::detail()->sections(self::connection(self::snapshot(['postgresql' => $activity])), [], Snapshots::NOW);
        $unseen = self::detail()->sections(self::connection(self::snapshot(['postgresql' => $limited])), [], Snapshots::NOW);
        $withoutTable = array_values(array_diff(self::SECTIONS, ['Blocked sessions']));

        self::assertSame($withoutTable, self::titles($empty));
        self::assertSame('0', self::cards($empty)['connections'][2]['Blocked sessions']);
        self::assertSame([self::FIRST, self::LIMITED, ...array_slice($withoutTable, 1)], self::titles($unseen));
    }

    public function testALimitedRoleIsToldAboveTheConnections(): void
    {
        $activity = DatabasePayloads::postgresqlActivity();
        $activity['connections']['unknown'] = 4;
        $activity['hidden_sessions'] = 4;
        $snapshot = self::snapshot(['postgresql' => $activity]);

        $sections = self::detail()->sections(self::connection($snapshot), self::findings($snapshot), Snapshots::NOW);
        $cards = self::plain(self::cards($sections));

        self::assertSame([self::FIRST, self::LIMITED, ...array_slice(self::SECTIONS, 1)], self::titles($sections));
        self::assertSame(
            ['notice', 'info', 'This role cannot read the sessions of other roles', 'PostgreSQL counts the 4 sessions of other roles in this database, but hides their state, their transaction and their waits from it: the oldest transaction, the sessions idle in a transaction and the waits below only cover the sessions it can read. Grant it the pg_monitor role to see them all.'],
            self::describe([$sections[1]])[0],
        );
        self::assertSame(
            ['1 (longest 45 s) [Warning]', '5 min 40 s', '1 (oldest 5 min 40 s) [Warning]'],
            [$cards['connections'][2]['Blocked sessions'], $cards['connections'][2]['Oldest transaction'], $cards['connections'][2]['Idle in a transaction']],
            'the checks are judged on the sessions it can read',
        );
        self::assertSame('4 [Info]', $cards['connections'][2]['Hidden sessions'], 'its check marks the hidden sessions');

        $activity['hidden_sessions'] = 1;
        $one = self::describe([self::detail()->sections(self::connection(self::snapshot(['postgresql' => $activity])), [], Snapshots::NOW)[1]])[0];

        self::assertStringStartsWith('PostgreSQL counts the 1 session of another role in this database, but hides its state, its transaction and its waits from it:', $one[3]);
        self::assertNotContains(self::LIMITED, self::titles(self::detail()->sections(self::connection(self::snapshot()), [], Snapshots::NOW)));
    }

    public function testWhatALimitedRoleReadsOnlyCoversTheSessionsItCanRead(): void
    {
        $activity = DatabasePayloads::postgresqlActivity();
        $activity['connections']['unknown'] = 4;
        $activity['hidden_sessions'] = 4;
        $activity['sessions']['oldest_transaction_seconds'] = 0;

        $limited = self::plain(self::cardHints(self::detail()->sections(self::connection(self::snapshot(['postgresql' => $activity])), [], Snapshots::NOW)));
        $full = self::plain(self::cardHints(self::detail()->sections(self::connection(self::snapshot()), [], Snapshots::NOW)));

        self::assertSame('among the sessions this role can read', $limited['connections / Oldest transaction']);
        self::assertSame('the oldest for 5 min 40 s, among the sessions this role can read', $limited['connections / Idle in a transaction']);
        self::assertSame('the longest for 45 s, among the sessions this role can read', $limited['connections / Blocked sessions']);
        self::assertSame('2 active · 4 idle · 1 idle in transaction · 4 unknown to this role', $limited['connections / Connections / This database']);
        self::assertSame(['among the sessions this role can read', 'among the sessions this role can read'], [$limited['connections / Active'], $limited['connections / Idle']]);

        self::assertNull($full['connections / Oldest transaction']);
        self::assertSame('the oldest for 5 min 40 s', $full['connections / Idle in a transaction']);
        self::assertSame('the longest for 45 s', $full['connections / Blocked sessions']);
        self::assertSame('2 active · 4 idle · 1 idle in transaction', $full['connections / Connections / This database']);
        self::assertNull($full['connections / Active']);

        $activity['sessions']['oldest_idle_in_transaction_seconds'] = null;
        $activity['sessions']['idle_in_transaction_count'] = 0;
        $none = self::cardHints(self::detail()->sections(self::connection(self::snapshot(['postgresql' => $activity])), [], Snapshots::NOW));

        self::assertSame('among the sessions this role can read', $none['connections / Idle in a transaction']);
    }

    public function testDeadRowsOfAnEmptySchemaHaveNoCount(): void
    {
        $database = DatabasePayloads::postgresqlDatabase();
        $database['tables'] = ['dead_tuples' => 0, 'live_tuples' => 0] + $database['tables'];

        $sections = self::detail()->sections(self::connection(self::snapshot(['postgresql.database' => $database])), [], Snapshots::NOW);

        self::assertSame('—', self::cards($sections)['tables'][2]['Dead rows']);
        self::assertNull(self::cardHints($sections)['tables / Dead rows']);
        self::assertSame('99.6 % (90,000 / 90,300)', self::plain(self::cards($sections))['tables'][2]['Index scans']);
    }

    public function testWithoutTheExtensionTheSlowestQueriesAreLeftOutAndTheirCheckSaysWhy(): void
    {
        $reason = 'pg_stat_statements is not installed in this database: run CREATE EXTENSION pg_stat_statements.';
        $snapshot = self::snapshot(results: [new CollectorResult('postgresql.slow_queries', [], ResultState::Failed, $reason, expiresAt: Snapshots::NOW + 600, failure: FailureKind::MissingPrerequisite)]);

        $sections = self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW);

        self::assertSame(array_slice(self::SECTIONS, 0, 5), self::titles($sections), 'neither table nor notice');
        self::assertSame(
            ['The slowest queries could not be read', $reason],
            array_column(array_map(static fn(Finding $finding): array => [$finding->id, [$finding->headline, $finding->cause]], self::findings($snapshot)), 1, 0)['postgresql.slow_queries.failed'],
        );
    }

    public function testATableWithoutAStatementIsNotRendered(): void
    {
        $snapshot = self::snapshot(['postgresql.slow_queries' => ['queries' => [], 'hidden' => 0]]);

        self::assertSame(array_slice(self::SECTIONS, 0, 5), self::titles(self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW)));
    }

    public function testStatementsHiddenFromTheRoleAreToldByANoticeInsteadOfAnEmptyList(): void
    {
        $hidden = self::snapshot(['postgresql.slow_queries' => ['queries' => [], 'hidden' => 3]]);

        $last = self::detail()->sections(self::connection($hidden), [], Snapshots::NOW)[5];

        self::assertInstanceOf(Notice::class, $last);
        self::assertSame(['info', 'This role cannot see the statements of the other roles'], [$last->tone, $last->title]);
        self::assertStringNotContainsString('pg_stat_statements', $last->title);
        self::assertStringContainsString('pg_read_all_stats', $last->text);
        self::assertStringContainsString('pg_monitor', $last->text);
        self::assertStringStartsWith('3 of the slowest statements read belong to other roles and are hidden from this role, as pg_stat_statements', $last->text);

        $one = self::detail()->sections(self::connection(self::snapshot(['postgresql.slow_queries' => ['queries' => [], 'hidden' => 1]])), [], Snapshots::NOW)[5];

        self::assertInstanceOf(Notice::class, $one);
        self::assertStringStartsWith('1 of the slowest statements read belongs to another role and is hidden from this role, as pg_stat_statements', $one->text);

        $some = self::snapshot(['postgresql.slow_queries' => ['hidden' => 2] + DatabasePayloads::postgresqlSlowQueries()]);
        $table = self::detail()->sections(self::connection($some), [], Snapshots::NOW)[5];

        self::assertInstanceOf(Table::class, $table);
        self::assertCount(1, $table->rows);
        self::assertSame('the slowest on average since the statistics were reset; 2 of the slowest statements read are hidden from this role', $table->hint);

        $oneOfSome = self::snapshot(['postgresql.slow_queries' => ['hidden' => 1] + DatabasePayloads::postgresqlSlowQueries()]);
        $table = self::detail()->sections(self::connection($oneOfSome), [], Snapshots::NOW)[5];

        self::assertInstanceOf(Table::class, $table);
        self::assertSame('the slowest on average since the statistics were reset; 1 of the slowest statements read is hidden from this role', $table->hint);
    }

    public function testTheSlowSectionsWaitForTheirCollectors(): void
    {
        $snapshot = self::snapshot(states: ['postgresql.database' => ResultState::Pending, 'postgresql.slow_queries' => ResultState::Busy]);

        $waiting = ['cards: version, information, config, uptime', 'cards: connections', 'Blocked sessions', 'cards: transactions', 'cards: cache'];

        self::assertSame([...$waiting, 'reading', 'reading'], self::titles(self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW)));
        self::assertSame($waiting, self::titles(self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW, false)));
    }

    public function testAnUnreadableSectionLeavesTheRestAndItsReasonToItsCheck(): void
    {
        $snapshot = self::snapshot(states: ['postgresql.settings' => ResultState::Failed, 'postgresql.database' => ResultState::Failed]);

        $titles = self::titles(self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW));
        $failures = array_values(array_filter(self::findings($snapshot), static fn(Finding $finding): bool => str_ends_with($finding->id, '.failed')));

        self::assertSame(['cards: uptime', 'cards: connections', 'Blocked sessions', 'cards: transactions', 'cards: cache', 'Slowest queries'], $titles, 'neither card nor notice');
        self::assertSame(
            [
                ['postgresql.database.failed', 'Info', 'The tables of the database could not be read', Snapshots::FAILURE],
                ['postgresql.settings.failed', 'Info', 'The PostgreSQL settings could not be read', Snapshots::FAILURE],
            ],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], $failures),
        );
    }

    public function testOutdatedTablesSayTheirAgeOnTheirCard(): void
    {
        $snapshot = self::snapshot(states: ['postgresql.database' => ResultState::Stale]);

        $sections = self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW);

        self::assertSame(self::SECTIONS, self::titles($sections));
        $age = ['read ' . self::nb('1 h') . ' ago', null, null];
        self::assertSame(['database' => $age, 'tables' => $age], self::ages($sections), 'each card of that read, in the row it shares');
    }

    public function testItsCountsAreWrittenLikeThoseOfATable(): void
    {
        $activity = DatabasePayloads::postgresqlActivity();
        $activity['server_connections'] = 1_024;
        $activity['connections'] = ['active' => 1_200, 'unknown' => 1_500];
        $activity['hidden_sessions'] = 1_500;
        $activity['database_stats']['numbackends'] = 2_700;
        $activity['database_stats']['temp_files'] = 12_345;
        $database = DatabasePayloads::postgresqlDatabase();
        $database['tables']['dead_tuples'] = 1_793;
        $database['tables']['live_tuples'] = 219_636;
        $snapshot = self::snapshot([
            'postgresql' => $activity,
            'postgresql.settings' => ['max_connections' => '2000'] + DatabasePayloads::postgresqlSettings(),
            'postgresql.database' => $database,
            'postgresql.slow_queries' => ['hidden' => 24] + DatabasePayloads::postgresqlSlowQueries(),
        ]);

        $sections = self::detail()->sections(self::connection($snapshot), [], Snapshots::NOW);
        $cards = self::plain(self::cards($sections));
        $hints = self::plain(self::cardHints($sections));
        $notice = $sections[1];
        $slowest = $sections[6];

        self::assertSame('51.2 % (ok, Available capacity)', $cards['connections'][2]['Connection usage']);
        self::assertSame('This database 2,700 | Other databases 0 | Limit 2,000 (ok)', $cards['connections'][2]['Connections'], 'a database never holds more than its server');
        self::assertSame('1,200 active · 1,500 unknown to this role', $hints['connections / Connections / This database']);
        self::assertSame('1,200', $cards['connections'][2]['Active']);
        self::assertSame('12,345 {warn} (6 MB)', $cards['transactions'][2]['Temporary files']);
        self::assertSame(['2,000', '1,500'], [$cards['config'][2]['max_connections'], $cards['connections'][2]['Hidden sessions']]);
        self::assertSame('0.8 % (1,793 / 221,429)', $cards['tables'][2]['Dead rows']);
        self::assertInstanceOf(Notice::class, $notice);
        self::assertStringStartsWith('PostgreSQL counts the 1,500 sessions of other roles in this database', $notice->text);
        self::assertInstanceOf(Table::class, $slowest);
        self::assertSame('the slowest on average since the statistics were reset; 24 of the slowest statements read are hidden from this role', $slowest->hint);
    }

    public function testARateWithoutSecondSampleIsOnlyPromisedWhileTheServerAnswers(): void
    {
        $dead = self::snapshot(results: [
            new CollectorResult('postgresql', DatabasePayloads::postgresqlActivity(), ResultState::Stale, 'Nothing answers on db1:5432.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]);

        $hints = self::cardHints(self::detail()->sections(self::connection($dead), [], Snapshots::NOW));

        self::assertNull($hints['transactions / Transactions per second']);
        self::assertNull($hints['transactions / Rows written']);
        self::assertNull($hints['cache / Disk reads']);
        self::assertSame('since the statistics were reset', $hints['cache / Hit rate']);
    }

    public function testAnUnreachableServerIsLeftToItsCheckAndToTheHeadOfThePage(): void
    {
        $unreachable = static fn(string $name): CollectorResult => new CollectorResult($name, [], ResultState::Failed, 'Nothing answers on db1:5432.', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable);
        $stale = static fn(string $name, array $data): CollectorResult => new CollectorResult($name, $data, ResultState::Stale, 'Nothing answers on db1:5432.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable);
        $dead = new ComponentSnapshot(Component::Postgresql, [
            'postgresql' => $unreachable('postgresql'),
            'postgresql.settings' => $unreachable('postgresql.settings'),
            'postgresql.database' => $unreachable('postgresql.database'),
            'postgresql.slow_queries' => $unreachable('postgresql.slow_queries'),
        ]);
        $read = new ComponentSnapshot(Component::Postgresql, [
            'postgresql' => $stale('postgresql', DatabasePayloads::postgresqlActivity()),
            'postgresql.settings' => $stale('postgresql.settings', DatabasePayloads::postgresqlSettings()),
            'postgresql.database' => $stale('postgresql.database', DatabasePayloads::postgresqlDatabase()),
            'postgresql.slow_queries' => $unreachable('postgresql.slow_queries'),
        ]);

        self::assertSame([], self::detail()->sections(self::connection($dead), [], Snapshots::NOW));

        $sections = self::detail()->sections(self::connection($read), [], Snapshots::NOW);

        self::assertSame(array_slice(self::SECTIONS, 0, 5), self::titles($sections));
        self::assertSame([], self::ages($sections), 'what is as old as its server says nothing of its own');
        self::assertSame(
            [['postgresql.failed', 'Critical', 'Nothing answers on db1:5432.']],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->cause], array_values(array_filter(self::findings($read), static fn(Finding $finding): bool => str_ends_with($finding->id, '.failed')))),
        );
        self::assertSame([], self::detail()->sections(new InstanceState('main', 'shop', 'Unknown Doctrine connection "main".', null), [], Snapshots::NOW));
    }

    public function testEverythingAServerSaysIsEscaped(): void
    {
        $activity = DatabasePayloads::postgresqlActivity();
        $activity['sessions']['blocked_queries'][0]['blocking_state'] = '<i>idle</i>';
        $snapshot = self::snapshot([
            'postgresql' => $activity,
            'postgresql.database' => DatabasePayloads::postgresqlDatabase('<b>schema</b>'),
            'postgresql.settings' => ['TimeZone' => '<u>zone</u>', 'server_version' => '17.2 (<s>build</s>)'] + DatabasePayloads::postgresqlSettings(),
            'postgresql.slow_queries' => ['queries' => [['text' => 'SELECT \'<script>alert(1)</script>\'', 'executions' => 1, 'average_ms' => 1, 'max_ms' => 1, 'total_ms' => 1]], 'hidden' => 0],
        ]);

        $html = self::render(self::detail()->sections(new InstanceState('main', '"><img src=x>', null, $snapshot), [], Snapshots::NOW));

        foreach (['<script>', '<b>schema', '<u>zone', '<i>idle', '<img src=x>', '<s>build'] as $raw) {
            self::assertStringNotContainsString($raw, $html);
        }
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;schema&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;u&gt;zone&lt;/u&gt;', $html);
        self::assertStringContainsString('&lt;i&gt;idle&lt;/i&gt;', $html);
        self::assertStringContainsString('&lt;s&gt;build&lt;/s&gt;', $html);
        self::assertStringContainsString('Database · &quot;&gt;&lt;img src=x&gt;', $html);
        self::assertStringContainsString('Tables · &lt;b&gt;schema&lt;/b&gt;', $html);
    }

    /**
     * @param list<FigureBox|Notice|Table|DetailRow> $sections
     */
    private static function render(array $sections): string
    {
        $blocks = array_map(static fn(FigureBox|Notice|Table|DetailRow $section): Block => match (true) {
            $section instanceof DetailRow => Block::detailRow($section),
            $section instanceof Table => Block::table($section),
            $section instanceof Notice => Block::notice($section),
            default => Block::figureBoxes([$section]),
        }, $sections);

        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 4) . '/templates', 'Jmonitor');
        $twig = new Environment($loader, ['autoescape' => false, 'strict_variables' => true]);
        $twig->addExtension(new JmonitorExtension());

        return implode('', array_map(
            static fn(Block $block): string => $twig->render('@Jmonitor/dashboard/block/' . $block->type . '.html.twig', ['block' => $block, 'in_modal' => false]),
            $blocks,
        ));
    }

    /**
     * @param array<string, array<string, mixed>> $data     replaces the payload of these collectors
     * @param array<string, ResultState>          $states
     * @param array<string, Delta>                $deltas
     * @param list<CollectorResult>               $results  replace the results of their collectors
     */
    private static function snapshot(array $data = [], array $states = [], array $deltas = [], array $results = []): ComponentSnapshot
    {
        $snapshot = Snapshots::of(Component::Postgresql, $data + [
            'postgresql' => DatabasePayloads::postgresqlActivity(),
            'postgresql.settings' => [
                'TimeZone' => 'Etc/UTC',
                'maintenance_work_mem' => 67_108_864,
                'wal_level' => 'replica',
                'max_wal_size' => 1_073_741_824,
                'checkpoint_completion_target' => '0.9',
                'random_page_cost' => '4',
                'effective_io_concurrency' => '1',
                'autovacuum_vacuum_scale_factor' => '0.2',
                'log_min_duration_statement' => '1000',
            ] + DatabasePayloads::postgresqlSettings(),
            'postgresql.database' => DatabasePayloads::postgresqlDatabase(),
            'postgresql.slow_queries' => DatabasePayloads::postgresqlSlowQueries(),
            'eol.postgresql' => ['cycles' => [
                '17' => ['eol' => '2029-11-08', 'support' => '2029-11-08'],
                '13' => ['eol' => '2025-11-13', 'support' => '2025-11-13'],
            ]],
        ], $states, $deltas);

        foreach ($results as $result) {
            $snapshot = new ComponentSnapshot(Component::Postgresql, [...$snapshot->results, $result->name => $result]);
        }

        return $snapshot;
    }

    private static function detail(): PostgresqlDetail
    {
        return new PostgresqlDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }

    private static function connection(ComponentSnapshot $snapshot, ?Server $server = null): InstanceState
    {
        return new InstanceState('main', 'shop', null, $snapshot, $server);
    }
}
