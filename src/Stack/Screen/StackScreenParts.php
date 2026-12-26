<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\RecentMemory;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentComponent;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCard;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\ComponentState;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\StackReaderInterface;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

/**
 * What the detail of a component and the glance at the stack share.
 */
final class StackScreenParts
{
    public const READ_AGAIN = 'Read again now';

    private const ID = 'stack';

    private const NO_WEB_SERVER = 'FrankenPHP, Apache and Nginx were not found serving this page.';

    /**
     * @param ContainerInterface $services gives StackReaderInterface and StackChecks under their class names
     */
    public function __construct(
        private readonly ContainerInterface $services,
        private readonly ClockInterface $clock,
    ) {}

    public static function path(?Component $component = null): string
    {
        return $component === null ? self::ID : self::ID . '/' . $component->value;
    }

    public static function engineFailure(string $error): Notice
    {
        return new Notice('bad', 'The stack could not be read', $error);
    }

    public static function cacheOutOfOrder(): Notice
    {
        return new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown. Check the cache.app pool of the application.');
    }

    /**
     * Whether the screen asks for its rest: a value was never read, one is outdated and nothing says its renewal failed,
     * or a failure is due and could not be read again yet.
     */
    public static function followUp(StackState $state): bool
    {
        if ($state->isReading()) {
            return true;
        }

        if ($state->cache === CacheState::OutOfOrder) {
            return false;
        }

        foreach ($state->components as $component) {
            foreach ($component->instances as $instance) {
                foreach ($instance->snapshot->results ?? [] as $result) {
                    if ($result->state === ResultState::Stale && $result->error === null) {
                        return true;
                    }

                    if ($result->error !== null && $result->expiresAt !== null && $result->expiresAt <= $state->readAt && $state->cache === CacheState::Working) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether an instance has something to judge: it was read, or it is in error.
     */
    public static function tells(InstanceState $instance): bool
    {
        return $instance->snapshot !== null || $instance->error !== null;
    }

    /**
     * What was left out of the instances listed, as a sentence.
     *
     * @param bool $unavailableShown whether an instance in error is shown without being read, so that it is not one more
     */
    public static function more(StackState $state, bool $unavailableShown = false): ?string
    {
        $unread = ['connection' => 0, 'server' => 0];

        foreach ($state->components as $component) {
            $unread[$component->component->groupsByServer() ? 'server' : 'connection'] += $component->unread - ($unavailableShown ? self::unavailable($component) : 0);
        }

        $more = array_map(
            static fn(string $noun, int $count): ?string => match ($count) {
                0 => null,
                1 => '1 more ' . $noun,
                default => $count . ' more ' . $noun . 's',
            },
            array_keys($unread),
            array_values($unread),
        );

        return implode(', ', array_filter($more)) ?: null;
    }

    /**
     * The instances in error among those that were not read; their servers for a component grouped by server.
     */
    private static function unavailable(ComponentState $component): int
    {
        $read = [];
        $unavailable = [];

        foreach ($component->instances as $index => $instance) {
            $group = $component->component->groupsByServer() && $instance->server !== null ? $instance->server->key : "\0" . $index;

            if ($instance->snapshot !== null) {
                $read[$group] = true;
            } elseif ($instance->error !== null) {
                $unavailable[$group] = true;
            }
        }

        return count(array_diff_key($unavailable, $read));
    }

    /**
     * What the informative checks of a component say together: the headline of the only one, or else how many they are.
     *
     * @param list<Finding> $findings those of its instances, where one check counts once
     */
    public static function infos(array $findings): ?string
    {
        $headlines = [];

        foreach ($findings as $finding) {
            if ($finding->severity === Severity::Info) {
                $headlines[$finding->id] ??= $finding->headline;
            }
        }

        return count($headlines) > 1 ? count($headlines) . ' info checks' : (array_values($headlines)[0] ?? null);
    }

    /**
     * The tone of the worst critical or warning check of an instance, with its headline, or else the tone of its verdict,
     * with what says why the instance shows no value.
     *
     * @param list<Finding> $findings those of the instance of the card
     *
     * @return array{'ok'|'warn'|'bad'|'unknown', ?string, bool} the tone, what says why, and whether a check gave them
     */
    public static function tone(Component $component, ComponentCard $card, array $findings): array
    {
        $worst = null;
        $failed = null;

        foreach ($findings as $finding) {
            if ($finding->severity === Severity::Critical) {
                return ['bad', $finding->headline, true];
            }

            if ($finding->severity === Severity::Warning) {
                $worst ??= $finding;
            } elseif ($finding->id === $component->value . '.failed') {
                $failed = $finding;
            }
        }

        if ($worst !== null) {
            return ['warn', $worst->headline, true];
        }

        $tone = match ($card->mark->tone) {
            'ok', 'warn', 'bad' => $card->mark->tone,
            default => 'unknown',
        };

        return [$tone, $card->reason === null ? null : ($failed === null ? $component->label() . ' could not be read' : $failed->headline), false];
    }

    /**
     * The instances listed without being read are left out: they have nothing to judge.
     */
    public function health(StackState $state, ?RecentMemory $memory = null): StackHealth
    {
        $components = array_map(static fn(ComponentState $component): ComponentState => new ComponentState(
            $component->component,
            array_values(array_filter($component->instances, self::tells(...))),
            $component->unread,
        ), $state->components);

        $checks = $this->checks();
        $judged = $memory !== null && $state->component(Component::System) !== null && $checks->judges('system.memory');

        return $checks->health(
            new StackState($state->node, $state->readAt, $state->cache, $components, $state->notDetected, $state->error),
            $judged ? $memory->percent($state->node) : null,
        );
    }

    public function reader(): StackReaderInterface
    {
        $reader = $this->services->get(StackReaderInterface::class);

        return $reader instanceof StackReaderInterface ? $reader : throw new \LogicException('No reader of the live stack.');
    }

    public function checks(): StackChecks
    {
        $checks = $this->services->get(StackChecks::class);

        return $checks instanceof StackChecks ? $checks : throw new \LogicException('No checks of the live stack.');
    }

    public function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /**
     * @return list<AbsentComponent>
     */
    public static function notDetected(StackState $state): array
    {
        $served = array_filter($state->components, static fn(ComponentState $component): bool => $component->component->isWebServer()) !== [];
        $turnedOff = array_filter(Component::cases(), static fn(Component $component): bool => $component->isWebServer() && !isset($state->notDetected[$component->value]));
        $noneFound = !$served && $turnedOff === [];
        $absent = [];

        foreach ($state->notDetected as $value => $reason) {
            $component = Component::tryFrom($value);

            if ($component?->isWebServer() !== true) {
                $absent[] = new AbsentComponent($value, $component?->label() ?? $value, $reason);
            } elseif ($noneFound) {
                $absent['web server'] = new AbsentComponent('web-server', 'Web server', self::NO_WEB_SERVER);
            } elseif (!$served) {
                $absent[] = new AbsentComponent($value, $component->label(), $reason);
            }
        }

        return array_values($absent);
    }
}
