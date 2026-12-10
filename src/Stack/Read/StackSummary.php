<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Read;

use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Check\Verdict;
use Jmonitor\JmonitorBundle\Stack\Collector\ErrorMessage;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\WebNode;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the last read of the stack found on this web server, kept for the badge and the tabs of every other screen.
 */
final class StackSummary implements ResetInterface
{
    private const KEY = 'jmonitor.stack.summary.';
    private const SECONDS = 900;

    private readonly LoggerInterface $logger;

    private bool $loaded = false;

    /** @var ?array{at: int, components: array<string, array<array{verdict: string, critical: int, warning: int}>>} the instances of each component, by their id */
    private ?array $kept = null;

    /**
     * @param ContainerInterface $services gives the pool of the stack under "cache"
     */
    public function __construct(
        private readonly ContainerInterface $services,
        private readonly WebNode $node,
        private readonly ClockInterface $clock,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function remember(StackState $state, StackHealth $health): void
    {
        if ($state->error !== null || $state->cache === CacheState::OutOfOrder) {
            return;
        }

        $components = [];

        foreach ($state->components as $component) {
            $components[$component->component->value] = self::instances($component->component, $health);
        }

        $this->keep(['at' => $this->now(), 'components' => $components]);
    }

    /**
     * Replaces what is kept of the instances of one component by what was just read of them; a read still going only
     * worsens them. An instance, a component or a summary that is not kept is not added, and the date of the summary
     * stays the one of the whole stack.
     */
    public function update(Component $component, StackState $state, StackHealth $health): void
    {
        $kept = $this->kept();
        $known = $kept['components'][$component->value] ?? null;

        if ($kept === null || $known === null || $state->error !== null || $state->cache === CacheState::OutOfOrder) {
            return;
        }

        $read = array_intersect_key(self::instances($component, $health), $known);

        if ($state->isReading()) {
            foreach ($read as $id => $instance) {
                $read[$id] = self::worse($known[$id], $instance);
            }
        }

        $instances = array_replace($known, $read);

        if ($instances !== $known) {
            $kept['components'][$component->value] = $instances;
            $this->keep($kept);
        }
    }

    /**
     * @return ?array{at: int, critical: int, warning: int, components: array<string, string>} component value => Verdict value
     */
    public function last(): ?array
    {
        $kept = $this->kept();

        if ($kept === null) {
            return null;
        }

        $last = ['at' => $kept['at'], 'critical' => 0, 'warning' => 0, 'components' => []];

        foreach ($kept['components'] as $component => $instances) {
            $last['critical'] += array_sum(array_column($instances, 'critical'));
            $last['warning'] += array_sum(array_column($instances, 'warning'));
            $last['components'][$component] = Verdict::worst(...array_map(Verdict::from(...), array_column($instances, 'verdict')))->value;
        }

        return $last;
    }

    public function reset(): void
    {
        $this->loaded = false;
        $this->kept = null;
    }

    /**
     * @return array<array{verdict: string, critical: int, warning: int}> by the id of the instance, "" without one
     */
    private static function instances(Component $component, StackHealth $health): array
    {
        $instances = [];

        foreach ($health->instances($component) as $id) {
            $severities = array_map(static fn(Finding $finding): Severity => $finding->severity, $health->of($component, $id));
            $instances[$id ?? ''] = [
                'verdict' => $health->verdict($component, $id)->value,
                'critical' => count(array_keys($severities, Severity::Critical, true)),
                'warning' => count(array_keys($severities, Severity::Warning, true)),
            ];
        }

        return $instances;
    }

    /**
     * @param array{verdict: string, critical: int, warning: int} $kept
     * @param array{verdict: string, critical: int, warning: int} $read
     *
     * @return array{verdict: string, critical: int, warning: int}
     */
    private static function worse(array $kept, array $read): array
    {
        $verdict = Verdict::from($read['verdict']);

        return [
            'verdict' => $verdict === Verdict::Unknown ? $kept['verdict'] : Verdict::worst($verdict, Verdict::from($kept['verdict']))->value,
            'critical' => max($kept['critical'], $read['critical']),
            'warning' => max($kept['warning'], $read['warning']),
        ];
    }

    /**
     * @return ?array{at: int, components: array<string, array<array{verdict: string, critical: int, warning: int}>>}
     */
    private function kept(): ?array
    {
        if (!$this->loaded) {
            $this->loaded = true;

            try {
                $item = $this->pool()->getItem($this->key());
                $this->kept = $item->isHit() ? self::summary($item->get()) : null;
            } catch (\Throwable $e) {
                $this->failed('read', $e);
            }
        }

        return $this->kept !== null && $this->now() - $this->kept['at'] <= self::SECONDS ? $this->kept : null;
    }

    /**
     * @param array{at: int, components: array<string, array<array{verdict: string, critical: int, warning: int}>>} $kept
     */
    private function keep(array $kept): void
    {
        $this->loaded = true;
        $this->kept = $kept;

        try {
            $pool = $this->pool();
            $pool->save($pool->getItem($this->key())->set($kept)->expiresAfter(self::SECONDS));
        } catch (\Throwable $e) {
            $this->failed('written', $e);
        }
    }

    /**
     * @return ?array{at: int, components: array<string, array<array{verdict: string, critical: int, warning: int}>>}
     */
    private static function summary(mixed $payload): ?array
    {
        if (!is_array($payload)) {
            return null;
        }

        $at = $payload['at'] ?? null;
        $components = $payload['components'] ?? null;

        if (!is_int($at) || !is_array($components)) {
            return null;
        }

        $kept = ['at' => $at, 'components' => []];

        foreach ($components as $component => $instances) {
            if (!is_string($component) || !is_array($instances)) {
                return null;
            }

            $kept['components'][$component] = [];

            foreach ($instances as $id => $instance) {
                $verdict = is_array($instance) ? $instance['verdict'] ?? null : null;
                $critical = is_array($instance) ? $instance['critical'] ?? null : null;
                $warning = is_array($instance) ? $instance['warning'] ?? null : null;

                if (!is_string($verdict) || Verdict::tryFrom($verdict) === null || !is_int($critical) || !is_int($warning) || $critical < 0 || $warning < 0) {
                    return null;
                }

                $kept['components'][$component][$id] = ['verdict' => $verdict, 'critical' => $critical, 'warning' => $warning];
            }
        }

        return $kept;
    }

    private function pool(): CacheItemPoolInterface
    {
        $pool = $this->services->get('cache');

        return $pool instanceof CacheItemPoolInterface ? $pool : throw new \LogicException('The pool of the live stack is not a PSR-6 pool.');
    }

    private function failed(string $action, \Throwable $e): void
    {
        $this->logger->warning('The summary of the live stack could not be ' . $action . ': {reason}', [
            'reason' => ErrorMessage::clean(ErrorMessage::of($e)),
            'exception' => $e,
        ]);
    }

    private function key(): string
    {
        return self::KEY . $this->node->keyPrefix() . 'last';
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
