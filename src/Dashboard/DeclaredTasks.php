<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Recording\TaskLabel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\AbstractDecoratedTrigger;
use Symfony\Component\Scheduler\Trigger\JitterTrigger;
use Symfony\Component\Scheduler\Trigger\StatefulTriggerInterface;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

final class DeclaredTasks
{
    public function __construct(
        private readonly ?ServiceProviderInterface $schedules = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * @param array<string, int> $lastRuns identity of a task => when it last ran
     *
     * @return list<DeclaredTask>
     */
    public function all(int $now, array $lastRuns = []): array
    {
        if ($this->schedules === null) {
            return [];
        }

        $tasks = [];
        foreach (array_keys($this->schedules->getProvidedServices()) as $name) {
            $name = (string) $name;

            try {
                array_push($tasks, ...$this->read($this->schedules, $name, $now, $lastRuns));
            } catch (\Throwable $e) {
                $this->logger?->error(sprintf('JMonitor could not read the "%s" schedule: %s', $name, $e->getMessage()), ['exception' => $e]);
            }
        }

        return $tasks;
    }

    /**
     * @param array<string, int> $lastRuns
     *
     * @return list<DeclaredTask>
     */
    private function read(ServiceProviderInterface $schedules, string $name, int $now, array $lastRuns): array
    {
        $at = self::instant($now);

        $tasks = [];
        foreach ($schedules->get($name)->getSchedule()->getRecurringMessages() as $message) {
            $trigger = $message->getTrigger();
            $lastRun = $lastRuns[(new TaskKey($name, $message->getId(), '', ''))->identity()] ?? null;
            $tasks[] = new DeclaredTask($name, $message->getId(), self::label($name, $message, $at), (string) $trigger, ...self::runs($trigger, $now, $lastRun));
        }

        return $tasks;
    }

    /**
     * A next run that shifts with the instant asked depends on when the worker started: it follows from the last run, and is null without one.
     * A restart of the worker then puts it off by one interval at most, which makes the second one the latest.
     *
     * @return array{nextRun: ?int, due: ?int}
     */
    private static function runs(TriggerInterface $trigger, int $now, ?int $lastRun): array
    {
        [$trigger, $jitter] = self::withoutJitter($trigger);
        $next = self::after($trigger, $now);

        if ($next === null) {
            return ['nextRun' => null, 'due' => null];
        }

        if (self::after($trigger, $now + 1) !== $next + 1) {
            $due = $lastRun === null || $jitter === null ? null : self::after($trigger, $lastRun);

            return ['nextRun' => $next, 'due' => $due === null ? null : $due + $jitter];
        }

        if ($lastRun === null || !$trigger instanceof StatefulTriggerInterface) {
            return ['nextRun' => null, 'due' => null];
        }

        $first = self::after($trigger, $lastRun, $lastRun);
        $second = $first === null ? null : self::after($trigger, $first, $lastRun);

        return ['nextRun' => self::after($trigger, $now, $lastRun), 'due' => $second === null || $jitter === null ? null : $second + $jitter];
    }

    /**
     * A jitter draws another delay each time it is asked.
     *
     * @return array{TriggerInterface, ?int} the trigger under its jitter, and the longest delay in seconds, null when it cannot be told
     */
    private static function withoutJitter(TriggerInterface $trigger): array
    {
        if (!$trigger instanceof AbstractDecoratedTrigger) {
            return [$trigger, 0];
        }

        $decorators = iterator_to_array($trigger->decorators(), false);
        $jitters = array_filter($decorators, static fn(TriggerInterface $decorator): bool => $decorator instanceof JitterTrigger);

        if ($jitters === []) {
            return [$trigger, 0];
        }

        if (\count($decorators) > 1 || preg_match('/ with 0-(\d+) second jitter$/', (string) $trigger, $matches) !== 1) {
            return [$trigger, null];
        }

        return [$trigger->inner(), (int) $matches[1]];
    }

    private static function after(TriggerInterface $trigger, int $instant, ?int $startedAt = null): ?int
    {
        $copy = self::copy($trigger);

        if ($startedAt !== null && $copy instanceof StatefulTriggerInterface) {
            $copy->continue(self::instant($startedAt));
        }

        return $copy?->getNextRunDate(self::instant($instant))?->getTimestamp();
    }

    private static function copy(TriggerInterface $trigger): ?TriggerInterface
    {
        try {
            $copy = unserialize(serialize($trigger));
        } catch (\Throwable) {
            return null;
        }

        return $copy instanceof TriggerInterface ? $copy : null;
    }

    private static function instant(int $timestamp): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private static function label(string $schedule, RecurringMessage $message, \DateTimeImmutable $at): string
    {
        $provider = $message->getProvider();

        if ($provider instanceof StaticMessageProvider) {
            foreach ($provider->getMessages(new MessageContext($schedule, $message->getId(), $message->getTrigger(), $at)) as $first) {
                return TaskLabel::of($first instanceof Envelope ? $first->getMessage() : $first);
            }
        }

        return $provider instanceof \Stringable ? (string) $provider : $provider->getId();
    }
}
