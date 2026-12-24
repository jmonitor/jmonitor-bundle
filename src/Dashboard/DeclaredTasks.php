<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Recording\TaskLabel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\AbstractDecoratedTrigger;
use Symfony\Component\Scheduler\Trigger\JitterTrigger;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\StatefulTriggerInterface;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

final class DeclaredTasks
{
    private const HOUR = 3600;
    private const DAY = 86400;

    /**
     * @param ServiceProviderInterface<ScheduleProviderInterface>|null $schedules
     */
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
     * @param ServiceProviderInterface<ScheduleProviderInterface> $schedules
     * @param array<string, int>                                  $lastRuns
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
            ['nextRun' => $nextRun, 'due' => $due] = self::runs($trigger, $now, $lastRun);
            $tasks[] = new DeclaredTask($name, $message->getId(), self::label($name, $message, $at), (string) $trigger, $nextRun, self::alwaysRuns($message) ? $due : null);
        }

        return $tasks;
    }

    /** Another provider can give no message when its time comes: nothing runs then, and nothing is missed. */
    private static function alwaysRuns(RecurringMessage $message): bool
    {
        return $message->getProvider() instanceof StaticMessageProvider;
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
            $due = $lastRun === null || $jitter === null ? null : self::dueAfter($trigger, $lastRun, $now);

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
     * A starting point given as an hour, such as "09:00", is the one of the day it is read on, hence after the last run from the next day on.
     * The runs before it are found back by whole intervals when they fall at the same hours every day; otherwise the second one is the latest.
     */
    private static function dueAfter(TriggerInterface $trigger, int $lastRun, int $now): ?int
    {
        $due = self::after($trigger, $lastRun);

        if ($due === null || !$trigger instanceof PeriodicalTrigger || $due !== self::after($trigger, 0) || $due > $now + self::DAY) {
            return $due;
        }

        $following = self::after($trigger, $due);

        if ($following === null) {
            return $due;
        }

        $interval = $following - $due;

        if (self::DAY % $interval !== 0) {
            return $lastRun + 2 * $interval;
        }

        $clockChange = $interval > self::HOUR ? self::HOUR : 0;

        return $due - max(0, intdiv($due - $lastRun - $clockChange - 1, $interval)) * $interval;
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
