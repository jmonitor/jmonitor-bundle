<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Jmonitor\JmonitorBundle\Storage\StorageTablesInterface;
use Jmonitor\JmonitorBundle\Storage\TableUsage;

final class DbalTables implements StorageTablesInterface
{
    private const NAMES = [AggregatesTable::NAME, KeysTable::NAME];

    public function __construct(private readonly Connection $connection) {}

    public function usage(): array
    {
        $platform = $this->connection->getDatabasePlatform();

        $usage = match (true) {
            $platform instanceof AbstractMySQLPlatform => $this->mysql(),
            $platform instanceof PostgreSQLPlatform => $this->postgresql(),
            default => $this->counted(),
        };

        usort($usage, static fn(TableUsage $a, TableUsage $b): int => array_search($a->name, self::NAMES, true) <=> array_search($b->name, self::NAMES, true));

        return $usage;
    }

    public function freesSpace(): bool
    {
        $platform = $this->connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof AbstractMySQLPlatform => (int) $this->connection->fetchOne('SELECT @@innodb_file_per_table') === 1,
            $platform instanceof PostgreSQLPlatform => true,
            default => false,
        };
    }

    public function clear(): bool
    {
        $truncated = true;

        try {
            $this->connection->executeStatement($this->connection->getDatabasePlatform()->getTruncateTableSQL(AggregatesTable::NAME));
        } catch (\Throwable) {
            $this->connection->executeStatement('DELETE FROM ' . AggregatesTable::NAME);
            $truncated = false;
        }

        $this->connection->executeStatement('DELETE FROM ' . KeysTable::NAME . ' WHERE key_hash <> ?', [KeysTable::VERSION_ROW]);
        $this->analyse();

        return $truncated;
    }

    /** The estimates of the rows would otherwise keep the deleted ones until the database renews them. */
    private function analyse(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        try {
            match (true) {
                $platform instanceof AbstractMySQLPlatform => $this->connection->fetchAllAssociative('ANALYZE TABLE ' . implode(', ', self::NAMES)),
                $platform instanceof PostgreSQLPlatform => $this->connection->executeStatement('ANALYZE ' . implode(', ', self::NAMES)),
                default => null,
            };
        } catch (\Throwable) {
        }
    }

    /**
     * MySQL 8 keeps what information_schema says of a table up to a day, unless told not to for the read.
     *
     * @return list<TableUsage>
     */
    private function mysql(): array
    {
        try {
            $expiry = $this->connection->fetchOne('SELECT @@SESSION.information_schema_stats_expiry');
        } catch (\Throwable) {
            $expiry = null;
        }

        $fresh = $expiry !== null && $expiry !== false && (int) $expiry !== 0;
        if ($fresh) {
            $this->connection->executeStatement('SET SESSION information_schema_stats_expiry = 0');
        }

        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT TABLE_NAME AS name, TABLE_ROWS AS row_count, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?)',
                [self::NAMES],
                [ArrayParameterType::STRING],
            );
        } finally {
            if ($fresh) {
                $this->connection->executeStatement('SET SESSION information_schema_stats_expiry = ' . (int) $expiry);
            }
        }

        return array_map(static fn(array $row): TableUsage => new TableUsage(
            (string) $row['name'],
            (int) $row['row_count'],
            true,
            $row['bytes'] === null ? null : (int) $row['bytes'],
        ), $rows);
    }

    /**
     * A table PostgreSQL never analysed has no estimate, -1 from PostgreSQL 14 on and 0 before: it is counted.
     *
     * @return list<TableUsage>
     */
    private function postgresql(): array
    {
        $usage = [];

        foreach (self::NAMES as $name) {
            $row = $this->connection->fetchAssociative(
                'SELECT reltuples AS row_count, pg_total_relation_size(oid) AS bytes FROM pg_class WHERE oid = to_regclass(?)',
                [$name],
            );

            if ($row === false) {
                continue;
            }

            $estimate = (float) $row['row_count'];
            $usage[] = $estimate <= 0
                ? new TableUsage($name, $this->count($name), false, (int) $row['bytes'])
                : new TableUsage($name, (int) round($estimate), true, (int) $row['bytes']);
        }

        return $usage;
    }

    /** @return list<TableUsage> */
    private function counted(): array
    {
        $usage = [];

        foreach (self::NAMES as $name) {
            try {
                $rows = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $name);
            } catch (TableNotFoundException) {
                continue;
            }

            $usage[] = new TableUsage($name, $rows, false, $this->sqliteBytes($name));
        }

        return $usage;
    }

    /** Only a SQLite built with its dbstat table tells the room of a table. */
    private function sqliteBytes(string $name): ?int
    {
        try {
            $bytes = $this->connection->fetchOne(
                "SELECT SUM(pgsize) FROM dbstat WHERE name IN (SELECT name FROM sqlite_master WHERE tbl_name = ?)",
                [$name],
            );
        } catch (\Throwable) {
            return null;
        }

        return is_numeric($bytes) ? (int) $bytes : null;
    }

    private function count(string $name): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $name);
    }
}
