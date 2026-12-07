<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailTab;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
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

        return [
            ...Sections::of($snapshot, 'postgresql.settings', $now, $reading, fn(): array => [$this->server($postgresql, $instance, $snapshot, $findings, $now)]),
            ...Sections::of($snapshot, 'postgresql', $now, $reading, fn(): array => $this->activity($postgresql, $snapshot, $findings)),
            ...Sections::of($snapshot, 'postgresql.database', $now, $reading, static fn(): array => [self::tables($postgresql, $instance->detail, $findings)]),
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
     * Those of the whole server.
     */
    private static function connections(PostgresqlReading $postgresql): ?string
    {
        if ($postgresql->serverConnections === null) {
            return null;
        }

        return $postgresql->maxConnections === null
            ? Figures::count($postgresql->serverConnections)
            : Figures::count($postgresql->serverConnections) . Sections::NBSP . '/' . Sections::NBSP . Figures::count($postgresql->maxConnections);
    }

    /**
     * @param list<Finding> $findings
     */
    private function server(PostgresqlReading $postgresql, InstanceState $instance, ComponentSnapshot $snapshot, array $findings, int $now): DetailRow
    {
        $support = Sections::support($postgresql->support, EndOfLife::dates($snapshot->data('eol.postgresql'), $postgresql->version), $now);
        $hidden = Sections::mark($findings, 'postgresql.limited_role');

        return new DetailRow([
            new DetailColumn([
                new DetailCard(DetailCard::VERSION, 'Version', [new DetailZone([new BigValue('Version', Sections::value($postgresql->version), $postgresql->build)])], badges: $support === null ? [] : [$support]),
                new DetailCard('shared-buffers', 'Shared buffers', [new DetailZone([new BigValue('shared_buffers', self::bytes($postgresql, 'shared_buffers'))])]),
            ], 2),
            new DetailCard('settings', 'Settings', tabs: [
                new DetailTab('Memory & WAL', [new FigureList([
                    new Figure('max_connections', Sections::value(self::count($postgresql->maxConnections)), setting: true),
                    new Figure('effective_cache_size', self::bytes($postgresql, 'effective_cache_size'), setting: true),
                    new Figure('work_mem', self::bytes($postgresql, 'work_mem'), setting: true),
                    new Figure('maintenance_work_mem', self::bytes($postgresql, 'maintenance_work_mem'), setting: true),
                    new Figure('wal_level', Sections::value(self::setting($postgresql, 'wal_level')), setting: true),
                    new Figure('max_wal_size', self::bytes($postgresql, 'max_wal_size'), setting: true),
                    new Figure('checkpoint_completion_target', Sections::value(self::setting($postgresql, 'checkpoint_completion_target')), setting: true),
                ])]),
                new DetailTab('Planner & maintenance', [new FigureList([
                    new Figure('random_page_cost', Sections::value(self::setting($postgresql, 'random_page_cost')), setting: true),
                    new Figure('effective_io_concurrency', Sections::value(self::setting($postgresql, 'effective_io_concurrency')), setting: true),
                    $this->autovacuumSetting('autovacuum', $postgresql->autovacuum, $findings),
                    new Figure('autovacuum_vacuum_scale_factor', Sections::value(self::setting($postgresql, 'autovacuum_vacuum_scale_factor')), setting: true),
                    $this->autovacuumSetting('track_counts', $postgresql->trackCounts, $findings),
                    self::logMinDuration($postgresql),
                ])]),
            ], bounded: true, weight: 3),
            new DetailCard('information', 'PostgreSQL information', [new DetailZone([new FigureList([
                ...($instance->server === null ? [] : [new Figure('Address', $instance->server->address, cut: true)]),
                new Figure('Time zone', Sections::value(self::setting($postgresql, 'TimeZone'))),
                new Figure(
                    'Hidden sessions',
                    Sections::value(self::count($postgresql->hiddenSessions)),
                    $postgresql->hiddenSessions === null ? null : 'sessions of other roles this role cannot read',
                    $hidden,
                    badge: $hidden === null && $postgresql->hiddenSessions === 0 ? 'ok' : null,
                ),
            ])])], bounded: true, weight: 3),
        ]);
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<DetailRow|Notice|Table>
     */
    private function activity(PostgresqlReading $postgresql, ComponentSnapshot $snapshot, array $findings): array
    {
        $elapsed = $snapshot->delta('postgresql')?->elapsed;
        $rollbacks = $postgresql->rollbackRate;
        $hitRate = $postgresql->cacheHitRate;
        $fromDisk = $hitRate->value === null || $hitRate->part === null || $hitRate->total === null ? null : (int) ($hitRate->total - $hitRate->part);
        $sinceReset = static fn(?int $count): ?string => $count === null ? null : self::SINCE_RESET;

        return [
            new DetailRow([new DetailCard('activity', 'Connections and activity', [
                new DetailZone([
                    Sections::gauge(
                        'Connection usage',
                        $postgresql->connectionsPercent,
                        $this->checks->judges('postgresql.connections'),
                        Sections::mark($findings, 'postgresql.connections'),
                        ['Available capacity', 'High usage', 'Connection limit risk'],
                        self::connections($postgresql),
                        match (true) {
                            $postgresql->serverConnections === null => null,
                            $postgresql->maxConnections === null => 'every database of the server, connection limit unknown',
                            default => 'every database of the server',
                        },
                    ),
                    new FigureList([
                        new Figure('This database', Sections::value(self::count($postgresql->databaseConnections)), self::states($postgresql)),
                        new Figure('Active', Sections::value(self::count($postgresql->databaseConnections === null ? null : $postgresql->connectionsByState['active'] ?? 0)), $postgresql->limitedRole && $postgresql->databaseConnections !== null ? PostgresqlReading::READABLE : null),
                    ]),
                ], 3),
                new DetailZone([new BigValue('Transactions', Sections::value(Sections::rate($postgresql->transactionsPerSecond)), labelled: true, hint: Sections::span($postgresql->transactionsPerSecond, $snapshot, 'postgresql'))], 2),
                new DetailZone([Sections::gauge(
                    'Rollbacks',
                    $rollbacks->value,
                    $this->checks->judges('postgresql.rollbacks') && PostgresqlChecks::judgesRollbacks($postgresql, $elapsed),
                    Sections::mark($findings, 'postgresql.rollbacks'),
                    ['Healthy', 'High rollback rate', 'High rollback rate'],
                    self::counts($rollbacks),
                    Sections::span($rollbacks, $snapshot, 'postgresql'),
                )], 2),
            ])]),
            new DetailRow([new DetailCard('cache', 'Cache and I/O', [
                new DetailZone([
                    Sections::gauge(
                        'Cache hit rate',
                        $hitRate->value,
                        $this->checks->judges('postgresql.cache_hit_rate') && PostgresqlChecks::judgesCacheHitRate($postgresql),
                        Sections::mark($findings, 'postgresql.cache_hit_rate'),
                        ['Optimal', 'Poor cache efficiency', 'Poor cache efficiency'],
                        $fromDisk === null ? null : Figures::count($fromDisk) . ' ' . ($fromDisk === 1 ? 'miss' : 'misses'),
                        Sections::span($hitRate, $snapshot, 'postgresql'),
                    ),
                    new FigureList([
                        new Figure('Disk reads', Sections::value(Sections::rate($postgresql->diskReadsPerSecond)), Sections::span($postgresql->diskReadsPerSecond, $snapshot, 'postgresql')),
                    ]),
                ], 3),
                new DetailZone([new FigureList([
                    new Figure('Written', Sections::value(Sections::rate($postgresql->rowsWrittenPerSecond)), Sections::span($postgresql->rowsWrittenPerSecond, $snapshot, 'postgresql')),
                    new Figure('Inserted', Sections::value(self::count($postgresql->rows['inserted'] ?? null)), $sinceReset($postgresql->rows['inserted'] ?? null)),
                    new Figure('Updated', Sections::value(self::count($postgresql->rows['updated'] ?? null)), $sinceReset($postgresql->rows['updated'] ?? null)),
                    new Figure('Deleted', Sections::value(self::count($postgresql->rows['deleted'] ?? null)), $sinceReset($postgresql->rows['deleted'] ?? null)),
                ], 'Rows')], 2),
                new DetailZone([new FigureList([
                    new Figure('Temporary files', Sections::value(self::count($postgresql->temporaryFiles)), $sinceReset($postgresql->temporaryFiles), badge: self::zero($postgresql->temporaryFiles, 'warn')),
                    new Figure('Temporary bytes', $postgresql->temporaryBytes === null ? Sections::MISSING : Figures::bytes($postgresql->temporaryBytes), $sinceReset($postgresql->temporaryBytes)),
                    new Figure('Deadlocks', Sections::value(self::count($postgresql->deadlocks)), $sinceReset($postgresql->deadlocks), badge: self::zero($postgresql->deadlocks, 'bad')),
                ], 'Temporary files and deadlocks')], 2),
            ])]),
            ...self::sessions($postgresql, $findings),
        ];
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<DetailRow|Notice|Table>
     */
    private static function sessions(PostgresqlReading $postgresql, array $findings): array
    {
        $sections = [];

        if ($postgresql->limitedRole) {
            $hidden = (int) $postgresql->hiddenSessions;
            $sections[] = new Notice('info', 'This role cannot read the sessions of other roles', sprintf(
                'PostgreSQL counts the %s in this database, but hides %s from it: the oldest transaction, the sessions idle in a transaction and the waits below only cover the sessions it can read. Grant it the pg_monitor role to see them all.',
                $hidden === 1 ? '1 session of another role' : Figures::count($hidden) . ' sessions of other roles',
                $hidden === 1 ? 'its state, its transaction and its waits' : 'their state, their transaction and their waits',
            ));
        }

        $readable = static fn(?string $hint): ?string => match (true) {
            !$postgresql->limitedRole => $hint,
            $hint === null => PostgresqlReading::READABLE,
            default => $hint . ', ' . PostgresqlReading::READABLE,
        };

        $sections[] = new DetailRow([new DetailCard('sessions', 'Sessions and locks', [
            new DetailZone([new BigValue(
                'Blocked sessions',
                Sections::value(self::count($postgresql->blockedSessions)),
                labelled: true,
                mark: Sections::mark($findings, 'postgresql.blocked_sessions'),
                hint: $readable($postgresql->longestBlock === null ? null : 'the longest for ' . Figures::duration($postgresql->longestBlock)),
            )]),
            new DetailZone([new BigValue(
                'Oldest transaction',
                $postgresql->oldestTransaction === null ? Sections::MISSING : Figures::duration($postgresql->oldestTransaction),
                labelled: true,
                hint: $readable(null),
            )]),
            new DetailZone([new BigValue(
                'Idle in a transaction',
                Sections::value(self::count($postgresql->idleInTransaction)),
                labelled: true,
                mark: Sections::mark($findings, 'postgresql.idle_in_transaction'),
                hint: $readable($postgresql->oldestIdleInTransaction === null ? null : 'the oldest for ' . Figures::duration($postgresql->oldestIdleInTransaction)),
            )]),
        ])]);

        if ($postgresql->blocked === []) {
            return $sections;
        }

        $sections[] = new Table(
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
        );

        return $sections;
    }

    /**
     * @param list<Finding> $findings
     */
    private static function tables(PostgresqlReading $postgresql, ?string $database, array $findings): DetailRow
    {
        $bytes = static fn(?int $bytes): string => $bytes === null ? Sections::MISSING : Figures::bytes($bytes);

        return new DetailRow([new DetailCard('tables', 'Tables', [
            new DetailZone([new FigureList([
                new Figure('Schema', Sections::value($postgresql->schema)),
                new Figure('Tables', Sections::value(self::count($postgresql->tables))),
                new Figure(
                    'Dead rows',
                    $postgresql->deadRowsPercent === null ? Sections::MISSING : Figures::percent($postgresql->deadRowsPercent),
                    $postgresql->deadRowsPercent === null || $postgresql->deadRows === null || $postgresql->liveRows === null ? null : Figures::count($postgresql->deadRows) . ' of ' . Figures::count($postgresql->deadRows + $postgresql->liveRows) . ' rows',
                    Sections::mark($findings, 'postgresql.dead_rows'),
                ),
            ])]),
            new DetailZone([new FigureList([
                new Figure('Database size', $bytes($postgresql->databaseSize), $database === null || $database === '' ? 'every schema included' : 'every schema of ' . $database),
                new Figure('Table size', $bytes($postgresql->tablesSize), 'indexes included'),
                new Figure('Index size', $bytes($postgresql->indexesSize)),
            ])]),
        ])]);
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
