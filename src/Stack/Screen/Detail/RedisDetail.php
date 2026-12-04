<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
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
            new DetailRow([$this->memory($redis, $findings)]),
            new DetailRow([$this->performance($redis, $snapshot, $findings)]),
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
     * @param list<Finding> $findings
     */
    private static function server(RedisReading $redis, InstanceState $instance, ComponentSnapshot $snapshot, array $findings, int $now): DetailRow
    {
        $product = $redis->product ?? 'Redis';
        $support = Sections::support(
            $redis->support,
            EndOfLife::dates($snapshot->data($product === 'Valkey' ? 'eol.valkey' : 'eol.redis'), $redis->version),
            $now,
        );

        return new DetailRow([
            new DetailColumn([
                new DetailCard(DetailCard::VERSION, $product . ' version', [new DetailZone([new BigValue('Version', Sections::value($redis->version))])], badges: $support === null ? [] : [$support]),
                new DetailCard('mode', 'Execution mode', [new DetailZone([new BigValue('Mode', Sections::value($redis->mode))])]),
            ], 2),
            new DetailCard('information', $product . ' information', [new DetailZone([
                new FigureList([
                    ...($instance->server === null ? [] : [new Figure('Address', $instance->server->address)]),
                    match (true) {
                        $redis->maxMemory !== null => new Figure('Max memory', Figures::bytes($redis->maxMemory)),
                        $redis->usedMemory !== null => new Figure('Max memory', 'no limit', badge: 'warn'),
                        default => new Figure('Max memory'),
                    },
                    new Figure('Max memory policy', Sections::value($redis->policy), self::policy($redis)),
                    new Figure('Port', $redis->port === null ? Sections::MISSING : (string) $redis->port),
                    new Figure('Uptime', $redis->uptime === null || $redis->uptime < 0 ? Sections::MISSING : Sections::duration($redis->uptime)),
                ]),
                new FigureList([
                    new Figure('Role', Sections::value($redis->role)),
                    new Figure('Connected replicas', self::count($redis->connectedReplicas)),
                ], 'Replication'),
            ])], weight: 3),
            new DetailCard('persistence', 'Persistence', [new DetailZone([
                new FigureList([
                    new Figure('Last save', $redis->lastSaveAt === null ? Sections::MISSING : Sections::unbroken(Format::ago($redis->lastSaveAt, $now))),
                    new Figure('Unsaved changes', self::count($redis->unsavedChanges)),
                    self::status('Last save status', $redis->rdbStatus, $redis->rdbInProgress, Sections::mark($findings, 'redis.rdb_failed')),
                ]),
                new FigureList([
                    new Figure('AOF', $redis->aofEnabled ? 'on' : 'off', badge: $redis->aofEnabled ? 'ok' : 'neutral'),
                    ...($redis->aofEnabled ? [
                        self::status('Last rewrite status', $redis->aofStatus, $redis->aofInProgress, Sections::mark($findings, 'redis.aof_failed')),
                        new Figure('AOF file size', $redis->aofSize === null ? Sections::MISSING : Figures::bytes($redis->aofSize)),
                    ] : []),
                ]),
            ])], weight: 3),
        ]);
    }

    /**
     * @param list<Finding> $findings
     */
    private function memory(RedisReading $redis, array $findings): DetailCard
    {
        $bytes = static fn(?int $bytes): string => $bytes === null ? Sections::MISSING : Figures::bytes($bytes);
        $zones = [
            new DetailZone([$redis->maxMemory === null
                ? new BigValue('Used memory', $bytes($redis->usedMemory), $redis->usedMemory === null ? null : 'no max memory', labelled: true)
                : Sections::gauge(
                    'Memory usage',
                    $redis->memoryPercent,
                    $this->checks->judges('redis.memory') && RedisChecks::judgesMemory($redis),
                    Sections::mark($findings, 'redis.memory'),
                    self::MEMORY_WORDS,
                    Sections::usedOf($redis->usedMemory, $redis->maxMemory),
                )]),
            new DetailZone([new FigureList([
                new Figure('Peak', $bytes($redis->peakMemory), $redis->peakMemory === null ? null : RedisReading::SINCE_START),
                new Figure('RSS', $bytes($redis->rssMemory), $redis->rssMemory === null ? null : 'the memory the system gives to the server'),
            ])]),
        ];

        if ($redis->databases !== []) {
            $zones[] = new DetailZone([new FigureList(array_map(static fn(array $database): Figure => new Figure(
                $database['name'],
                self::keys($database['keys'], $database['expires']),
                $database['averageTtl'] === null || $database['averageTtl'] <= 0 ? null : 'average TTL ' . Sections::duration(intdiv($database['averageTtl'], 1000)),
                setting: true,
            ), $redis->databases), 'Keys')], 2);
        }

        return new DetailCard('memory', 'Memory', $zones);
    }

    /**
     * @param list<Finding> $findings
     */
    private function performance(RedisReading $redis, ComponentSnapshot $snapshot, array $findings): DetailCard
    {
        $elapsed = $snapshot->delta('redis')?->elapsed;
        $pending = Sections::span(Rate::pending(), $snapshot, 'redis');
        $hitRate = $redis->hitRate;
        $evictions = Sections::mark($findings, 'redis.evictions');
        $rejections = Sections::mark($findings, 'redis.rejected_connections');

        return new DetailCard('performance', 'Performance', [
            new DetailZone([new BigValue('Commands per second', Sections::value(Sections::rate($redis->commandsPerSecond)), labelled: true, hint: Sections::span($redis->commandsPerSecond, $snapshot, 'redis'))]),
            new DetailZone([Sections::gauge(
                'Hit rate',
                $hitRate->value,
                $this->checks->judges('redis.hit_rate') && RedisChecks::judgesHitRate($redis, $elapsed),
                Sections::mark($findings, 'redis.hit_rate'),
                self::HIT_RATE_WORDS,
                self::lookups($hitRate),
                Sections::span($hitRate, $snapshot, 'redis'),
            )]),
            new DetailZone([new FigureList([
                new Figure('Clients connected', self::count($redis->clients)),
                self::lately('Evicted keys', $redis->evictedLately, $redis->evictedKeys, $elapsed, $pending, $evictions, $this->checks->judges('redis.evictions')),
                self::lately('Refused connections', $redis->rejectedLately, $redis->rejectedConnections, $elapsed, $pending, $rejections, $this->checks->judges('redis.rejected_connections')),
                new Figure('Error replies', self::count($redis->errorReplies), $redis->errorReplies === null ? null : RedisReading::SINCE_START, badge: match ($redis->errorReplies) {
                    null => null,
                    0 => 'ok',
                    default => 'warn',
                }),
            ])], 2),
        ]);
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
     * Such as "1,500 keys, 1,200 expiring".
     */
    private static function keys(int $keys, ?int $expires): string
    {
        $written = Format::number($keys) . ' ' . ($keys === 1 ? 'key' : 'keys');

        return $expires === null ? $written : $written . ', ' . Format::number($expires) . ' expiring';
    }

    /**
     * Such as "9,140 hits, 1,810 misses", the lookups behind a hit rate.
     */
    private static function lookups(Rate $rate): ?string
    {
        if ($rate->value === null || $rate->part === null || $rate->total === null) {
            return null;
        }

        $hits = (int) $rate->part;
        $misses = (int) $rate->total - $hits;

        return Figures::count($hits) . ' ' . ($hits === 1 ? 'hit' : 'hits') . ', ' . Figures::count($misses) . ' ' . ($misses === 1 ? 'miss' : 'misses');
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
