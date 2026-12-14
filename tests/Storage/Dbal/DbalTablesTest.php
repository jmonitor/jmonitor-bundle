<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Storage\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Jmonitor\JmonitorBundle\Aggregation\Aggregate;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalStorage;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalTables;
use Jmonitor\JmonitorBundle\Storage\Dbal\SchemaAssetFilter;
use Jmonitor\JmonitorBundle\Storage\TableUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DbalTablesTest extends TestCase
{
    /** @return array<string, array{Connection}> */
    public static function connections(): array
    {
        return ConnectionProvider::all();
    }

    #[DataProvider('connections')]
    public function testTablesNotCreatedYetAreLeftOut(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);

        static::assertSame([], (new DbalTables($connection))->usage());
    }

    #[DataProvider('connections')]
    public function testEachTableTellsItsRowsAndItsRoomWhateverTheFilterOfTheSchema(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);
        $this->store($connection, 30);
        $this->analyse($connection);
        $configuration = $connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(new SchemaAssetFilter());

        try {
            $usage = (new DbalTables($connection))->usage();
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }

        static::assertSame(['jmonitor_aggregates', 'jmonitor_keys'], array_map(static fn(TableUsage $table): string => $table->name, $usage));
        $platform = $connection->getDatabasePlatform();
        $estimated = $platform instanceof AbstractMySQLPlatform || $platform instanceof PostgreSQLPlatform;
        static::assertSame([$estimated, $estimated], array_map(static fn(TableUsage $table): bool => $table->estimated, $usage));
        static::assertSame([30, 31], array_map(static fn(TableUsage $table): int => $table->rows, $usage));
        foreach ($usage as $table) {
            static::assertTrue($table->bytes === null || $table->bytes > 0, $table->name);
        }
    }

    #[DataProvider('connections')]
    public function testClearingKeepsTheVersionOfTheSchema(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);
        $this->store($connection, 30);

        static::assertTrue((new DbalTables($connection))->clear(), 'a user that may create the tables may truncate them');

        static::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM jmonitor_aggregates'));
        static::assertSame(['schema'], array_map('trim', $connection->fetchFirstColumn('SELECT key_hash FROM jmonitor_keys')));
        $this->store($connection, 2);
        static::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM jmonitor_aggregates'));
    }

    #[DataProvider('connections')]
    public function testAClearedTableTellsNoRow(Connection $connection): void
    {
        ConnectionProvider::dropTables($connection);
        $this->store($connection, 30);
        $this->analyse($connection);
        $tables = new DbalTables($connection);

        $tables->clear();
        $usage = $tables->usage();

        static::assertSame([0, 1], array_map(static fn(TableUsage $table): int => $table->rows, $usage));
    }

    public function testPostgresqlAndMysqlWithAFilePerTableGiveTheRoomBack(): void
    {
        foreach (ConnectionProvider::all() as $name => [$connection]) {
            $platform = $connection->getDatabasePlatform();
            $expected = $platform instanceof PostgreSQLPlatform || $platform instanceof AbstractMySQLPlatform;

            static::assertSame($expected, (new DbalTables($connection))->freesSpace(), $name);
        }
    }

    private function store(Connection $connection, int $keys): void
    {
        $aggregates = [];
        for ($i = 0; $i < $keys; ++$i) {
            $aggregates[] = new Aggregate(Period::OneHour, 1700000040, Metric::REQUEST_DURATION, 'GET route_' . $i, 1, 10.0, 10.0);
        }

        (new DbalStorage($connection, 604800))->store($aggregates, 1700000100);
    }

    private function analyse(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $connection->fetchAllAssociative('ANALYZE TABLE jmonitor_aggregates, jmonitor_keys');
        } elseif ($platform instanceof PostgreSQLPlatform) {
            $connection->executeStatement('ANALYZE jmonitor_aggregates, jmonitor_keys');
        }
    }
}
