<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\RedisReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class RedisDetail implements DetailInterface
{
    private const NO_LIMIT = 'no limit';
    private const IN_PROGRESS = 'in progress';

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $redis = RedisReading::of($snapshot, new \DateTimeImmutable('@' . $now));

        return Sections::of($snapshot, 'redis', $now, $reading, static fn(): array => [
            ...self::activity($redis, $snapshot, $findings),
            self::memory($redis),
            self::persistence($redis, $findings, $now),
            ...self::keyspace($redis),
            self::server($redis),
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
     *
     * @return list<FigureBox>
     */
    private static function activity(RedisReading $redis, ComponentSnapshot $snapshot, array $findings): array
    {
        $elapsed = $snapshot->delta('redis')?->elapsed;
        $pending = Sections::span(Rate::pending(), $snapshot, 'redis');
        $used = $redis->usedMemory === null ? Sections::MISSING : Figures::bytes($redis->usedMemory);

        return [
            FigureBox::ofFigures('Usage', [
                $redis->maxMemory === null
                    ? new Figure('Memory', $used, self::NO_LIMIT)
                    : Sections::percentage('Memory', $redis->memoryPercent, Sections::mark($findings, 'redis.memory'), Sections::share($redis->usedMemory, $redis->maxMemory)),
                new Figure('Clients', Sections::value(self::count($redis->clients)), $redis->clients === null ? null : 'connected'),
            ]),
            FigureBox::ofFigures('Traffic', [
                new Figure('Commands', Sections::value(Sections::rate($redis->commandsPerSecond)), Sections::span($redis->commandsPerSecond, $snapshot, 'redis')),
                new Figure('Hit rate', Sections::value(self::percent($redis->hitRate)), Sections::span($redis->hitRate, $snapshot, 'redis'), Sections::mark($findings, 'redis.hit_rate')),
                self::lately('Evicted keys', $redis->evictedLately, $redis->evictedKeys, $elapsed, $pending, Sections::mark($findings, 'redis.evictions')),
                self::lately('Refused connections', $redis->rejectedLately, $redis->rejectedConnections, $elapsed, $pending, Sections::mark($findings, 'redis.rejected_connections')),
            ]),
        ];
    }

    private static function memory(RedisReading $redis): FigureBox
    {
        $bytes = static fn(?int $bytes): string => $bytes === null ? Sections::MISSING : Figures::bytes($bytes);
        $limit = match (true) {
            $redis->maxMemory !== null => Figures::bytes($redis->maxMemory),
            $redis->usedMemory !== null => self::NO_LIMIT,
            default => Sections::MISSING,
        };
        $policy = match (true) {
            $redis->maxMemory === null || $redis->policy === null => null,
            $redis->policy === 'noeviction' => 'writes are refused at the limit',
            str_starts_with($redis->policy, 'allkeys-') => 'any key may be evicted at the limit',
            str_starts_with($redis->policy, 'volatile-') => 'only keys with an expiry are evicted at the limit; without any, writes are refused',
            default => null,
        };

        return FigureBox::ofFigures('Memory', [
            ...($redis->maxMemory === null ? [] : [new Figure('Used', $bytes($redis->usedMemory))]),
            new Figure('Peak', $bytes($redis->peakMemory), $redis->peakMemory === null ? null : RedisReading::SINCE_START),
            new Figure('Limit', $limit),
            new Figure('Policy', Sections::value($redis->policy), $policy),
        ]);
    }

    /**
     * @param list<Finding> $findings
     */
    private static function persistence(RedisReading $redis, array $findings, int $now): FigureBox
    {
        $figures = [
            new Figure('Last RDB snapshot', $redis->rdbInProgress ? self::IN_PROGRESS : Sections::value($redis->rdbStatus), mark: Sections::mark($findings, 'redis.rdb_failed')),
            new Figure('Last saved', $redis->lastSaveAt === null ? Sections::MISSING : Sections::unbroken(Format::ago($redis->lastSaveAt, $now))),
            new Figure('Changes not saved', Sections::value(self::count($redis->unsavedChanges))),
            new Figure('AOF', $redis->aofEnabled ? 'on' : 'off'),
        ];

        if ($redis->aofEnabled) {
            $figures[] = new Figure('Last AOF rewrite', $redis->aofInProgress ? self::IN_PROGRESS : Sections::value($redis->aofStatus), mark: Sections::mark($findings, 'redis.aof_failed'));
        }

        return FigureBox::ofFigures('Persistence', $figures);
    }

    /**
     * @return list<FigureBox>
     */
    private static function keyspace(RedisReading $redis): array
    {
        if ($redis->databases === []) {
            return [];
        }

        return [FigureBox::ofFigures('Keyspace', array_map(static fn(array $database): Figure => new Figure(
            $database['name'],
            Format::number($database['keys']),
            $database['expires'] === null ? null : Format::number($database['expires']) . ' with an expiry',
            setting: true,
        ), $redis->databases))];
    }

    private static function server(RedisReading $redis): FigureBox
    {
        return FigureBox::ofFigures('Server', [
            new Figure('Mode', Sections::value($redis->mode)),
            new Figure('Role', Sections::value($redis->role)),
            new Figure('Uptime', $redis->uptime === null || $redis->uptime < 0 ? Sections::MISSING : Sections::duration($redis->uptime)),
        ]);
    }

    /**
     * A counter between the last two samples, or what it waits for.
     *
     * @param ?string $pending what a rate without second sample says
     */
    private static function lately(string $label, ?int $lately, ?int $counter, ?int $elapsed, ?string $pending, ?Mark $mark): Figure
    {
        return new Figure($label, Sections::value(self::count($lately)), match (true) {
            $lately !== null && $elapsed !== null => Figures::lastSeconds($elapsed),
            $counter !== null => $pending,
            default => null,
        }, $mark);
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
