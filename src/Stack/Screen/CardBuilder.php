<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCard;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\ApacheReading;
use Jmonitor\JmonitorBundle\Stack\Reading\FrankenPhpReading;
use Jmonitor\JmonitorBundle\Stack\Reading\MysqlReading;
use Jmonitor\JmonitorBundle\Stack\Reading\NginxReading;
use Jmonitor\JmonitorBundle\Stack\Reading\PhpReading;
use Jmonitor\JmonitorBundle\Stack\Reading\PostgresqlReading;
use Jmonitor\JmonitorBundle\Stack\Reading\RedisReading;
use Jmonitor\JmonitorBundle\Stack\Reading\ServerReading;
use Jmonitor\JmonitorBundle\Stack\Reading\SymfonyReading;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\MysqlDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\PostgresqlDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\RedisDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\Sections;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Psr\Clock\ClockInterface;

/**
 * The card of an instance: its verdict, its version and whether it could be read.
 */
final class CardBuilder
{
    public function __construct(
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @param bool $reading false when nothing more will be read for now: an instance never read is not waited for
     */
    public function card(Component $component, InstanceState $instance, StackHealth $health, ?string $path, bool $reading = true): ComponentCard
    {
        $snapshot = $instance->snapshot;
        $main = $snapshot?->result($component->value);
        $reason = self::reason($instance, $main);

        return new ComponentCard(
            $instance->id === null ? $component->value : $component->value . '.' . $instance->id,
            $instance->id === null ? $component->label() : $component->label() . ' · ' . $instance->id,
            Marks::verdict($health->verdict($component, $instance->id)),
            $snapshot === null ? null : $this->version($component, $snapshot, $reason !== null),
            $path,
            $reading && $reason === null && ($main === null || $main->state === ResultState::Pending || $main->state === ResultState::Busy),
            $reason,
            $main?->ok() === true ? $main->collectedAt : null,
            $path === null || $instance->id === null ? [] : [ScreenRequest::INSTANCE => $instance->id],
        );
    }

    /**
     * What the head of a detail says after the version: the address of the server unless the instance is named after
     * it, the age of an outdated main value, then when it is read again once its renewal failed.
     *
     * @return list<string>
     */
    public function mentions(Component $component, InstanceState $instance): array
    {
        $main = $instance->snapshot?->result($component->value);
        $age = $this->age($instance, $main);
        $retry = $age === null || $main?->error === null || $main->expiresAt === null
            ? null
            : 'next try ' . Sections::unbroken(Format::in($main->expiresAt, $this->clock->now()->getTimestamp()));

        return array_values(array_filter([$age, $retry], static fn(?string $mention): bool => $mention !== null));
    }

    /** Once its main collector failed, only a version another collector read. */
    private function version(Component $component, ComponentSnapshot $snapshot, bool $failed): ?string
    {
        if ($failed && \in_array($component, [Component::System, Component::Php, Component::Symfony, Component::Redis], true)) {
            return null;
        }

        $now = $this->clock->now();

        return match ($component) {
            Component::System => ServerReading::of($snapshot)->os,
            Component::Php => PhpReading::of($snapshot, $now)->version,
            Component::Symfony => SymfonyReading::of($snapshot, $now)->version,
            Component::FrankenPhp => FrankenPhpReading::of($snapshot)->version,
            Component::Apache => ApacheReading::of($snapshot, $now)->version,
            Component::Nginx => NginxReading::of($snapshot, $now)->version,
            Component::Mysql => MysqlDetail::version(MysqlReading::of($snapshot, $now)),
            Component::Postgresql => PostgresqlDetail::version(PostgresqlReading::of($snapshot, $now)),
            Component::Redis => RedisDetail::version(RedisReading::of($snapshot, $now)),
        };
    }

    private static function reason(InstanceState $instance, ?CollectorResult $main): ?string
    {
        return $instance->error ?? $instance->snapshot->error ?? ($main?->state === ResultState::Failed ? $main->error ?? 'no reason given' : null);
    }

    public static function address(InstanceState $instance): ?string
    {
        return $instance->server?->address === $instance->id ? null : $instance->server?->address;
    }

    /**
     * Such as "read 2 min ago", for an instance that shows an older main value.
     */
    private function age(InstanceState $instance, ?CollectorResult $main): ?string
    {
        return self::reason($instance, $main) === null && $main?->state === ResultState::Stale ? Sections::read($main->collectedAt, $this->clock->now()->getTimestamp()) : null;
    }
}
