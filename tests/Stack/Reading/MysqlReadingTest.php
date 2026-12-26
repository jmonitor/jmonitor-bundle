<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Reading;

use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Metric\RateSource;
use Jmonitor\JmonitorBundle\Stack\Metric\SupportStatus;
use Jmonitor\JmonitorBundle\Stack\Reading\MysqlReading;
use Jmonitor\JmonitorBundle\Stack\Reading\MysqlSlowQuery;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\Delta;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\DatabasePayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MysqlReadingTest extends TestCase
{
    private const PREVIOUS = [
        'Questions' => '1000',
        'Innodb_data_reads' => '500',
        'Innodb_data_writes' => '200',
        'Innodb_buffer_pool_read_requests' => '100000',
        'Innodb_buffer_pool_reads' => '1000',
        'Created_tmp_disk_tables' => '0',
        'Created_tmp_tables' => '50',
        'Threads_created' => '5',
        'Connections' => '1000',
        'Table_locks_waited' => '2',
        'Table_locks_immediate' => '998',
    ];

    public function testValuesOfACompleteSnapshot(): void
    {
        $reading = MysqlReading::of(self::snapshot(delta: Snapshots::delta(self::PREVIOUS, DatabasePayloads::mysqlStatus(), 10)), self::today());

        self::assertSame('MySQL', $reading->product);
        self::assertSame('8.4.0', $reading->version);
        self::assertSame('MySQL Community Server - GPL', $reading->versionComment);
        self::assertSame(SupportStatus::Active, $reading->support);
        self::assertSame(86_400, $reading->uptime);
        self::assertSame('SYSTEM', $reading->timeZone);
        self::assertSame('UTC', $reading->systemTimeZone);

        self::assertSame(30, $reading->connections);
        self::assertSame(100, $reading->maxConnections);
        self::assertSame(30.0, $reading->connectionsPercent);
        self::assertSame(45, $reading->maxUsedConnections);
        self::assertSame(3, $reading->running);
        self::assertSame(15.0, $reading->queriesPerSecond->value, '150 questions in 10 seconds');
        self::assertSame('q/s', $reading->queriesPerSecond->unit);

        self::assertSame(99.0, $reading->bufferPoolHitRate->value, '10 000 requests, 100 read from the disk');
        self::assertSame(RateSource::Delta, $reading->bufferPoolHitRate->source);
        self::assertSame(134_217_728, $reading->bufferPoolSize);
        self::assertSame(87.5, $reading->bufferPoolUsedPercent, '7 168 pages used out of 8 192');
        self::assertSame(5.0, $reading->innodbReadsPerSecond->value);
        self::assertSame(2.0, $reading->innodbWritesPerSecond->value);
        self::assertSame([117_440_512, 16_777_216], [$reading->bufferPoolUsed, $reading->bufferPoolFree], '1 024 free pages of 16 KB out of 8 192');
        self::assertSame([9_437_184, 3_145_728], [$reading->innodbBytesRead, $reading->innodbBytesWritten]);
        self::assertSame([900, 120, 60, 20], [$reading->selects, $reading->inserts, $reading->updates, $reading->deletes]);
        self::assertSame([2, 1], [$reading->abortedConnects, $reading->abortedClients]);

        self::assertSame(20.0, $reading->diskTemporaryTables->value, '20 on disk out of 100');
        self::assertSame(RateSource::Delta, $reading->diskTemporaryTables->source);
        self::assertSame('20 / 100', $reading->diskTemporaryTables->fraction());
        self::assertSame(1.0, $reading->tableLockWaits->value, '1 waited for 99 immediate');
        self::assertSame(100, $reading->tableLocks);

        self::assertSame(52_428_800, $reading->dataLength);
        self::assertSame(10_485_760, $reading->indexLength);
        self::assertTrue($reading->sizesCached);
        self::assertEquals([new MysqlSlowQuery('SELECT * FROM `order` WHERE `status` = ?', 120, 300, 1_200, 36_000)], $reading->slowQueries);
        self::assertTrue($reading->slowQueryLog);
        self::assertSame(1.0, $reading->longQueryTime);
        self::assertSame(12, $reading->slowQueriesSinceStart);

        self::assertSame('100', $reading->settings['max_connections'] ?? null);
        self::assertSame('utf8mb4', $reading->settings['character_set_server'] ?? null);
        self::assertArrayNotHasKey('version', $reading->settings, 'shown on its own');
        self::assertArrayNotHasKey('timestamp', $reading->settings, 'not a setting');
    }

    public function testAnEmptySnapshotGivesNulls(): void
    {
        $failed = Snapshots::of(Component::Mysql, [], [
            'mysql' => ResultState::Failed,
            'mysql.variables' => ResultState::Failed,
            'mysql.sizes' => ResultState::Failed,
            'mysql.slow_queries' => ResultState::Failed,
        ]);

        foreach ([new ComponentSnapshot(Component::Mysql, []), $failed] as $snapshot) {
            $reading = MysqlReading::of($snapshot, self::today());

            self::assertEmptyReading($reading);
            self::assertNull($reading->product);
            self::assertSame([], $reading->settings);
        }
    }

    public function testDataOfUnknownShapeGivesNullsWithoutWarning(): void
    {
        set_error_handler(static fn(int $level, string $message): never => throw new \ErrorException($message, 0, $level));

        try {
            $reading = MysqlReading::of(Snapshots::of(Component::Mysql, [
                'mysql' => ['Uptime' => 'long', 'Threads_connected' => [], 'Questions' => INF, 'Innodb_buffer_pool_read_requests' => 'many', 'Innodb_buffer_pool_pages_total' => ['8192']],
                'mysql.variables' => ['version' => ['8.4.0'], 'version_comment' => false, 'max_connections' => 'lots', 'slow_query_log' => 'perhaps', 'timestamp' => 'now', 'time_zone' => []],
                'mysql.sizes' => ['data_length' => 'big', 'index_length' => [1]],
                'mysql.slow_queries' => ['queries' => [['text' => ['SELECT 1'], 'executions' => 1], 'SELECT 2', ['text' => 'SELECT 3', 'executions' => 'twice']]],
                'eol.mysql' => ['cycles' => ['8.4' => 'ended']],
            ], deltas: ['mysql' => Snapshots::delta(['Questions' => 'x'], ['Questions' => ['y']])]), self::today());
            $notAnArray = MysqlReading::of(Snapshots::of(Component::Mysql, [
                'mysql' => ['up'],
                'mysql.variables' => ['version' => 'unknown'],
                'mysql.slow_queries' => ['queries' => 'none'],
            ]), self::today());
        } finally {
            restore_error_handler();
        }

        self::assertEmptyReading($reading);
        self::assertEmptyReading($notAnArray);
        self::assertSame(['max_connections' => 'lots', 'slow_query_log' => 'perhaps'], $reading->settings, 'as the server gives them');
    }

    public function testMariadbIsToldByItsVersion(): void
    {
        $reading = MysqlReading::of(self::snapshot(
            ['version' => '11.4.10-MariaDB-ubu2404', 'version_comment' => 'mariadb.org binary distribution'],
            ['eol.mysql' => ['cycles' => ['11.4' => ['eol' => true, 'support' => false]]], 'eol.mariadb' => ['cycles' => ['11.4' => ['eol' => '2029-05-29', 'support' => '2029-05-29']]]],
        ), self::today());

        self::assertSame('MariaDB', $reading->product);
        self::assertSame('11.4.10', $reading->version);
        self::assertSame(SupportStatus::Active, $reading->support, 'from the cycles of MariaDB');
    }

    public function testMysqlTakesItsOwnSupportDates(): void
    {
        $reading = MysqlReading::of(self::snapshot(
            ['version' => '8.0.40'],
            ['eol.mysql' => ['cycles' => ['8.0' => ['eol' => '2026-04-30', 'support' => '2023-07-18']]], 'eol.mariadb' => ['cycles' => ['8.0' => ['eol' => false, 'support' => true]]]],
        ), self::today());

        self::assertSame('MySQL', $reading->product);
        self::assertSame('8.0.40', $reading->version);
        self::assertSame(SupportStatus::Ended, $reading->support);
    }

    public function testAPerconaServerHasNoSupportStatus(): void
    {
        $cycles = ['eol.mysql' => ['cycles' => ['8.0' => ['eol' => '2026-04-30', 'support' => '2023-07-18']]]];

        $percona = MysqlReading::of(self::snapshot(['version' => '8.0.36-28', 'version_comment' => 'Percona Server (GPL), Release 28, Revision 47601f19'], $cycles), self::today());
        $tidb = MysqlReading::of(self::snapshot(['version' => '8.0.11-TiDB-v7.5.1', 'version_comment' => 'TiDB Server (Apache License 2.0) Community Edition, MySQL 8.0 compatible'], $cycles), self::today());

        self::assertSame('8.0.36', $percona->version);
        self::assertNull($percona->support, 'its own release cycles');
        self::assertSame('8.0.11', $tidb->version);
        self::assertNull($tidb->support);

        $aurora = MysqlReading::of(self::snapshot(['version' => '8.0.mysql_aurora.3.05.2', 'version_comment' => 'MySQL Community Server (GPL)'], $cycles), self::today());
        $toldByItsComment = MysqlReading::of(self::snapshot(['version' => '8.0.39', 'version_comment' => 'Source distribution, Aurora MySQL'], $cycles), self::today());

        self::assertSame('8.0', $aurora->version);
        self::assertNull($aurora->support);
        self::assertSame('8.0.39', $toldByItsComment->version);
        self::assertNull($toldByItsComment->support);
    }

    #[DataProvider('buildNumbers')]
    public function testAPerconaServerThatDoesNotSayItsNameIsToldByItsBuildNumber(string $version, string $comment, ?SupportStatus $support): void
    {
        $ended = ['eol' => '2020-04-30', 'support' => '2020-04-30'];
        $reading = MysqlReading::of(self::snapshot(
            ['version' => $version, 'version_comment' => $comment],
            ['eol.mysql' => ['cycles' => ['5.5' => $ended, '5.7' => $ended, '8.0' => $ended, '8.4' => $ended]]],
        ), self::today());

        self::assertSame($support, $reading->support);
    }

    /** @return iterable<string, array{string, string, ?SupportStatus}> */
    public static function buildNumbers(): iterable
    {
        yield 'Percona Server built by a host' => ['8.4.10-10', 'Exherbo', null];
        yield 'with its logs on' => ['5.7.44-48-log', 'Source distribution', null];
        yield 'a cluster' => ['8.0.36-28.1', 'Source distribution', null];
        yield 'MySQL' => ['8.4.10', 'MySQL Community Server - GPL', SupportStatus::Ended];
        yield 'MySQL with its logs on' => ['5.7.44-log', 'MySQL Community Server (GPL)', SupportStatus::Ended];
        yield 'MySQL of Ubuntu' => ['8.0.36-0ubuntu0.22.04.1', '(Ubuntu)', SupportStatus::Ended];
        yield 'MySQL of Debian' => ['8.0.46-1', '(Debian)', SupportStatus::Ended];
        yield 'MySQL of an older Debian' => ['5.5.62-0+deb8u1', '(Debian)', SupportStatus::Ended];
        yield 'MySQL dated by a host' => ['5.7.18-20170830-log', 'Source distribution', SupportStatus::Ended];
    }

    public function testWithoutASecondReadingTheRatesWait(): void
    {
        $reading = MysqlReading::of(self::snapshot(), self::today());

        self::assertTrue($reading->queriesPerSecond->isPending());
        self::assertTrue($reading->innodbReadsPerSecond->isPending());
        self::assertTrue($reading->innodbWritesPerSecond->isPending());
        self::assertNull($reading->tableLocks);
        self::assertSame(99.0, $reading->bufferPoolHitRate->value);
        self::assertSame('since the server started', $reading->bufferPoolHitRate->hint());
        self::assertSame(13.33, $reading->diskTemporaryTables->value);
        self::assertSame('since the server started', $reading->diskTemporaryTables->hint());
        self::assertSame(0.27, $reading->tableLockWaits->value, '3 waited out of 1 100');
    }

    public function testASmallVariationGivesWayToTheRateSinceTheServerStarted(): void
    {
        $window = static fn(int $requests, int $tables): MysqlReading => MysqlReading::of(self::snapshot(delta: Snapshots::delta(
            ['Innodb_buffer_pool_read_requests' => (string) (1_100_000 - $requests), 'Innodb_buffer_pool_reads' => '11000', 'Created_tmp_tables' => (string) (150 - $tables), 'Created_tmp_disk_tables' => '20'],
            DatabasePayloads::mysqlStatus(),
        )), self::today());

        $enough = $window(1_000, 100);
        $tooFew = $window(999, 99);

        self::assertSame(RateSource::Delta, $enough->bufferPoolHitRate->source);
        self::assertSame(100.0, $enough->bufferPoolHitRate->value, 'no read from the disk over the window');
        self::assertSame(RateSource::Delta, $enough->diskTemporaryTables->source);
        self::assertSame(0.0, $enough->diskTemporaryTables->value, 'none on disk over the window');

        self::assertSame(RateSource::SinceStart, $tooFew->bufferPoolHitRate->source);
        self::assertSame(99.0, $tooFew->bufferPoolHitRate->value, '1 100 000 requests, 11 000 read from the disk');
        self::assertSame('since the server started', $tooFew->bufferPoolHitRate->hint());
        self::assertSame(RateSource::SinceStart, $tooFew->diskTemporaryTables->source);
        self::assertSame(13.33, $tooFew->diskTemporaryTables->value, '20 on disk out of 150');
        self::assertSame('since the server started', $tooFew->diskTemporaryTables->hint());
    }

    public function testMoreReadsFromTheDiskThanRequestsGiveNoHitRate(): void
    {
        $justStarted = ['Uptime' => '5', 'Innodb_buffer_pool_read_requests' => '19', 'Innodb_buffer_pool_reads' => '148'] + DatabasePayloads::mysqlStatus();

        $reading = MysqlReading::of(self::snapshot(['version' => '12.3.4-MariaDB-ubu2404'], ['mysql' => $justStarted]), self::today());

        self::assertNull($reading->bufferPoolHitRate->value, 'the counters of a MariaDB 12.3 that just started');
        self::assertSame(RateSource::Pending, $reading->bufferPoolHitRate->source);
        self::assertSame('too few reads yet', $reading->bufferPoolHitRate->expected);

        $status = ['Created_tmp_disk_tables' => '101'] + DatabasePayloads::mysqlStatus();
        $window = MysqlReading::of(self::snapshot(extra: ['mysql' => $status], delta: Snapshots::delta(
            ['Innodb_buffer_pool_read_requests' => '1099000', 'Innodb_buffer_pool_reads' => '0', 'Created_tmp_tables' => '50', 'Created_tmp_disk_tables' => '0'],
            $status,
        )), self::today());

        self::assertSame(RateSource::SinceStart, $window->bufferPoolHitRate->source, '11 000 read from the disk for 1 000 requests over the window');
        self::assertSame(99.0, $window->bufferPoolHitRate->value);
        self::assertSame(RateSource::SinceStart, $window->diskTemporaryTables->source, '101 on disk out of 100 over the window');
        self::assertSame(67.33, $window->diskTemporaryTables->value);
    }

    public function testTheFreeRoomOfTheBufferPoolNeedsItsPagesAndTheirSize(): void
    {
        $free = static fn(array $status): ?int => MysqlReading::of(self::snapshot(extra: ['mysql' => $status + DatabasePayloads::mysqlStatus()]), self::today())->bufferPoolFree;
        $without = DatabasePayloads::mysqlStatus();
        unset($without['Innodb_page_size']);

        self::assertSame(0, $free(['Innodb_buffer_pool_pages_free' => '0']));
        self::assertNull($free(['Innodb_page_size' => '0']));
        self::assertNull($free(['Innodb_buffer_pool_pages_free' => '-1']));
        self::assertNull($free(['Innodb_buffer_pool_pages_free' => (string) \PHP_INT_MAX]), 'more bytes than an integer holds');
        self::assertNull(MysqlReading::of(self::snapshot(extra: ['mysql' => $without]), self::today())->bufferPoolFree);
    }

    public function testTheUsedRoomOfTheBufferPoolIsEveryPageThatIsNotFree(): void
    {
        $used = static fn(array $status): ?int => MysqlReading::of(self::snapshot(extra: ['mysql' => $status + DatabasePayloads::mysqlStatus()]), self::today())->bufferPoolUsed;
        $without = DatabasePayloads::mysqlStatus();
        unset($without['Innodb_buffer_pool_pages_total']);

        self::assertSame(134_217_728, $used(['Innodb_buffer_pool_pages_free' => '0']));
        self::assertSame(0, $used(['Innodb_buffer_pool_pages_free' => '8192']));
        self::assertSame(117_833_728, $used(['Innodb_buffer_pool_pages_free' => '1000']), 'the pages InnoDB keeps for itself count as used, as in the percentage');
        self::assertNull($used(['Innodb_buffer_pool_pages_free' => '8193']), 'more free pages than pages');
        self::assertNull($used(['Innodb_buffer_pool_pages_free' => '-1']));
        self::assertNull($used(['Innodb_page_size' => '0']));
        self::assertNull($used(['Innodb_buffer_pool_pages_total' => (string) \PHP_INT_MAX, 'Innodb_buffer_pool_pages_free' => '0']), 'more bytes than an integer holds');
        self::assertNull(MysqlReading::of(self::snapshot(extra: ['mysql' => $without]), self::today())->bufferPoolUsed);
    }

    public function testTheSizesOfMysqlEightAreCached(): void
    {
        $cached = static fn(string $version): bool => MysqlReading::of(self::snapshot(['version' => $version]), self::today())->sizesCached;

        self::assertTrue($cached('8.4.0'));
        self::assertTrue($cached('8.0.40'));
        self::assertTrue($cached('9.1.0'));
        self::assertFalse($cached('5.7.44-log'));
        self::assertFalse($cached('11.4.10-MariaDB-ubu2404'));
        self::assertFalse($cached('10.6.21-MariaDB'));
        self::assertFalse(MysqlReading::of(new ComponentSnapshot(Component::Mysql, []), self::today())->sizesCached, 'unknown version');
    }

    public function testADatabaseTheUserCannotSeeHasNoSize(): void
    {
        $reading = MysqlReading::of(self::snapshot(extra: ['mysql.sizes' => []]), self::today());

        self::assertNull($reading->dataLength);
        self::assertNull($reading->indexLength);
    }

    private static function assertEmptyReading(MysqlReading $reading): void
    {
        self::assertNull($reading->version);
        self::assertNull($reading->versionComment);
        self::assertNull($reading->support);
        self::assertNull($reading->uptime);
        self::assertNull($reading->timeZone);
        self::assertNull($reading->connections);
        self::assertNull($reading->maxConnections);
        self::assertNull($reading->connectionsPercent);
        self::assertNull($reading->maxUsedConnections);
        self::assertNull($reading->running);
        self::assertTrue($reading->queriesPerSecond->isUnavailable());
        self::assertFalse($reading->queriesPerSecond->isPending(), 'no later sample would bring it');
        self::assertTrue($reading->bufferPoolHitRate->isUnavailable());
        self::assertFalse($reading->bufferPoolHitRate->isPending(), 'no counter to wait for');
        self::assertNull($reading->bufferPoolSize);
        self::assertNull($reading->bufferPoolUsedPercent);
        self::assertTrue($reading->diskTemporaryTables->isUnavailable());
        self::assertTrue($reading->tableLockWaits->isUnavailable());
        self::assertNull($reading->tableLocks);
        self::assertNull($reading->dataLength);
        self::assertNull($reading->indexLength);
        self::assertFalse($reading->sizesCached);
        self::assertSame([], $reading->slowQueries);
        self::assertNull($reading->slowQueryLog);
        self::assertNull($reading->longQueryTime);
        self::assertNull($reading->slowQueriesSinceStart);
        self::assertSame([null, null, null, null], [$reading->selects, $reading->inserts, $reading->updates, $reading->deletes]);
        self::assertSame([null, null, null, null], [$reading->abortedClients, $reading->bufferPoolFree, $reading->innodbBytesRead, $reading->innodbBytesWritten]);
    }

    /**
     * @param array<string, mixed>                $variables replacing those of a MySQL 8.4
     * @param ?array<string, array<string, mixed>> $extra    other collectors, or replacing them; the cycles of MySQL when not given
     */
    private static function snapshot(array $variables = [], ?array $extra = null, ?Delta $delta = null): ComponentSnapshot
    {
        return Snapshots::of(
            Component::Mysql,
            ($extra ?? ['eol.mysql' => Snapshots::cycles()]) + [
                'mysql' => DatabasePayloads::mysqlStatus(),
                'mysql.variables' => array_replace(DatabasePayloads::mysqlVariables(), $variables),
                'mysql.sizes' => DatabasePayloads::mysqlSizes(),
                'mysql.slow_queries' => DatabasePayloads::mysqlSlowQueries(),
            ],
            deltas: $delta === null ? [] : ['mysql' => $delta],
        );
    }

    private static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . Snapshots::NOW);
    }
}
