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
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareTick;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\RedisChecks;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\RedisReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class RedisDetail implements DetailInterface
{
    private const IN_PROGRESS = 'in progress';
    private const MEMORY_WORDS = ['Healthy', 'Almost full', 'Full'];
    private const HIT_RATE_WORDS = ['Efficient', 'Low cache efficiency', 'Low cache efficiency'];

    public function __construct(
        private readonly StackChecks $checks,
    ) {}

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $redis = RedisReading::of($snapshot, new \DateTimeImmutable('@' . $now));

        return Sections::of($snapshot, 'redis', $now, $reading, fn(): array => [
            self::server($redis, $instance, $snapshot, $findings, $now),
            new DetailRow([$this->memory($redis, $snapshot, $findings)]),
            new DetailRow([$this->connections($redis, $snapshot, $findings)]),
            new DetailRow([$this->commands($redis, $snapshot, $findings)]),
            ...self::keys($redis),
        ]);
    }

    /**
     * The product and its number, such as "Valkey 8.0.1".
     */
    public static function version(RedisReading $redis): ?string
    {
        return $redis->product === null || $redis->version === null ? null : $redis->product . ' ' . $redis->version;
    }

    /**
     * The version and the persistence, and beside the rest what the server is and how it is set.
     *
     * @param list<Finding> $findings
     */
    private static function server(RedisReading $redis, InstanceState $instance, ComponentSnapshot $snapshot, array $findings, int $now): DetailRow
    {
        $product = $redis->product ?? 'Redis';
        $dates = EndOfLife::dates($snapshot->data($product === 'Valkey' ? 'eol.valkey' : 'eol.redis'), $redis->version);
        $support = Sections::support($redis->support, $dates, $now);
        $supported = $support === null ? [] : Sections::supportFigures($dates, $now);
        $up = $redis->uptime !== null && $redis->uptime >= 0 ? $redis->uptime : null;

        return new DetailRow([
            new DetailCard(
                DetailCard::VERSION,
                'Version',
                [new DetailZone([new BigValue('Version', Sections::value($redis->version)), ...($supported === [] ? [] : [new FigureList($supported)])])],
                badges: $support === null ? [] : [new ValueBadge($support->text, $support->tone)],
            ),
            new DetailCard('persistence', 'Persistence', [
                new DetailZone([new FigureList([
                    new Figure('Last save', $redis->lastSaveAt === null ? Sections::MISSING : Sections::unbroken(Format::ago($redis->lastSaveAt, $now))),
                    self::status('Status', $redis->rdbStatus, $redis->rdbInProgress, Sections::mark($findings, 'redis.rdb_failed')),
                    new Figure('Unsaved changes', self::count($redis->unsavedChanges)),
                ], 'RDB')]),
                new DetailZone([new FigureList([
                    new Figure('State', $redis->aofEnabled ? 'on' : 'off', badge: $redis->aofEnabled ? 'ok' : 'neutral'),
                    ...($redis->aofEnabled ? [
                        self::status('Last rewrite', $redis->aofStatus, $redis->aofInProgress, Sections::mark($findings, 'redis.aof_failed')),
                        new Figure('File size', $redis->aofSize === null ? Sections::MISSING : Figures::bytes($redis->aofSize)),
                    ] : []),
                ], 'AOF')]),
            ], weight: 2),
            new DetailCard('information', $product . ' information', [new DetailZone([new FigureList([
                ...($instance->server === null ? [] : [new Figure('Address', $instance->server->address, cut: true)]),
                new Figure('Mode', Sections::value($redis->mode)),
                new Figure('Role', Sections::value($redis->role)),
                new Figure('Connected replicas', self::count($redis->connectedReplicas)),
                new Figure('Uptime', $up === null ? Sections::MISSING : Sections::duration($up)),
                ...($up === null ? [] : [new Figure('Started', Sections::moment(($snapshot->result('redis')->collectedAt ?? $now) - $up, $now))]),
            ])])], aside: true),
            new DetailCard('config', 'Config', [
                new DetailZone([new FigureList([
                    match (true) {
                        $redis->maxMemory !== null => new Figure('maxmemory', Figures::bytes($redis->maxMemory), setting: true),
                        $redis->usedMemory !== null => new Figure('maxmemory', 'no limit', setting: true, badge: 'warn'),
                        default => new Figure('maxmemory', setting: true),
                    },
                    new Figure('maxmemory-policy', Sections::value($redis->policy), self::policy($redis), setting: true),
                ], 'Memory')]),
                new DetailZone([new FigureList([
                    new Figure('maxclients', self::count($redis->maxClients), setting: true),
                ], 'Connections')]),
            ], aside: true),
        ]);
    }

    /**
     * Under a limit, the usage as an arc and, beside it, a bar that marks the peak before that limit. Without a
     * limit there is nothing to fill: the memory used is a count, and the peak a line.
     *
     * @param list<Finding> $findings
     */
    private function memory(RedisReading $redis, ComponentSnapshot $snapshot, array $findings): DetailCard
    {
        $bytes = static fn(?int $bytes): string => $bytes === null ? Sections::MISSING : Figures::bytes($bytes);
        $peak = $redis->peakMemory;
        $rss = new Figure('RSS', $bytes($redis->rssMemory), $redis->rssMemory === null ? null : 'the memory the system gives to the server');
        $evicted = self::lately(
            'Evicted keys',
            $redis->evictedLately,
            $redis->evictedKeys,
            $snapshot->delta('redis')?->elapsed,
            Sections::span(Rate::pending(), $snapshot, 'redis'),
            Sections::mark($findings, 'redis.evictions'),
            $this->checks->judges('redis.evictions'),
        );

        if ($redis->maxMemory === null || $redis->usedMemory === null) {
            return new DetailCard('memory', 'Memory', [
                new DetailZone([new BigValue('Used memory', $bytes($redis->usedMemory), labelled: true)]),
                new DetailZone([new FigureList([new Figure('Peak', $bytes($peak), $peak === null ? null : RedisReading::SINCE_START), $rss, $evicted], narrow: true)], 2),
            ]);
        }

        $usage = Sections::gauge(
            'Memory usage',
            $redis->memoryPercent,
            $this->checks->judges('redis.memory') && RedisChecks::judgesMemory($redis),
            Sections::mark($findings, 'redis.memory'),
            self::MEMORY_WORDS,
            Sections::usedOf($redis->usedMemory, $redis->maxMemory),
        );
        $limit = self::atTheLimit($redis);

        return new DetailCard('memory', 'Memory', [
            new DetailZone([$usage]),
            new DetailZone([
                new ShareBar(
                    'Memory',
                    [
                        new SharePart('used', 'Used', $redis->usedMemory, Figures::bytes($redis->usedMemory)),
                        new SharePart('free', 'Limit', max(0, $redis->maxMemory - $redis->usedMemory), Figures::bytes($redis->maxMemory), 'maxmemory', bare: true),
                    ],
                    $usage->tone,
                    tick: $peak === null ? null : new ShareTick('Peak', $peak, Figures::bytes($peak), 'the most memory used ' . RedisReading::SINCE_START),
                ),
                new FigureList([$rss, $evicted, ...($limit === null ? [] : [$limit])], narrow: true),
            ], 2),
        ]);
    }

    /**
     * @param list<Finding> $findings
     */
    private function connections(RedisReading $redis, ComponentSnapshot $snapshot, array $findings): DetailCard
    {
        $clients = $redis->clients;
        $limit = $redis->maxClients;
        $sinceStart = static fn(string $label, ?int $count, string $what): Figure => new Figure($label, self::count($count), $count === null ? null : $what . RedisReading::SINCE_START);

        return new DetailCard('connections', 'Connections', [
            new DetailZone([$clients === null || $limit === null
                ? new BigValue('Connected clients', self::count($clients), labelled: true)
                : Sections::unjudged('Connection usage', $redis->clientsPercent, Sections::fraction($clients, $limit), 'of maxclients')]),
            new DetailZone([new FigureList([
                new Figure('Blocked clients', self::count($redis->blockedClients), $redis->blockedClients === null ? null : 'waiting on a blocking command, such as BLPOP'),
                self::lately(
                    'Refused connections',
                    $redis->rejectedLately,
                    $redis->rejectedConnections,
                    $snapshot->delta('redis')?->elapsed,
                    Sections::span(Rate::pending(), $snapshot, 'redis'),
                    Sections::mark($findings, 'redis.rejected_connections'),
                    $this->checks->judges('redis.rejected_connections'),
                ),
            ])], aligned: true),
            new DetailZone([new FigureList([
                $sinceStart('Received', $redis->connectionsReceived, 'connections accepted '),
                $sinceStart('Failed logins', $redis->failedLogins, 'authentications refused '),
            ], 'Since ' . ($redis->product ?? 'Redis') . ' started')]),
        ]);
    }

    /**
     * @param list<Finding> $findings
     */
    private function commands(RedisReading $redis, ComponentSnapshot $snapshot, array $findings): DetailCard
    {
        $hitRate = $redis->hitRate;
        $counted = $hitRate->value !== null && $hitRate->part !== null && $hitRate->total !== null;
        $span = Sections::span($hitRate, $snapshot, 'redis');
        $lookups = static fn(string $label, ?int $count): Figure => new Figure($label, self::count($count), $count === null ? null : $span);
        $sinceStart = static fn(string $label, ?int $count): Figure => new Figure($label, self::count($count), $count === null ? null : RedisReading::SINCE_START);

        return new DetailCard('commands', 'Commands', [
            new DetailZone([new BigValue('Commands per second', Sections::value(Sections::rate($redis->commandsPerSecond)), labelled: true, hint: Sections::span($redis->commandsPerSecond, $snapshot, 'redis'))]),
            new DetailZone([Sections::gauge(
                'Hit rate',
                $hitRate->value,
                $this->checks->judges('redis.hit_rate') && RedisChecks::judgesHitRate($redis, $snapshot->delta('redis')?->elapsed),
                Sections::mark($findings, 'redis.hit_rate'),
                self::HIT_RATE_WORDS,
                hint: $span,
            )]),
            new DetailZone([
                new FigureList([
                    $lookups('Hits', $counted ? (int) $hitRate->part : null),
                    $lookups('Misses', $counted ? (int) $hitRate->total - (int) $hitRate->part : null),
                ]),
                new FigureList([
                    $sinceStart('Expired keys', $redis->expiredKeys),
                    $sinceStart('Error replies', $redis->errorReplies),
                ], 'Since ' . ($redis->product ?? 'Redis') . ' started'),
            ]),
        ]);
    }

    /**
     * The keys of each database, those that expire and how long they still live on average.
     *
     * @return list<Table>
     */
    private static function keys(RedisReading $redis): array
    {
        if ($redis->databases === []) {
            return [];
        }

        return [new Table(
            'redis-keys',
            'Keys',
            [
                new Column('database', 'Database', false),
                new Column('keys', 'Keys'),
                new Column('expiring', 'Expiring', definition: 'the keys that have an expiry'),
                new Column('ttl', 'Avg TTL', definition: 'how long the keys that expire still live, on average'),
            ],
            array_map(static fn(array $database): Row => new Row($database['name'], [
                'database' => new Cell($database['name'], kind: 'code'),
                'keys' => new Cell(Format::number($database['keys'])),
                'expiring' => new Cell($database['expires'] === null ? Sections::MISSING : Format::number($database['expires'])),
                'ttl' => new Cell($database['averageTtl'] === null || $database['averageTtl'] <= 0 ? Sections::MISSING : Sections::duration(intdiv($database['averageTtl'], 1000))),
            ]), $redis->databases),
            noun: 'database',
        )];
    }

    private static function policy(RedisReading $redis): ?string
    {
        return match (true) {
            $redis->maxMemory === null || $redis->policy === null => null,
            $redis->policy === 'noeviction' => 'writes are refused at the limit',
            str_starts_with($redis->policy, 'allkeys-') => 'any key may be evicted at the limit',
            str_starts_with($redis->policy, 'volatile-') => 'only keys with an expiry are evicted at the limit; without any, writes are refused',
            default => null,
        };
    }

    /**
     * What the policy does once the memory reaches its limit, in words.
     */
    private static function atTheLimit(RedisReading $redis): ?Figure
    {
        return match (true) {
            $redis->maxMemory === null || $redis->policy === null => null,
            $redis->policy === 'noeviction' => new Figure('At the limit', 'writes are refused', 'maxmemory-policy noeviction'),
            $redis->refusesWrites => new Figure('At the limit', 'writes are refused', 'maxmemory-policy ' . $redis->policy . ', and no key has an expiry'),
            str_starts_with($redis->policy, 'allkeys-') => new Figure('At the limit', 'keys are evicted', 'maxmemory-policy ' . $redis->policy . ': any key may be evicted'),
            str_starts_with($redis->policy, 'volatile-') => new Figure('At the limit', 'keys are evicted', 'maxmemory-policy ' . $redis->policy . ': only keys with an expiry are evicted'),
            default => null,
        };
    }

    /**
     * The state of the last snapshot or rewrite: in progress, or its status, in the tag of its check once raised.
     */
    private static function status(string $label, ?string $status, bool $inProgress, ?Mark $mark): Figure
    {
        if ($inProgress) {
            return new Figure($label, self::IN_PROGRESS);
        }

        return new Figure($label, Sections::value($status), mark: $mark, badge: $mark === null && $status === 'ok' ? 'ok' : null);
    }

    /**
     * A counter between the last two samples, or what it waits for, in the tag of its check once raised.
     *
     * @param ?string $pending what a rate without second sample says
     */
    private static function lately(string $label, ?int $lately, ?int $counter, ?int $elapsed, ?string $pending, ?Mark $mark, bool $judged): Figure
    {
        return new Figure($label, self::count($lately), match (true) {
            $lately !== null && $elapsed !== null => Figures::lastSeconds($elapsed),
            $counter !== null => $pending,
            default => null,
        }, $mark, badge: $mark === null && $judged && $lately === 0 ? 'ok' : null);
    }

    private static function count(?int $count): string
    {
        return $count === null ? Sections::MISSING : Figures::count($count);
    }
}
