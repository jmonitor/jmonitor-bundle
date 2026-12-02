<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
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

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $postgresql = PostgresqlReading::of($snapshot, new \DateTimeImmutable('@' . $now));

        return [
            ...Sections::of($snapshot, 'postgresql', $now, $reading, static fn(): array => self::activity($postgresql, $snapshot, $findings)),
            ...Sections::of($snapshot, 'postgresql.database', $now, $reading, static fn(): array => [self::tables($postgresql, $instance->detail, $findings)]),
            ...Sections::of($snapshot, 'postgresql.settings', $now, $reading, static fn(): array => [self::settings($postgresql, $findings)]),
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
     *
     * @return list<FigureBox|Notice|Table>
     */
    private static function activity(PostgresqlReading $postgresql, ComponentSnapshot $snapshot, array $findings): array
    {
        $mark = Sections::mark($findings, 'postgresql.connections');

        return [
            FigureBox::ofFigures('Usage', [
                $postgresql->maxConnections === null
                    ? new Figure('Server connections', Sections::value(self::count($postgresql->serverConnections)), 'connection limit unknown', $mark)
                    : Sections::counted('Server connections', self::connections($postgresql), $postgresql->connectionsPercent, $mark, 'every database of the server'),
                new Figure('Database connections', Sections::value(self::count($postgresql->databaseConnections)), self::states($postgresql)),
            ]),
            FigureBox::ofFigures('Traffic', [
                self::rate('Transactions', Sections::rate($postgresql->transactionsPerSecond), $postgresql->transactionsPerSecond, $snapshot),
                self::rate('Rollbacks', self::percent($postgresql->rollbackRate), $postgresql->rollbackRate, $snapshot, Sections::mark($findings, 'postgresql.rollbacks')),
                self::rate('Rows written', Sections::rate($postgresql->rowsWrittenPerSecond), $postgresql->rowsWrittenPerSecond, $snapshot),
            ]),
            FigureBox::ofFigures('Cache', [
                self::rate('Cache hit rate', self::percent($postgresql->cacheHitRate), $postgresql->cacheHitRate, $snapshot, Sections::mark($findings, 'postgresql.cache_hit_rate')),
                self::rate('Disk reads', Sections::rate($postgresql->diskReadsPerSecond), $postgresql->diskReadsPerSecond, $snapshot),
                new Figure('Temporary files', Sections::value(self::count($postgresql->temporaryFiles)), $postgresql->temporaryBytes === null ? null : Figures::bytes($postgresql->temporaryBytes) . ' ' . self::SINCE_RESET),
            ]),
            ...self::sessions($postgresql, $findings),
        ];
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<FigureBox|Notice|Table>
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

        $sections[] = FigureBox::ofFigures('Sessions', [
            new Figure('Waiting for a lock', Sections::value(self::count($postgresql->blockedSessions)), $readable($postgresql->longestBlock === null ? null : 'the longest for ' . Figures::duration($postgresql->longestBlock)), Sections::mark($findings, 'postgresql.blocked_sessions')),
            new Figure('Oldest transaction', $postgresql->oldestTransaction === null ? Sections::MISSING : Figures::duration($postgresql->oldestTransaction), $readable(null)),
            new Figure('Idle in a transaction', Sections::value(self::count($postgresql->idleInTransaction)), $readable($postgresql->oldestIdleInTransaction === null ? null : 'the oldest for ' . Figures::duration($postgresql->oldestIdleInTransaction)), Sections::mark($findings, 'postgresql.idle_in_transaction')),
        ]);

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
            counted: false,
        );

        return $sections;
    }

    /**
     * @param list<Finding> $findings
     */
    private static function tables(PostgresqlReading $postgresql, ?string $database, array $findings): FigureBox
    {
        $bytes = static fn(?int $bytes): string => $bytes === null ? Sections::MISSING : Figures::bytes($bytes);

        return FigureBox::ofFigures('Tables', [
            new Figure('Schema', Sections::value($postgresql->schema)),
            new Figure('Tables', Sections::value(self::count($postgresql->tables))),
            new Figure(
                'Dead rows',
                $postgresql->deadRowsPercent === null ? Sections::MISSING : Figures::percent($postgresql->deadRowsPercent),
                $postgresql->deadRowsPercent === null || $postgresql->deadRows === null || $postgresql->liveRows === null ? null : Figures::count($postgresql->deadRows) . ' of ' . Figures::count($postgresql->deadRows + $postgresql->liveRows) . ' rows',
                Sections::mark($findings, 'postgresql.dead_rows'),
            ),
            new Figure('Database size', $bytes($postgresql->databaseSize), $database === null || $database === '' ? 'every schema included' : 'every schema of ' . $database),
            new Figure('Table size', $bytes($postgresql->tablesSize), 'indexes included'),
            new Figure('Index size', $bytes($postgresql->indexesSize)),
        ]);
    }

    /**
     * @param list<Finding> $findings
     */
    private static function settings(PostgresqlReading $postgresql, array $findings): FigureBox
    {
        $bytes = static fn(string $name): string => is_int($postgresql->settings[$name] ?? null) ? Figures::bytes($postgresql->settings[$name]) : Sections::value(self::setting($postgresql, $name));
        $switch = static fn(?bool $on): string => match ($on) {
            true => 'on',
            false => 'off',
            null => Sections::MISSING,
        };
        $off = Sections::mark($findings, 'postgresql.autovacuum_off');

        return FigureBox::ofFigures('Settings', [
            new Figure('max_connections', Sections::value(self::count($postgresql->maxConnections)), setting: true),
            new Figure('shared_buffers', $bytes('shared_buffers'), setting: true),
            new Figure('work_mem', $bytes('work_mem'), setting: true),
            new Figure('autovacuum', $switch($postgresql->autovacuum), mark: $postgresql->autovacuum === false ? $off : null, setting: true),
            new Figure('track_counts', $switch($postgresql->trackCounts), mark: $postgresql->trackCounts === false ? $off : null, setting: true),
            new Figure('Time zone', Sections::value(self::setting($postgresql, 'TimeZone'))),
        ]);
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
            counted: false,
            hint: 'the slowest on average ' . self::SINCE_RESET . match ($hidden) {
                0 => '',
                1 => '; 1 of the slowest statements read is hidden from this role',
                default => '; ' . Figures::count($hidden) . ' of the slowest statements read are hidden from this role',
            },
        )];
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

    private static function setting(PostgresqlReading $postgresql, string $name): ?string
    {
        $value = $postgresql->settings[$name] ?? null;

        return $value === null ? null : (string) $value;
    }

    private static function rate(string $label, ?string $value, Rate $rate, ComponentSnapshot $snapshot, ?Mark $mark = null): Figure
    {
        return new Figure($label, Sections::value($value), Sections::span($rate, $snapshot, 'postgresql'), $mark);
    }

    private static function percent(Rate $rate): ?string
    {
        return $rate->value === null ? null : Figures::percent($rate->value);
    }

    private static function count(?int $count): ?string
    {
        return $count === null ? null : Figures::count($count);
    }
}
