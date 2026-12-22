<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareTick;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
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
        $database = $instance->detail === null || $instance->detail === '' ? null : $instance->detail;

        return [
            ...self::joined(
                Sections::of($snapshot, 'mysql.variables', $now, $reading, static fn(): array => [self::server($mysql, $instance, $snapshot, $now)]),
                Sections::of($snapshot, 'mysql', $now, $reading, fn(): array => $this->status($mysql, $snapshot, $findings, $now)),
                $database === null ? [] : Sections::of($snapshot, 'mysql.sizes', $now, $reading, static fn(): array => [self::database($mysql, $database)]),
            ),
            ...($database === null ? [] : Sections::of($snapshot, 'mysql.slow_queries', $now, $reading, static fn(): array => self::slowQueries($mysql))),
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

    /**
     * The first row of each read as one row, where the version, the uptime and the database stand side by side: a
     * card keeps the age of its own read, and what is still being read follows.
     *
     * @param list<FigureBox|Notice|Table|DetailRow> ...$reads
     *
     * @return list<FigureBox|Notice|Table|DetailRow>
     */
    private static function joined(array ...$reads): array
    {
        $cards = [];
        $rest = [];

        foreach ($reads as $sections) {
            if (($sections[0] ?? null) instanceof DetailRow) {
                array_push($cards, ...$sections[0]->items);
                $sections = array_slice($sections, 1);
            }

            array_push($rest, ...$sections);
        }

        return [...($cards === [] ? [] : [new DetailRow($cards)]), ...$rest];
    }

    private static function server(MysqlReading $mysql, InstanceState $instance, ComponentSnapshot $snapshot, int $now): DetailRow
    {
        $product = $mysql->product ?? 'MySQL';
        $dates = EndOfLife::dates($snapshot->data($product === 'MariaDB' ? 'eol.mariadb' : 'eol.mysql'), $mysql->version);
        $support = Sections::support($mysql->support, $dates, $now);
        $supported = $support === null ? [] : Sections::supportFigures($dates, $now);
        $readAt = $snapshot->result('mysql.variables')?->collectedAt;
        $time = $mysql->time === null ? null : $mysql->time + ($readAt === null ? 0 : max(0, $now - $readAt));
        $setting = static fn(string $name, bool $cut = false): Figure => new Figure($name, Sections::value($mysql->settings[$name] ?? null), setting: true, cut: $cut);

        return new DetailRow([
            new DetailCard(
                DetailCard::VERSION,
                'Version',
                [new DetailZone([new BigValue('Version', Sections::value($mysql->version), $mysql->versionComment), ...($supported === [] ? [] : [new FigureList($supported)])])],
                badges: $support === null ? [] : [new ValueBadge($support->text, $support->tone)],
            ),
            new DetailCard('information', $product . ' information', [new DetailZone([new FigureList([
                ...($instance->server === null ? [] : [new Figure('Address', $instance->server->address, cut: true)]),
                new Figure('Server time', $time === null ? Sections::MISSING : Sections::moment($time, $now)),
                new Figure('Time zone', Sections::value($mysql->timeZone)),
                new Figure('System time zone', Sections::value($mysql->systemTimeZone)),
            ])])], aside: true),
            new DetailCard('config', 'Config', [
                new DetailZone([new FigureList([
                    self::bytes($mysql, 'innodb_buffer_pool_size'),
                    self::bytes($mysql, 'tmp_table_size'),
                    self::bytes($mysql, 'max_heap_table_size'),
                    self::bytes($mysql, 'join_buffer_size'),
                    self::bytes($mysql, 'sort_buffer_size'),
                    self::count($mysql, 'table_open_cache'),
                ], 'Memory')]),
                new DetailZone([new FigureList([
                    new Figure('max_connections', $mysql->maxConnections === null ? Sections::MISSING : Figures::count($mysql->maxConnections), setting: true),
                    self::waitTimeout($mysql),
                    self::count($mysql, 'thread_cache_size'),
                ], 'Connections')]),
                new DetailZone([new FigureList([
                    self::slowQueryLog($mysql),
                    new Figure('long_query_time', $mysql->longQueryTime === null ? Sections::MISSING : self::seconds($mysql->longQueryTime), setting: true),
                    new Figure('log_bin', self::onOff(Values::bool($mysql->settings['log_bin'] ?? null)), setting: true),
                ], 'Logs')]),
                new DetailZone([new FigureList([$setting('character_set_server'), $setting('collation_server', true)], 'Charset')]),
            ], aside: true),
        ]);
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<DetailRow>
     */
    private function status(MysqlReading $mysql, ComponentSnapshot $snapshot, array $findings, int $now): array
    {
        $product = $mysql->product ?? 'MySQL';
        $up = $mysql->uptime !== null && $mysql->uptime >= 0 ? $mysql->uptime : null;
        $hitRate = $mysql->bufferPoolHitRate;
        $temporary = $mysql->diskTemporaryTables;
        $locks = $mysql->tableLockWaits;
        $threads = Values::percent($mysql->threadsCreated, $mysql->connectionAttempts);
        $sinceStart = static fn(string $label, ?string $value, string $what = ''): Figure => new Figure($label, Sections::value($value), $value === null ? null : $what . self::SINCE_START);

        return [
            new DetailRow([new DetailCard('uptime', 'Uptime', [new DetailZone([
                new BigValue('Uptime', $up === null ? Sections::MISSING : Sections::duration($up)),
                ...($up === null ? [] : [new FigureList([new Figure('Started', Sections::moment(($snapshot->result('mysql')->collectedAt ?? $now) - $up, $now))])]),
            ])])]),
            new DetailRow([new DetailCard('connections', 'Connections', [
                new DetailZone($this->usage($mysql, $findings)),
                new DetailZone([
                    new FigureList([new Figure('Running', Sections::value(self::number($mysql->running)), $mysql->running === null ? null : 'threads at work, those the server runs for itself included')]),
                    new FigureList([
                        $sinceStart('Failed attempts', self::number($mysql->abortedConnects), 'connection attempts that failed '),
                        $sinceStart('Dropped clients', self::number($mysql->abortedClients), 'connections a client left without closing '),
                        new Figure(
                            'Thread cache misses',
                            $threads === null ? Sections::MISSING : Figures::percent($threads),
                            $threads === null ? null : 'threads created for new connections ' . self::SINCE_START,
                            detail: $threads === null ? null : Sections::fraction((int) $mysql->threadsCreated, (int) $mysql->connectionAttempts),
                        ),
                    ], 'Since ' . $product . ' started'),
                ]),
            ])]),
            new DetailRow([new DetailCard('queries', 'Queries', [
                new DetailZone([new BigValue('Queries per second', Sections::value(Sections::rate($mysql->queriesPerSecond)), labelled: true, hint: Sections::span($mysql->queriesPerSecond, $snapshot, 'mysql'))], 2),
                ...self::statements($mysql),
                new DetailZone([new FigureList([
                    new Figure('Slow queries', Sections::value(self::number($mysql->slowQueriesSinceStart)), $mysql->slowQueriesSinceStart === null ? null : self::slowQueriesHint($mysql), badge: match ($mysql->slowQueriesSinceStart) {
                        null => null,
                        0 => 'ok',
                        default => 'warn',
                    }),
                    self::share('Temporary tables on disk', $temporary, Sections::mark($findings, 'mysql.disk_temporary_tables'), 'Disk-heavy queries', $snapshot),
                    self::share('Table lock waits', $locks, Sections::mark($findings, 'mysql.table_lock_waits'), 'Lock contention', $snapshot),
                ])], 3),
            ])]),
            new DetailRow([new DetailCard('innodb', 'InnoDB buffer pool', [
                new DetailZone(self::pool($mysql), 3),
                new DetailZone([new BigValue(
                    'Hit rate',
                    $hitRate->value === null ? Sections::MISSING : Figures::percent($hitRate->value),
                    labelled: true,
                    mark: self::word(
                        Sections::mark($findings, 'mysql.buffer_pool_hit_rate'),
                        $hitRate->value !== null && $this->checks->judges('mysql.buffer_pool_hit_rate') && MysqlChecks::judgesBufferPoolHitRate($mysql),
                        ['Optimal', 'Suboptimal', 'Suboptimal'],
                    ),
                    hint: Sections::span($hitRate, $snapshot, 'mysql'),
                )], 2),
                new DetailZone([
                    new FigureList([
                        new Figure('Reads', Sections::value(Sections::rate($mysql->innodbReadsPerSecond)), Sections::span($mysql->innodbReadsPerSecond, $snapshot, 'mysql')),
                        new Figure('Writes', Sections::value(Sections::rate($mysql->innodbWritesPerSecond)), Sections::span($mysql->innodbWritesPerSecond, $snapshot, 'mysql')),
                    ], 'Disk operations'),
                    new FigureList([
                        $sinceStart('Read', $mysql->innodbBytesRead === null ? null : Figures::bytes($mysql->innodbBytesRead)),
                        $sinceStart('Written', $mysql->innodbBytesWritten === null ? null : Figures::bytes($mysql->innodbBytesWritten)),
                    ], 'Since ' . $product . ' started'),
                ], 3),
            ])]),
        ];
    }

    /**
     * The connections as one bar: those open, the highest count reached since the server started, and the limit.
     *
     * @param list<Finding> $findings
     *
     * @return list<BigValue|ShareBar|FigureList>
     */
    private function usage(MysqlReading $mysql, array $findings): array
    {
        $open = $mysql->connections;
        $limit = $mysql->maxConnections;
        $peak = $mysql->maxUsedConnections;
        $word = self::word(Sections::mark($findings, 'mysql.connections'), $mysql->connectionsPercent !== null && $this->checks->judges('mysql.connections'), self::CONNECTION_WORDS);
        $usage = new BigValue(
            'Connection usage',
            $mysql->connectionsPercent === null ? Sections::MISSING : Figures::percent($mysql->connectionsPercent),
            labelled: true,
            mark: $word,
            hint: $open !== null && $limit === null ? 'connection limit unknown' : null,
        );

        if ($open === null || $limit === null || $limit <= 0 || $mysql->connectionsPercent === null) {
            return [$usage, new FigureList([
                new Figure('Open', Sections::value(self::number($open))),
                new Figure('Peak', Sections::value(self::number($peak)), $peak === null ? null : self::SINCE_START),
            ])];
        }

        return [$usage, new ShareBar(
            'Connections',
            [
                new SharePart('used', 'Open', $open, Figures::count($open)),
                new SharePart('free', 'Limit', max(0, $limit - $open), Figures::count($limit), 'max_connections'),
            ],
            $word === null ? 'info' : $word->tone,
            tick: match (true) {
                $peak === null => null,
                // The limit is the one set now: the server does not say what it was when the peak was reached.
                $peak >= $limit => new ShareTick('Peak', $peak, Figures::count($peak), self::SINCE_START . ', against max_connections as it is set now', new Mark('warn', 'Limit reached')),
                default => new ShareTick('Peak', $peak, Figures::count($peak), self::SINCE_START),
            },
        )];
    }

    /**
     * What the statements run since the server started read and write, left out when the server does not count them.
     *
     * @return list<DetailZone>
     */
    private static function statements(MysqlReading $mysql): array
    {
        if ($mysql->selects === null || $mysql->inserts === null || $mysql->updates === null || $mysql->deletes === null) {
            return [];
        }

        $writes = $mysql->inserts + $mysql->updates + $mysql->deletes;
        $count = static fn(string $label, int $statements): Figure => new Figure($label, Figures::count($statements), self::SINCE_START);

        return [new DetailZone([
            new ShareBar(
                'Statements',
                [
                    new SharePart('used', 'Reads', $mysql->selects, Figures::count($mysql->selects), 'SELECT statements ' . self::SINCE_START),
                    new SharePart('spare', 'Writes', $writes, Figures::count($writes), 'INSERT, UPDATE and DELETE statements ' . self::SINCE_START),
                ],
                'info',
            ),
            new FigureList([$count('Insert', $mysql->inserts), $count('Update', $mysql->updates), $count('Delete', $mysql->deletes)]),
        ], 3)];
    }

    /**
     * @return list<BigValue|ShareBar>
     */
    private static function pool(MysqlReading $mysql): array
    {
        $usage = new BigValue('Buffer pool usage', $mysql->bufferPoolUsedPercent === null ? Sections::MISSING : Figures::percent($mysql->bufferPoolUsedPercent), labelled: true);
        $data = $mysql->bufferPoolData;
        $free = $mysql->bufferPoolFree;

        if ($data === null || $free === null || $data < 0 || $data + $free <= 0) {
            return [$usage];
        }

        return [$usage, new ShareBar(
            'Buffer pool',
            [new SharePart('used', 'Data', $data, Figures::bytes($data)), new SharePart('free', 'Free', $free, Figures::bytes($free))],
            'info',
            $mysql->bufferPoolSize === null ? null : 'of the ' . Figures::bytes($mysql->bufferPoolSize) . ' of innodb_buffer_pool_size',
        )];
    }

    private static function database(MysqlReading $mysql, string $database): DetailRow
    {
        $total = $mysql->dataLength === null || $mysql->indexLength === null ? null : $mysql->dataLength + $mysql->indexLength;
        $hint = $mysql->sizesCached ? 'as cached by MySQL, up to a day old' : null;
        $size = static fn(string $label, ?int $bytes): Figure => new Figure($label, $bytes === null ? Sections::MISSING : Figures::bytes($bytes), $bytes === null ? null : $hint);

        return new DetailRow([new DetailCard('database', 'Database · ' . $database, [new DetailZone([
            new BigValue('Size', $total === null ? Sections::MISSING : Figures::bytes($total), hint: $total === null ? null : $hint),
            new FigureList([$size('Data', $mysql->dataLength), $size('Indexes', $mysql->indexLength)]),
        ])])]);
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
                new Column('executions', 'Runs'),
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
     * The word of a value a check judges: what it means while the check lets it pass, and once it is raised.
     *
     * @param ?Mark                         $raised the severity of the check, when it is raised
     * @param bool                          $passes whether a check judges the value it has
     * @param array{string, string, string} $words  when it passes, when it warns and when it is critical
     */
    private static function word(?Mark $raised, bool $passes, array $words): ?Mark
    {
        return match (true) {
            $raised?->tone === 'bad' => new Mark('bad', $words[2]),
            $raised?->tone === 'warn' => new Mark('warn', $words[1]),
            $raised === null && $passes => new Mark('ok', $words[0]),
            default => null,
        };
    }

    /**
     * A share as a line, with the counts behind it: it only carries a word once its check is raised.
     */
    private static function share(string $label, Rate $rate, ?Mark $raised, string $word, ComponentSnapshot $snapshot): Figure
    {
        return new Figure(
            $label,
            $rate->value === null ? Sections::MISSING : Figures::percent($rate->value),
            Sections::span($rate, $snapshot, 'mysql'),
            $raised?->tone === 'bad' || $raised?->tone === 'warn' ? new Mark($raised->tone, $word) : null,
            detail: self::counts($rate),
        );
    }

    private static function slowQueryLog(MysqlReading $mysql): Figure
    {
        return new Figure('slow_query_log', self::onOff($mysql->slowQueryLog), setting: true, badge: match ($mysql->slowQueryLog) {
            true => 'ok',
            false => 'warn',
            null => null,
        });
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
            : Sections::fraction((int) $rate->part, (int) $rate->total);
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
