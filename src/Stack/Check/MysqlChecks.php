<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Check;

use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Metric\RateSource;
use Jmonitor\JmonitorBundle\Stack\Reading\MysqlReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class MysqlChecks
{
    /** fewer locks between two samples tell nothing about their ratio */
    private const TABLE_LOCKS = 100;

    /** a server that just started has not filled its buffer pool nor met its usual queries yet */
    private const UPTIME = 3_600;

    /** past that many requests per page, the pages read to fill the buffer pool, or to load it again at startup, no longer weigh on the rate */
    private const REQUESTS_PER_PAGE = 100;

    /**
     * @param \Closure(string, Severity, string, string, string...): Finding $raise
     *
     * @return list<Finding>
     */
    public static function of(MysqlReading $mysql, ComponentSnapshot $snapshot, \Closure $raise): array
    {
        $findings = [];
        $product = $mysql->product ?? 'MySQL';
        $elapsed = $snapshot->delta('mysql')?->elapsed;

        if ($mysql->connectionsPercent !== null && $mysql->connectionsPercent >= 80) {
            $findings[] = $raise(
                'mysql.connections',
                $mysql->connectionsPercent >= 95 ? Severity::Critical : Severity::Warning,
                sprintf('%s holds %s of its connections (%s of %s)', $product, Figures::percent($mysql->connectionsPercent), Figures::count((int) $mysql->connections), Figures::count((int) $mysql->maxConnections)),
                'Past max_connections, the server refuses new connections, and the requests that need the database fail. Find what holds the connections, such as long queries or processes that keep theirs open, or raise max_connections if the memory of the server allows it.',
                'mysql',
                'mysql.variables',
            );
        }

        $hitRate = $mysql->bufferPoolHitRate;

        if (self::judgesBufferPoolHitRate($mysql) && $hitRate->value !== null && $hitRate->value < 95) {
            $findings[] = $raise(
                'mysql.buffer_pool_hit_rate',
                Severity::Warning,
                sprintf('The buffer pool hit rate is %s %s', Figures::percent($hitRate->value), Figures::span($hitRate, $elapsed)),
                'Every miss reads a page from the disk instead of the memory, and the queries wait for it. Raise innodb_buffer_pool_size, as far as the memory of the server allows it, so that the data the application uses fits in it.',
                'mysql',
            );
        }

        $temporary = $mysql->diskTemporaryTables;

        if (self::judgesDiskTemporaryTables($mysql) && $temporary->value !== null && $temporary->value >= 25) {
            $findings[] = $raise(
                'mysql.disk_temporary_tables',
                Severity::Warning,
                sprintf('%s of the temporary tables were written to disk %s', Figures::percent($temporary->value), Figures::span($temporary, $elapsed)),
                'A query that sorts or groups a large result builds a temporary table, written to disk when it outgrows the memory allowed or holds TEXT or BLOB columns, which slows it down. Raise tmp_table_size and max_heap_table_size together, or rework the queries that build the largest ones.',
                'mysql',
            );
        }

        $locks = $mysql->tableLockWaits;

        if (self::judgesTableLockWaits($mysql, $elapsed) && $locks->value !== null && $locks->value >= 5) {
            $findings[] = $raise(
                'mysql.table_lock_waits',
                Severity::Warning,
                sprintf('%s of the table locks had to wait %s', Figures::percent($locks->value), Figures::lastSeconds($elapsed)),
                'A query that waits for a table lock waits for another one to be done with the whole table. It mostly happens with MyISAM tables, locked on every write: convert them to InnoDB, or find the long queries that hold the locks.',
                'mysql',
            );
        }

        return $findings;
    }

    public static function judgesBufferPoolHitRate(MysqlReading $mysql): bool
    {
        return self::judged($mysql->bufferPoolHitRate, $mysql->uptime, $mysql->bufferPoolPages === null ? null : $mysql->bufferPoolPages * self::REQUESTS_PER_PAGE);
    }

    public static function judgesDiskTemporaryTables(MysqlReading $mysql): bool
    {
        return self::judged($mysql->diskTemporaryTables, $mysql->uptime, MysqlReading::TEMPORARY_TABLES);
    }

    /**
     * Whether the locks of the last two samples are enough to be judged.
     */
    public static function judgesTableLockWaits(MysqlReading $mysql, ?int $elapsed): bool
    {
        return $mysql->tableLockWaits->source === RateSource::Delta && $mysql->tableLocks !== null && $mysql->tableLocks >= self::TABLE_LOCKS && $elapsed !== null;
    }

    /**
     * @param ?int $events what the counters since the server started must hold, null when it is unknown
     */
    private static function judged(Rate $rate, ?int $uptime, ?int $events): bool
    {
        return match ($rate->source) {
            RateSource::Delta => true,
            RateSource::SinceStart => $uptime !== null && $uptime >= self::UPTIME && $events !== null && $rate->total >= $events,
            RateSource::Unavailable, RateSource::Pending => false,
        };
    }
}
