<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailTab;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\MysqlChecks;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\MysqlReading;
use Jmonitor\JmonitorBundle\Stack\Reading\MysqlSlowQuery;
use Jmonitor\JmonitorBundle\Stack\Reading\Values;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class MysqlDetail implements DetailInterface
{
    private const SINCE_START = 'since the server started';
    private const CONNECTION_WORDS = ['Available capacity', 'High usage', 'Connection limit risk'];

    public function __construct(
        private readonly StackChecks $checks,
    ) {}

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $mysql = MysqlReading::of($snapshot, new \DateTimeImmutable('@' . $now));
        $sections = [
            ...Sections::of($snapshot, 'mysql.variables', $now, $reading, static fn(): array => [self::server($mysql, $instance, $snapshot, $now)]),
            ...Sections::of($snapshot, 'mysql', $now, $reading, fn(): array => $this->status($mysql, $snapshot, $findings)),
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

    private static function server(MysqlReading $mysql, InstanceState $instance, ComponentSnapshot $snapshot, int $now): DetailRow
    {
        $product = $mysql->product ?? 'MySQL';
        $support = Sections::support(
            $mysql->support,
            EndOfLife::dates($snapshot->data($product === 'MariaDB' ? 'eol.mariadb' : 'eol.mysql'), $mysql->version),
            $now,
        );
        $readAt = $snapshot->result('mysql.variables')?->collectedAt;
        $time = $mysql->time === null ? null : $mysql->time + ($readAt === null ? 0 : max(0, $now - $readAt));
        $information = [
            ...($instance->server === null ? [] : [new Figure('Address', $instance->server->address)]),
            new Figure('Server time', $time === null ? Sections::MISSING : gmdate('Y-m-d H:i', $time) . Sections::NBSP . 'UTC'),
            new Figure('Time zone', Sections::value($mysql->timeZone)),
            new Figure('System time zone', Sections::value($mysql->systemTimeZone)),
            new Figure('Uptime', $mysql->uptime === null || $mysql->uptime < 0 ? Sections::MISSING : Sections::duration($mysql->uptime)),
        ];

        return new DetailRow([
            new DetailCard(DetailCard::VERSION, $product . ' version', [new DetailZone([new BigValue('Version', Sections::value($mysql->version), $mysql->versionComment)])], badges: $support === null ? [] : [$support], weight: 2),
            new DetailCard('settings', 'Settings', tabs: [
                new DetailTab('Memory', [new FigureList([
                    self::bytes($mysql, 'innodb_buffer_pool_size'),
                    self::bytes($mysql, 'tmp_table_size'),
                    self::bytes($mysql, 'max_heap_table_size'),
                    self::bytes($mysql, 'join_buffer_size'),
                    self::bytes($mysql, 'sort_buffer_size'),
                    self::count($mysql, 'table_open_cache'),
                ])]),
                new DetailTab('Connections', [new FigureList([
                    new Figure('max_connections', $mysql->maxConnections === null ? Sections::MISSING : Figures::count($mysql->maxConnections), setting: true),
                    self::waitTimeout($mysql),
                    self::count($mysql, 'thread_cache_size'),
                ])]),
                new DetailTab('Logs & charset', [new FigureList([
                    self::slowQueryLog($mysql),
                    self::longQueryTime($mysql),
                    new Figure('log_bin', self::onOff(Values::bool($mysql->settings['log_bin'] ?? null)), setting: true),
                    new Figure('character_set_server', Sections::value($mysql->settings['character_set_server'] ?? null), setting: true),
                    new Figure('collation_server', Sections::value($mysql->settings['collation_server'] ?? null), setting: true),
                ])]),
            ], bounded: true, weight: 3),
            new DetailCard('information', $product . ' information', [new DetailZone([new FigureList($information)])], bounded: true, weight: 3),
        ]);
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<DetailRow>
     */
    private function status(MysqlReading $mysql, ComponentSnapshot $snapshot, array $findings): array
    {
        $elapsed = $snapshot->delta('mysql')?->elapsed;
        $hitRate = $mysql->bufferPoolHitRate;
        $temporary = $mysql->diskTemporaryTables;
        $locks = $mysql->tableLockWaits;
        $threads = Values::percent($mysql->threadsCreated, $mysql->connectionAttempts);

        return [
            new DetailRow([new DetailCard('traffic', 'Traffic and pressure', [
                new DetailZone([
                    Sections::gauge(
                        'Connection usage',
                        $mysql->connectionsPercent,
                        $this->checks->judges('mysql.connections'),
                        Sections::mark($findings, 'mysql.connections'),
                        self::CONNECTION_WORDS,
                        self::connections($mysql),
                        $mysql->connections !== null && $mysql->maxConnections === null ? 'connection limit unknown' : null,
                    ),
                    new FigureList([
                        new Figure('Running', Sections::value(self::number($mysql->running))),
                        new Figure('Peak', Sections::value(match (true) {
                            $mysql->maxUsedConnections === null => null,
                            $mysql->maxConnections === null => self::number($mysql->maxUsedConnections),
                            default => Sections::fraction($mysql->maxUsedConnections, $mysql->maxConnections),
                        }), $mysql->maxUsedConnections === null ? null : self::SINCE_START),
                        new Figure('Aborted', Sections::value(self::number($mysql->abortedConnects)), $mysql->abortedConnects === null ? null : 'failed connection attempts ' . self::SINCE_START),
                    ]),
                ], 3),
                new DetailZone([new BigValue('Queries', Sections::value(Sections::rate($mysql->queriesPerSecond)), labelled: true, hint: Sections::span($mysql->queriesPerSecond, $snapshot, 'mysql'))], 2),
                new DetailZone([new FigureList([
                    new Figure('Count', Sections::value(self::number($mysql->slowQueriesSinceStart)), $mysql->slowQueriesSinceStart === null ? null : self::slowQueriesHint($mysql), badge: match ($mysql->slowQueriesSinceStart) {
                        null => null,
                        0 => 'ok',
                        default => 'warn',
                    }),
                    self::slowQueryLog($mysql),
                    self::longQueryTime($mysql),
                ], 'Slow queries')], 3),
            ])]),
            new DetailRow([new DetailCard('innodb', 'InnoDB engine', [
                new DetailZone([self::information('Buffer pool usage', $mysql->bufferPoolUsedPercent, Sections::usedOf($mysql->bufferPoolData, $mysql->bufferPoolSize))]),
                new DetailZone([Sections::gauge(
                    'Buffer pool hit rate',
                    $hitRate->value,
                    $this->checks->judges('mysql.buffer_pool_hit_rate') && MysqlChecks::judgesBufferPoolHitRate($mysql),
                    Sections::mark($findings, 'mysql.buffer_pool_hit_rate'),
                    ['Optimal', 'Suboptimal', 'Suboptimal'],
                    hint: Sections::span($hitRate, $snapshot, 'mysql'),
                )]),
                new DetailZone([new FigureList([
                    new Figure('Reads', Sections::value(Sections::rate($mysql->innodbReadsPerSecond)), Sections::span($mysql->innodbReadsPerSecond, $snapshot, 'mysql')),
                    new Figure('Writes', Sections::value(Sections::rate($mysql->innodbWritesPerSecond)), Sections::span($mysql->innodbWritesPerSecond, $snapshot, 'mysql')),
                ], 'Disk operations')]),
            ])]),
            new DetailRow([new DetailCard('efficiency', 'Efficiency and friction', [
                new DetailZone([Sections::gauge(
                    'Temporary tables on disk',
                    $temporary->value,
                    $this->checks->judges('mysql.disk_temporary_tables') && MysqlChecks::judgesDiskTemporaryTables($mysql),
                    Sections::mark($findings, 'mysql.disk_temporary_tables'),
                    ['Mostly in memory', 'Disk-heavy queries', 'Disk-heavy queries'],
                    self::counts($temporary),
                    Sections::span($temporary, $snapshot, 'mysql'),
                )]),
                new DetailZone([Sections::gauge(
                    'Table lock waits',
                    $locks->value,
                    $this->checks->judges('mysql.table_lock_waits') && MysqlChecks::judgesTableLockWaits($mysql, $elapsed),
                    Sections::mark($findings, 'mysql.table_lock_waits'),
                    ['Minimal contention', 'Lock contention', 'Lock contention'],
                    self::counts($locks),
                    Sections::span($locks, $snapshot, 'mysql'),
                )]),
                new DetailZone([self::information(
                    'Thread cache misses',
                    $threads,
                    $threads === null ? null : Figures::count((int) $mysql->threadsCreated) . Sections::NBSP . '/' . Sections::NBSP . Figures::count((int) $mysql->connectionAttempts),
                    $threads === null ? null : 'threads created for new connections ' . self::SINCE_START,
                )]),
            ])]),
        ];
    }

    private static function database(MysqlReading $mysql, string $database): DetailRow
    {
        $total = $mysql->dataLength === null || $mysql->indexLength === null ? null : $mysql->dataLength + $mysql->indexLength;
        $hint = $mysql->sizesCached ? 'as cached by MySQL, up to a day old' : null;
        $size = static fn(string $label, ?int $bytes): Figure => new Figure($label, $bytes === null ? Sections::MISSING : Figures::bytes($bytes), $bytes === null ? null : $hint);

        return new DetailRow([new DetailCard('database', 'Database · ' . $database, [new DetailZone([new FigureList([
            $size('Data', $mysql->dataLength),
            $size('Indexes', $mysql->indexLength),
            $size('Total', $total),
        ], tiles: true)])])]);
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
            hint: 'the slowest on average ' . self::SINCE_START,
        )];
    }

    /**
     * A share no check judges.
     */
    private static function information(string $label, ?float $percent, ?string $detail, ?string $hint = null): Gauge
    {
        return new Gauge($label, $percent === null ? Sections::MISSING : Figures::percent($percent), $percent, 'info', detail: $detail, hint: $hint);
    }

    private static function slowQueryLog(MysqlReading $mysql): Figure
    {
        return new Figure('slow_query_log', self::onOff($mysql->slowQueryLog), setting: true, badge: match ($mysql->slowQueryLog) {
            true => 'ok',
            false => 'warn',
            null => null,
        });
    }

    private static function longQueryTime(MysqlReading $mysql): Figure
    {
        return new Figure('long_query_time', $mysql->longQueryTime === null ? Sections::MISSING : self::seconds($mysql->longQueryTime), setting: true);
    }

    private static function waitTimeout(MysqlReading $mysql): Figure
    {
        $timeout = $mysql->settings['wait_timeout'] ?? null;

        return new Figure('wait_timeout', $timeout === null || !ctype_digit($timeout) ? Sections::value($timeout) : Sections::duration((int) $timeout), setting: true);
    }

    private static function bytes(MysqlReading $mysql, string $name): Figure
    {
        $value = $mysql->settings[$name] ?? null;

        return new Figure($name, $value === null || !ctype_digit($value) ? Sections::value($value) : Figures::bytes((int) $value), setting: true);
    }

    private static function count(MysqlReading $mysql, string $name): Figure
    {
        $value = $mysql->settings[$name] ?? null;

        return new Figure($name, $value === null || !ctype_digit($value) ? Sections::value($value) : Figures::count((int) $value), setting: true);
    }

    /**
     * Such as "20 / 150", the counters behind a ratio.
     */
    private static function counts(Rate $rate): ?string
    {
        return $rate->value === null || $rate->part === null || $rate->total === null
            ? null
            : Figures::count((int) $rate->part) . Sections::NBSP . '/' . Sections::NBSP . Figures::count((int) $rate->total);
    }

    private static function slowQueriesHint(MysqlReading $mysql): string
    {
        return $mysql->longQueryTime === null ? self::SINCE_START : 'longer than ' . self::seconds($mysql->longQueryTime) . ', ' . self::SINCE_START;
    }

    private static function seconds(float $seconds): string
    {
        return Sections::unbroken(Sections::decimal($seconds, 6) . ' s');
    }

    private static function number(?int $count): ?string
    {
        return $count === null ? null : Figures::count($count);
    }

    private static function onOff(?bool $value): string
    {
        return match ($value) {
            true => 'on',
            false => 'off',
            null => Sections::MISSING,
        };
    }
}
