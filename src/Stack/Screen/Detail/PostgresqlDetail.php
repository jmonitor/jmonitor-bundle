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
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\PostgresqlChecks;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\MysqlSlowQuery;
use Jmonitor\JmonitorBundle\Stack\Reading\PostgresqlBlockedSession;
use Jmonitor\JmonitorBundle\Stack\Reading\PostgresqlReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class PostgresqlDetail implements DetailInterface
{
    private const SINCE_RESET = 'since the statistics were reset';
    private const EVERY_DATABASE = 'every database of the server';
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

        $postgresql = PostgresqlReading::of($snapshot, new \DateTimeImmutable('@' . $now));
        $database = $instance->detail === null || $instance->detail === '' ? null : $instance->detail;

        return [
            ...self::joined(
                Sections::of($snapshot, 'postgresql.settings', $now, $reading, fn(): array => [$this->server($postgresql, $instance, $snapshot, $findings, $now)]),
                Sections::of($snapshot, 'postgresql', $now, $reading, fn(): array => $this->activity($postgresql, $snapshot, $findings, $now)),
                Sections::of($snapshot, 'postgresql.database', $now, $reading, static fn(): array => self::database($postgresql, $database, $findings)),
            ),
            ...Sections::of($snapshot, 'postgresql.slow_queries', $now, $reading, static fn(): array => self::slowQueries($postgresql)),
        ];
    }

    /**
     * The product and its number, such as "PostgreSQL 17.2".
     */
    public static function version(PostgresqlReading $postgresql): ?string
    {
        return $postgresql->version === null ? null : 'PostgreSQL ' . $postgresql->version;
    }

    /**
     * The first row of each read as one row, where the version, the uptime and the database stand side by side, and
     * the last row of the activity with the one of the tables: a card keeps the age of its own read, and what is
     * still being read follows.
     *
     * @param list<FigureBox|Notice|Table|DetailRow> $settings
     * @param list<FigureBox|Notice|Table|DetailRow> $activity
     * @param list<FigureBox|Notice|Table|DetailRow> $database
     *
     * @return list<FigureBox|Notice|Table|DetailRow>
     */
    private static function joined(array $settings, array $activity, array $database): array
    {
        $first = [];

        foreach ([&$settings, &$activity, &$database] as &$sections) {
            if (($sections[0] ?? null) instanceof DetailRow) {
                array_push($first, ...$sections[0]->items);
                $sections = array_slice($sections, 1);
            }
        }

        unset($sections);
        $last = $activity === [] ? null : $activity[count($activity) - 1];

        if ($last instanceof DetailRow && ($database[0] ?? null) instanceof DetailRow) {
            $activity[count($activity) - 1] = new DetailRow([...$last->items, ...$database[0]->items]);
            $database = array_slice($database, 1);
        }

        return [...($first === [] ? [] : [new DetailRow($first)]), ...$settings, ...$activity, ...$database];
    }

    /**
     * @param list<Finding> $findings
     */
    private function server(PostgresqlReading $postgresql, InstanceState $instance, ComponentSnapshot $snapshot, array $findings, int $now): DetailRow
    {
        $dates = EndOfLife::dates($snapshot->data('eol.postgresql'), $postgresql->version);
        $support = Sections::support($postgresql->support, $dates, $now);
        $supported = $support === null ? [] : Sections::supportFigures($dates, $now);
        $readAt = $snapshot->result('postgresql')?->collectedAt;
        $time = $postgresql->serverTime === null ? null : $postgresql->serverTime + ($readAt === null ? 0 : max(0, $now - $readAt));
        $setting = static fn(string $name): Figure => new Figure($name, Sections::value(self::setting($postgresql, $name)), setting: true);
        $bytes = static fn(string $name): Figure => new Figure($name, self::bytes($postgresql, $name), setting: true);

        return new DetailRow([
            new DetailCard(
                DetailCard::VERSION,
                'Version',
                [new DetailZone([new BigValue('Version', Sections::value($postgresql->version), $postgresql->build), ...($supported === [] ? [] : [new FigureList($supported)])])],
                badges: $support === null ? [] : [new ValueBadge($support->text, $support->tone)],
            ),
            new DetailCard('information', 'PostgreSQL information', [new DetailZone([new FigureList([
                ...($instance->server === null ? [] : [new Figure('Address', $instance->server->address, cut: true)]),
                new Figure('Server time', $time === null ? Sections::MISSING : Sections::moment($time, $now)),
                new Figure('Time zone', Sections::value(self::setting($postgresql, 'TimeZone'))),
            ])])], aside: true),
            new DetailCard('config', 'Config', [
                new DetailZone([new FigureList([$bytes('shared_buffers'), $bytes('effective_cache_size'), $bytes('work_mem'), $bytes('maintenance_work_mem')], 'Memory')]),
                new DetailZone([
                    new FigureList([new Figure('max_connections', Sections::value(self::count($postgresql->maxConnections)), setting: true)], 'Connections'),
                    new FigureList([$setting('wal_level'), $bytes('max_wal_size'), $setting('checkpoint_completion_target')], 'WAL'),
                ]),
                new DetailZone([
                    new FigureList([$setting('random_page_cost'), $setting('effective_io_concurrency')], 'Planner'),
                    new FigureList([
                        $this->autovacuumSetting('autovacuum', $postgresql->autovacuum, $findings),
                        $setting('autovacuum_vacuum_scale_factor'),
                        $this->autovacuumSetting('track_counts', $postgresql->trackCounts, $findings),
                    ], 'Autovacuum'),
                ]),
                new DetailZone([new FigureList([self::logMinDuration($postgresql)], 'Logs')]),
            ], aside: true),
        ]);
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<DetailRow|Notice|Table>
     */
    private function activity(PostgresqlReading $postgresql, ComponentSnapshot $snapshot, array $findings, int $now): array
    {
        $up = $postgresql->startedAt === null || $postgresql->serverTime === null ? null : $postgresql->serverTime - $postgresql->startedAt;
        $rollbacks = $postgresql->rollbackRate;
        $raised = Sections::mark($findings, 'postgresql.rollbacks');
        $hitRate = $postgresql->cacheHitRate;
        $misses = $hitRate->value === null || $hitRate->part === null || $hitRate->total === null ? null : (int) ($hitRate->total - $hitRate->part);
        $span = Sections::span($hitRate, $snapshot, 'postgresql');
        $sinceReset = static fn(?int $count): ?string => $count === null ? null : self::SINCE_RESET;
        $counted = static fn(string $label, ?int $count): Figure => new Figure($label, Sections::value(self::count($count)), $sinceReset($count));

        return [
            new DetailRow([new DetailCard('uptime', 'Uptime', [new DetailZone([
                new BigValue('Uptime', $up === null ? Sections::MISSING : Sections::duration($up)),
                ...($postgresql->startedAt === null ? [] : [new FigureList([new Figure('Started', Sections::moment($postgresql->startedAt, $now))])]),
            ])])]),
            ...self::unread($postgresql),
            new DetailRow([new DetailCard('connections', 'Connections', [
                new DetailZone($this->usage($postgresql, $findings)),
                new DetailZone([self::sessions($postgresql, $findings)]),
            ])]),
            ...self::blocked($postgresql),
            new DetailRow([new DetailCard('transactions', 'Transactions', [
                new DetailZone([new BigValue('Transactions per second', Sections::value(Sections::rate($postgresql->transactionsPerSecond)), labelled: true, hint: Sections::span($postgresql->transactionsPerSecond, $snapshot, 'postgresql'))], 2),
                new DetailZone([new FigureList([
                    new Figure('Rows written', Sections::value(Sections::rate($postgresql->rowsWrittenPerSecond)), Sections::span($postgresql->rowsWrittenPerSecond, $snapshot, 'postgresql')),
                    new Figure(
                        'Rollbacks',
                        $rollbacks->value === null ? Sections::MISSING : Figures::percent($rollbacks->value),
                        Sections::span($rollbacks, $snapshot, 'postgresql'),
                        $raised?->tone === 'bad' || $raised?->tone === 'warn' ? new Mark($raised->tone, 'High rollback rate') : null,
                        detail: self::counts($rollbacks),
                    ),
                ])], 3),
                new DetailZone([new FigureList([
                    $counted('Inserted', $postgresql->rows['inserted'] ?? null),
                    $counted('Updated', $postgresql->rows['updated'] ?? null),
                    $counted('Deleted', $postgresql->rows['deleted'] ?? null),
                    new Figure(
                        'Temporary files',
                        Sections::value(self::count($postgresql->temporaryFiles)),
                        $postgresql->temporaryFiles === null ? null : 'written by the sorts and the joins that did not fit in work_mem, ' . self::SINCE_RESET,
                        badge: self::zero($postgresql->temporaryFiles, 'warn'),
                        detail: $postgresql->temporaryFiles === null || $postgresql->temporaryFiles === 0 || $postgresql->temporaryBytes === null ? null : Figures::bytes($postgresql->temporaryBytes),
                    ),
                    new Figure('Deadlocks', Sections::value(self::count($postgresql->deadlocks)), $sinceReset($postgresql->deadlocks), badge: self::zero($postgresql->deadlocks, 'bad')),
                ], 'Since the statistics were reset')], 3),
            ])]),
            new DetailRow([new DetailCard('cache', 'Shared buffers', [
                new DetailZone([new BigValue(
                    'Hit rate',
                    $hitRate->value === null ? Sections::MISSING : Figures::percent($hitRate->value),
                    labelled: true,
                    mark: Sections::word(
                        Sections::mark($findings, 'postgresql.cache_hit_rate'),
                        $hitRate->value !== null && $this->checks->judges('postgresql.cache_hit_rate') && PostgresqlChecks::judgesCacheHitRate($postgresql),
                        ['Optimal', 'Poor cache efficiency', 'Poor cache efficiency'],
                    ),
                    hint: $span,
                )]),
                new DetailZone([new FigureList([
                    new Figure('Misses', Sections::value(self::count($misses)), $misses === null ? null : 'blocks read from outside shared_buffers' . ($span === null ? '' : ' ' . $span)),
                    new Figure('Disk reads', Sections::value(Sections::rate($postgresql->diskReadsPerSecond)), Sections::span($postgresql->diskReadsPerSecond, $snapshot, 'postgresql')),
                ])]),
            ])]),
        ];
    }

    /**
     * The connections of the whole server as one bar, those of this database apart from those of the others, and
     * the limit: the share a check judges is the one of the server.
     *
     * @param list<Finding> $findings
     *
     * @return list<BigValue|ShareBar|FigureList>
     */
    private function usage(PostgresqlReading $postgresql, array $findings): array
    {
        $open = $postgresql->serverConnections;
        $limit = $postgresql->maxConnections;
        $mine = $postgresql->databaseConnections;
        $word = Sections::word(Sections::mark($findings, 'postgresql.connections'), $postgresql->connectionsPercent !== null && $this->checks->judges('postgresql.connections'), self::CONNECTION_WORDS);
        $usage = new BigValue(
            'Connection usage',
            $postgresql->connectionsPercent === null ? Sections::MISSING : Figures::percent($postgresql->connectionsPercent),
            labelled: true,
            mark: $word,
            hint: match (true) {
                $open === null => null,
                $limit === null => self::EVERY_DATABASE . ', connection limit unknown',
                default => self::EVERY_DATABASE,
            },
        );
        $states = self::states($postgresql);

        if ($open === null || $limit === null || $limit <= 0 || $postgresql->connectionsPercent === null) {
            return [$usage, new FigureList([
                new Figure('Open', Sections::value(self::count($open)), $open === null ? null : self::EVERY_DATABASE),
                new Figure('This database', Sections::value(self::count($mine)), $states),
            ])];
        }

        $free = new SharePart('free', 'Limit', max(0, $limit - $open), Figures::count($limit), 'max_connections');

        return [$usage, new ShareBar(
            'Connections',
            $mine === null
                ? [new SharePart('used', 'Open', $open, Figures::count($open), self::EVERY_DATABASE), $free]
                : [
                    new SharePart('used', 'This database', min($mine, $open), Figures::count($mine), $states),
                    new SharePart('spare', 'Other databases', max(0, $open - $mine), Figures::count(max(0, $open - $mine))),
                    $free,
                ],
            $word === null ? 'info' : $word->tone,
            self::EVERY_DATABASE,
        )];
    }

    /**
     * The sessions of this database by what they do, those a check judges with how long the oldest has lasted.
     *
     * @param list<Finding> $findings
     */
    private static function sessions(PostgresqlReading $postgresql, array $findings): FigureList
    {
        $known = $postgresql->databaseConnections !== null;
        $readable = static fn(?string $hint): ?string => match (true) {
            !$postgresql->limitedRole => $hint,
            $hint === null => PostgresqlReading::READABLE,
            default => $hint . ', ' . PostgresqlReading::READABLE,
        };
        $state = static fn(string $label, string $name): Figure => new Figure(
            $label,
            Sections::value(self::count($known ? $postgresql->connectionsByState[$name] ?? 0 : null)),
            $postgresql->limitedRole && $known ? PostgresqlReading::READABLE : null,
        );
        $hidden = Sections::mark($findings, 'postgresql.limited_role');

        return new FigureList([
            $state('Active', 'active'),
            $state('Idle', 'idle'),
            new Figure(
                'Idle in a transaction',
                Sections::value(self::count($postgresql->idleInTransaction)),
                $readable($postgresql->oldestIdleInTransaction === null ? null : 'the oldest for ' . Figures::duration($postgresql->oldestIdleInTransaction)),
                Sections::mark($findings, 'postgresql.idle_in_transaction'),
                detail: $postgresql->oldestIdleInTransaction === null ? null : 'oldest ' . Figures::duration($postgresql->oldestIdleInTransaction),
            ),
            new Figure(
                'Blocked sessions',
                Sections::value(self::count($postgresql->blockedSessions)),
                $readable($postgresql->longestBlock === null ? null : 'the longest for ' . Figures::duration($postgresql->longestBlock)),
                Sections::mark($findings, 'postgresql.blocked_sessions'),
                detail: $postgresql->longestBlock === null ? null : 'longest ' . Figures::duration($postgresql->longestBlock),
            ),
            new Figure('Oldest transaction', $postgresql->oldestTransaction === null ? Sections::MISSING : Figures::duration($postgresql->oldestTransaction), $readable(null)),
            new Figure('Hidden sessions', Sections::value(self::count($postgresql->hiddenSessions)), $postgresql->hiddenSessions === null ? null : 'sessions of other roles this role cannot read', $hidden),
        ], 'This database');
    }

    /**
     * What a role without privilege cannot read, told above the figures it limits.
     *
     * @return list<Notice>
     */
    private static function unread(PostgresqlReading $postgresql): array
    {
        if (!$postgresql->limitedRole) {
            return [];
        }

        $hidden = (int) $postgresql->hiddenSessions;

        return [new Notice('info', 'This role cannot read the sessions of other roles', sprintf(
            'PostgreSQL counts the %s in this database, but hides %s from it: the oldest transaction, the sessions idle in a transaction and the waits below only cover the sessions it can read. Grant it the pg_monitor role to see them all.',
            $hidden === 1 ? '1 session of another role' : Figures::count($hidden) . ' sessions of other roles',
            $hidden === 1 ? 'its state, its transaction and its waits' : 'their state, their transaction and their waits',
        ))];
    }

    /**
     * @return list<Table>
     */
    private static function blocked(PostgresqlReading $postgresql): array
    {
        if ($postgresql->blocked === []) {
            return [];
        }

        return [new Table(
            'postgresql-blocked-sessions',
            'Blocked sessions',
            [
                new Column('pid', 'Session'),
                new Column('wait', 'Waiting for'),
                new Column('blocking_pid', 'Blocked by'),
                new Column('blocking_state', 'State of the blocker', false),
            ],
            array_map(static fn(PostgresqlBlockedSession $session): Row => new Row((string) $session->pid, [
                'pid' => new Cell((string) $session->pid),
                'wait' => new Cell($session->waitSeconds === null ? Sections::MISSING : Figures::duration($session->waitSeconds)),
                'blocking_pid' => new Cell($session->blockingPid === null ? Sections::MISSING : (string) $session->blockingPid),
                'blocking_state' => new Cell(Sections::value($session->blockingState)),
            ]), $postgresql->blocked),
            noun: 'session',
        )];
    }

    /**
     * The size of the whole database, in the first row, then the tables of its schema.
     *
     * @param list<Finding> $findings
     *
     * @return list<DetailRow>
     */
    private static function database(PostgresqlReading $postgresql, ?string $database, array $findings): array
    {
        $bytes = static fn(?int $bytes): string => $bytes === null ? Sections::MISSING : Figures::bytes($bytes);
        $rows = $postgresql->deadRows === null || $postgresql->liveRows === null ? null : $postgresql->deadRows + $postgresql->liveRows;

        return [
            new DetailRow([new DetailCard('database', $database === null ? 'Database' : 'Database · ' . $database, [new DetailZone([
                new BigValue('Size', $bytes($postgresql->databaseSize), hint: $postgresql->databaseSize === null ? null : 'every schema included'),
                new FigureList([
                    new Figure('Data', $bytes($postgresql->dataSize), $postgresql->dataSize === null ? null : 'the tables of the schema, without their indexes'),
                    new Figure('Indexes', $bytes($postgresql->indexesSize)),
                ], $postgresql->schema === null ? null : 'Schema ' . $postgresql->schema),
            ])])]),
            new DetailRow([new DetailCard('tables', $postgresql->schema === null ? 'Tables' : 'Tables · ' . $postgresql->schema, [new DetailZone([new FigureList([
                new Figure('Tables', Sections::value(self::count($postgresql->tables))),
                new Figure(
                    'Dead rows',
                    $postgresql->deadRowsPercent === null ? Sections::MISSING : Figures::percent($postgresql->deadRowsPercent),
                    $postgresql->deadRowsPercent === null ? null : 'left by the updates and the deletes until VACUUM removes them',
                    Sections::mark($findings, 'postgresql.dead_rows'),
                    detail: $postgresql->deadRowsPercent === null || $rows === null ? null : Sections::fraction((int) $postgresql->deadRows, $rows),
                ),
                new Figure(
                    'Index scans',
                    $postgresql->indexScansPercent === null ? Sections::MISSING : Figures::percent($postgresql->indexScansPercent),
                    $postgresql->indexScansPercent === null ? null : 'scans of the tables that went through an index, ' . self::SINCE_RESET,
                    detail: $postgresql->indexScansPercent === null || $postgresql->scans === null ? null : Sections::fraction((int) $postgresql->indexScans, $postgresql->scans),
                ),
            ])])])]),
        ];
    }

    /**
     * @return list<Notice|Table>
     */
    private static function slowQueries(PostgresqlReading $postgresql): array
    {
        $hidden = (int) $postgresql->hiddenStatements;

        if ($postgresql->slowQueries === [] && $hidden > 0) {
            return [new Notice('info', 'This role cannot see the statements of the other roles', sprintf(
                '%s, as pg_stat_statements only shows a role the text of its own. Grant it pg_read_all_stats or pg_monitor to see them.',
                $hidden === 1 ? '1 of the slowest statements read belongs to another role and is hidden from this role' : Figures::count($hidden) . ' of the slowest statements read belong to other roles and are hidden from this role',
            ))];
        }

        if ($postgresql->slowQueries === []) {
            return [];
        }

        $duration = static fn(?int $ms): Cell => new Cell($ms === null ? Sections::MISSING : Sections::unbroken(Format::duration($ms)));

        return [new Table(
            'postgresql-slow-queries',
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
            ]), $postgresql->slowQueries),
            noun: 'query',
            pluralNoun: 'queries',
            hint: 'the slowest on average ' . self::SINCE_RESET . match ($hidden) {
                0 => '',
                1 => '; 1 of the slowest statements read is hidden from this role',
                default => '; ' . Figures::count($hidden) . ' of the slowest statements read are hidden from this role',
            },
        )];
    }

    /**
     * A setting that turns autovacuum off, marked by the check that judges it.
     *
     * @param list<Finding> $findings
     */
    private function autovacuumSetting(string $name, ?bool $on, array $findings): Figure
    {
        $mark = $on === false ? Sections::mark($findings, 'postgresql.autovacuum_off') : null;

        return new Figure($name, match ($on) {
            true => 'on',
            false => 'off',
            null => Sections::MISSING,
        }, mark: $mark, setting: true, badge: match (true) {
            $mark !== null, $on === null => null,
            $on && $this->checks->judges('postgresql.autovacuum_off') => 'ok',
            default => 'neutral',
        });
    }

    /**
     * In milliseconds, -1 when no statement is logged for its duration.
     */
    private static function logMinDuration(PostgresqlReading $postgresql): Figure
    {
        $value = self::setting($postgresql, 'log_min_duration_statement');

        return match (true) {
            $value === '-1' => new Figure('log_min_duration_statement', 'off', setting: true, badge: 'warn'),
            $value !== null && ctype_digit($value) => new Figure('log_min_duration_statement', Sections::unbroken(Figures::count((int) $value) . ' ms'), setting: true),
            default => new Figure('log_min_duration_statement', Sections::value($value), setting: true),
        };
    }

    /**
     * "2 active · 4 idle"; a limited role cannot read the state it calls unknown.
     */
    private static function states(PostgresqlReading $postgresql): ?string
    {
        $states = array_map(
            static fn(string $state, int $count): string => Figures::count($count) . ' ' . $state . ($state === 'unknown' && $postgresql->limitedRole ? ' to this role' : ''),
            array_keys($postgresql->connectionsByState),
            $postgresql->connectionsByState,
        );

        return $states === [] ? null : implode(' · ', $states);
    }

    /**
     * Such as "120 / 125,120", the counters behind a ratio.
     */
    private static function counts(Rate $rate): ?string
    {
        return $rate->value === null || $rate->part === null || $rate->total === null
            ? null
            : Figures::count((int) $rate->part) . Sections::NBSP . '/' . Sections::NBSP . Figures::count((int) $rate->total);
    }

    /**
     * The tone of a count that should stay at zero.
     *
     * @param 'warn'|'bad' $tone
     */
    private static function zero(?int $count, string $tone): ?string
    {
        return match ($count) {
            null => null,
            0 => 'ok',
            default => $tone,
        };
    }

    private static function bytes(PostgresqlReading $postgresql, string $name): string
    {
        $value = $postgresql->settings[$name] ?? null;

        return is_int($value) ? Figures::bytes($value) : Sections::value(self::setting($postgresql, $name));
    }

    private static function setting(PostgresqlReading $postgresql, string $name): ?string
    {
        $value = $postgresql->settings[$name] ?? null;

        return $value === null ? null : (string) $value;
    }

    private static function count(?int $count): ?string
    {
        return $count === null ? null : Figures::count($count);
    }
}
