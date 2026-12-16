<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Recording\TaskLabel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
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
            $tasks[] = new DeclaredTask($name, $message->getId(), self::label($name, $message, $at), (string) $trigger, self::nextRun($trigger, $now, $lastRun));
        }

        return $tasks;
    }

    /**
     * A next run that shifts with the instant asked depends on when the worker started: it follows from the last run, and is null without one.
     */
    private static function nextRun(TriggerInterface $trigger, int $now, ?int $lastRun): ?int
    {
        $copy = self::copy($trigger);
        $later = self::copy($trigger);
        if ($copy === null || $later === null) {
            return null;
        }

        $next = $copy->getNextRunDate(self::instant($now))?->getTimestamp();
        if ($next !== null && $later->getNextRunDate(self::instant($now + 1))?->getTimestamp() === $next + 1) {
            $resumed = $lastRun === null ? null : self::copy($trigger);
            if (!$resumed instanceof StatefulTriggerInterface) {
                return null;
            }
            $resumed->continue(self::instant($lastRun));

            return $resumed->getNextRunDate(self::instant($now))?->getTimestamp();
        }

        return $next;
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
