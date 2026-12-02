<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\MysqlReading;
use Jmonitor\JmonitorBundle\Stack\Reading\MysqlSlowQuery;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class MysqlDetail implements DetailInterface, VersionCommentInterface
{
    private const SINCE_START = 'since the server started';

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $mysql = MysqlReading::of($snapshot, new \DateTimeImmutable('@' . $now));
        $sections = [
            ...Sections::of($snapshot, 'mysql', $now, $reading, static fn(): array => self::status($mysql, $snapshot, $findings)),
            ...Sections::of($snapshot, 'mysql.variables', $now, $reading, static fn(): array => [self::settings($mysql)]),
        ];

        if ($instance->detail === null || $instance->detail === '') {
            return $sections;
        }

        return [
            ...$sections,
            ...Sections::of($snapshot, 'mysql.sizes', $now, $reading, static fn(): array => [self::database($mysql, $instance->detail)]),
            ...Sections::of($snapshot, 'mysql.slow_queries', $now, $reading, static fn(): array => self::slowQueries($mysql)),
        ];
    }

    public function versionComment(InstanceState $instance, int $now): ?string
    {
        $snapshot = $instance->snapshot;

        return $snapshot === null ? null : MysqlReading::of($snapshot, new \DateTimeImmutable('@' . $now))->versionComment;
    }

    /**
     * The product and its number, such as "MariaDB 11.4.10".
     */
    public static function version(MysqlReading $mysql): ?string
    {
        return $mysql->product === null || $mysql->version === null ? null : $mysql->product . ' ' . $mysql->version;
    }

    public static function connections(MysqlReading $mysql): ?string
    {
        if ($mysql->connections === null) {
            return null;
        }

        return $mysql->maxConnections === null ? (string) $mysql->connections : Sections::fraction($mysql->connections, $mysql->maxConnections);
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<FigureBox>
     */
    private static function status(MysqlReading $mysql, ComponentSnapshot $snapshot, array $findings): array
    {
        $mark = Sections::mark($findings, 'mysql.connections');

        return [
            FigureBox::ofFigures('Usage', [
                $mysql->maxConnections === null
                    ? new Figure('Connections', Sections::value(self::count($mysql->connections)), 'connection limit unknown', $mark)
                    : Sections::counted('Connections', self::connections($mysql), $mysql->connectionsPercent, $mark),
                Sections::percentage('Buffer pool', $mysql->bufferPoolUsedPercent, hint: $mysql->bufferPoolSize === null ? null : 'of ' . Figures::bytes($mysql->bufferPoolSize)),
            ]),
            FigureBox::ofFigures('Traffic', [
                self::rate('Queries', Sections::rate($mysql->queriesPerSecond), $mysql->queriesPerSecond, $snapshot),
                new Figure('Running threads', Sections::value(self::count($mysql->running))),
                new Figure('Peak connections', Sections::value(self::count($mysql->maxUsedConnections)), $mysql->maxUsedConnections === null ? null : self::SINCE_START),
                new Figure('Slow queries', Sections::value(self::count($mysql->slowQueriesSinceStart)), $mysql->slowQueriesSinceStart === null ? null : self::slowQueriesHint($mysql)),
            ]),
            FigureBox::ofFigures('InnoDB', [
                self::rate('Buffer pool hit rate', self::percent($mysql->bufferPoolHitRate), $mysql->bufferPoolHitRate, $snapshot, Sections::mark($findings, 'mysql.buffer_pool_hit_rate')),
                self::rate('Disk reads', Sections::rate($mysql->innodbReadsPerSecond), $mysql->innodbReadsPerSecond, $snapshot),
                self::rate('Disk writes', Sections::rate($mysql->innodbWritesPerSecond), $mysql->innodbWritesPerSecond, $snapshot),
            ]),
            FigureBox::ofFigures('Temporary tables and locks', [
                self::rate('Temporary tables on disk', self::percent($mysql->diskTemporaryTables), $mysql->diskTemporaryTables, $snapshot, Sections::mark($findings, 'mysql.disk_temporary_tables')),
                self::rate('Table lock waits', self::percent($mysql->tableLockWaits), $mysql->tableLockWaits, $snapshot, Sections::mark($findings, 'mysql.table_lock_waits')),
            ]),
        ];
    }

    private static function settings(MysqlReading $mysql): FigureBox
    {
        $setting = static fn(string $name): ?string => $mysql->settings[$name] ?? null;
        $waitTimeout = $setting('wait_timeout');
        $timeZone = $mysql->timeZone === 'SYSTEM' && $mysql->systemTimeZone !== null ? 'SYSTEM (' . $mysql->systemTimeZone . ')' : $mysql->timeZone;

        return FigureBox::ofFigures('Settings', [
            new Figure('max_connections', Sections::value(self::count($mysql->maxConnections)), setting: true),
            new Figure('innodb_buffer_pool_size', $mysql->bufferPoolSize === null ? Sections::MISSING : Figures::bytes($mysql->bufferPoolSize), setting: true),
            new Figure('wait_timeout', $waitTimeout === null || !ctype_digit($waitTimeout) ? Sections::value($waitTimeout) : Sections::duration((int) $waitTimeout), setting: true),
            new Figure('slow_query_log', match ($mysql->slowQueryLog) {
                true => 'on',
                false => 'off',
                null => Sections::MISSING,
            }, setting: true),
            new Figure('long_query_time', $mysql->longQueryTime === null ? Sections::MISSING : self::seconds($mysql->longQueryTime), setting: true),
            new Figure('Character set', Sections::value($setting('character_set_server')), $setting('collation_server')),
            new Figure('Time zone', Sections::value($timeZone)),
            new Figure('Uptime', $mysql->uptime === null || $mysql->uptime < 0 ? Sections::MISSING : Sections::duration($mysql->uptime)),
        ]);
    }

    private static function database(MysqlReading $mysql, string $database): FigureBox
    {
        $total = $mysql->dataLength === null || $mysql->indexLength === null ? null : $mysql->dataLength + $mysql->indexLength;

        return FigureBox::ofFigures('Database · ' . $database, [
            new Figure('Data', $mysql->dataLength === null ? Sections::MISSING : Figures::bytes($mysql->dataLength)),
            new Figure('Indexes', $mysql->indexLength === null ? Sections::MISSING : Figures::bytes($mysql->indexLength)),
            new Figure('Total', $total === null ? Sections::MISSING : Figures::bytes($total)),
        ], $mysql->sizesCached ? 'As cached by MySQL, up to a day old' : null);
    }

    /**
     * @return list<Table>
     */
    private static function slowQueries(MysqlReading $mysql): array
    {
        if ($mysql->slowQueries === []) {
            return [];
        }

        $duration = static fn(?int $ms): Cell => new Cell($ms === null ? Sections::MISSING : Sections::unbroken(Format::duration($ms)));

        return [new Table(
            'mysql-slow-queries',
            'Slowest queries',
            [
                new Column('query', 'Query', false),
                new Column('executions', 'Executions'),
                new Column('average', 'Average'),
                new Column('max', 'Max'),
                new Column('total', 'Total'),
            ],
            array_map(static fn(MysqlSlowQuery $query): Row => new Row(hash('xxh128', $query->text), [
                'query' => new Cell($query->text, kind: 'sql'),
                'executions' => new Cell(Format::number($query->executions)),
                'average' => $duration($query->averageMs),
                'max' => $duration($query->maxMs),
                'total' => $duration($query->totalMs),
            ]), $mysql->slowQueries),
            noun: 'query',
            pluralNoun: 'queries',
            counted: false,
            hint: 'the slowest on average ' . self::SINCE_START,
        )];
    }

    private static function rate(string $label, ?string $value, Rate $rate, ComponentSnapshot $snapshot, ?Mark $mark = null): Figure
    {
        return new Figure($label, Sections::value($value), Sections::span($rate, $snapshot, 'mysql'), $mark);
    }

    private static function percent(Rate $rate): ?string
    {
        return $rate->value === null ? null : Figures::percent($rate->value);
    }

    private static function slowQueriesHint(MysqlReading $mysql): string
    {
        return $mysql->longQueryTime === null ? self::SINCE_START : 'longer than ' . self::seconds($mysql->longQueryTime) . ', ' . self::SINCE_START;
    }

    private static function seconds(float $seconds): string
    {
        return Sections::unbroken(Sections::decimal($seconds, 6) . ' s');
    }

    private static function count(?int $count): ?string
    {
        return $count === null ? null : (string) $count;
    }
}
