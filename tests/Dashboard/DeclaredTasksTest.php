<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\DeclaredTask;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\Message\Ping;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\Trigger\ExcludeTimeTrigger;
use Symfony\Component\Scheduler\Trigger\JitterTrigger;
use Symfony\Component\Scheduler\Trigger\MessageProviderInterface;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

final class DeclaredTasksTest extends TestCase
{
    private const NOW = 1800000000;

    public function testTheTasksOfEverySchedule(): void
    {
        $work = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . (self::NOW - 600));
        $ping = RecurringMessage::every('10 seconds', new Ping(), '@' . (self::NOW - 15));

        $tasks = (new DeclaredTasks(FixedSchedules::locator([
            'default' => static fn(): Schedule => (new Schedule())->add($work),
            'reports' => static fn(): Schedule => (new Schedule())->add($ping),
        ])))->all(self::NOW);

        static::assertEquals([
            new DeclaredTask('default', $work->getId(), 'app:work', 'every 1 hour', self::NOW + 3000),
            new DeclaredTask('reports', $ping->getId(), Ping::class, 'every 10 seconds', self::NOW + 5),
        ], $tasks);
    }

    public function testAnEnvelopedMessageIsLabelledByTheMessageItCarries(): void
    {
        $enveloped = RecurringMessage::every('1 hour', new Envelope(new RunCommandMessage('app:work --enveloped')), '@' . self::NOW);

        $tasks = (new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($enveloped)])))->all(self::NOW);

        static::assertSame('app:work --enveloped', $tasks[0]->label);
    }

    public function testANextRunCountedFromTheStartOfTheWorkerFollowsFromTheLastOne(): void
    {
        $ping = RecurringMessage::every('5 minutes', new Ping());
        $tasks = new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($ping)]));
        $identity = $tasks->all(self::NOW)[0]->identity();

        static::assertNull($tasks->all(self::NOW)[0]->nextRun);
        static::assertSame(self::NOW + 180, $tasks->all(self::NOW, [$identity => self::NOW - 120])[0]->nextRun);
        static::assertNull($tasks->all(self::NOW, ['another task' => self::NOW - 120])[0]->nextRun);
    }

    public function testTheRunThatFollowsTheLastOneIsDueAtItsTime(): void
    {
        $hourly = RecurringMessage::every('1 hour', new Ping(), '@' . (self::NOW - 90000));

        static::assertNull(self::only($hourly)->due, 'a task never seen is not expected');
        static::assertSame(self::NOW - 3600, self::only($hourly, self::NOW - 7190)->due);
        static::assertSame(self::NOW + 3600, self::only($hourly, self::NOW)->due);
    }

    public function testATaskCountedFromTheStartOfTheWorkerIsDueAtItsSecondRun(): void
    {
        $hourly = self::only(RecurringMessage::every('1 hour', new Ping()), self::NOW - 9000);

        static::assertSame([self::NOW + 1800, self::NOW - 1800], [$hourly->nextRun, $hourly->due]);
    }

    public function testAJitterMovesTheLatestInstantAndNotTheNextRun(): void
    {
        $anchored = RecurringMessage::every('1 day', new Ping(), '@' . (self::NOW - 10 * 86400 - 7200))->withJitter(3600);
        $free = RecurringMessage::every('1 day', new Ping())->withJitter(3600);

        for ($i = 0; $i < 5; ++$i) {
            $task = self::only($anchored, self::NOW - 93000);
            static::assertSame([self::NOW + 79200, self::NOW - 3600], [$task->nextRun, $task->due]);

            $task = self::only($free, self::NOW - 93000);
            static::assertSame([self::NOW + 79800, self::NOW + 83400], [$task->nextRun, $task->due]);
            static::assertNull(self::only($free)->nextRun);
        }
    }

    public function testAJitterUnderAnotherTriggerIsNeverDue(): void
    {
        $trigger = new ExcludeTimeTrigger(new JitterTrigger(new PeriodicalTrigger('1 hour', '@' . (self::NOW - 90000)), 60), new \DateTimeImmutable('@1'), new \DateTimeImmutable('@2'));

        $task = self::only(RecurringMessage::trigger($trigger, new Ping()), self::NOW - 80000);

        static::assertNull($task->due);
        static::assertNotNull($task->nextRun);
    }

    public function testAStartingPointReadAgainEachDayDoesNotHideTheRunsMissedBeforeIt(): void
    {
        $today = self::NOW + 3600;
        $from = '@' . $today;

        static::assertSame($today - 2 * 86400, self::only(RecurringMessage::every('1 day', new Ping(), $from), $today - 3 * 86400 + 5)->due);
        static::assertSame($today, self::only(RecurringMessage::every('1 day', new Ping(), $from), $today - 86400 + 5)->due);
        static::assertSame($today, self::only(RecurringMessage::every('1 day', new Ping(), $from), $today - 90000)->due, 'the day a clock goes back lasts 25 hours');
        static::assertSame($today - 7200, self::only(RecurringMessage::every('1 hour', new Ping(), $from), $today - 10795)->due);
        static::assertSame($today + 2 * 86400, self::only(RecurringMessage::every('2 days', new Ping(), $from), $today - 2 * 86400)->due);
        static::assertSame($today + 10 * 86400, self::only(RecurringMessage::every('1 day', new Ping(), '@' . ($today + 10 * 86400)), $today - 3 * 86400)->due, 'a date to come is waited for');
    }

    public function testATaskWhoseProviderMayGiveNoMessageIsNeverDue(): void
    {
        $provider = new class implements MessageProviderInterface {
            public function getMessages(MessageContext $context): iterable
            {
                return [];
            }

            public function getId(): string
            {
                return 'exports';
            }
        };

        $task = self::only(RecurringMessage::every('1 hour', $provider, '@' . (self::NOW - 90000)), self::NOW - 80000);

        static::assertSame([self::NOW + 3600, null], [$task->nextRun, $task->due]);
    }

    public function testAnEndedTaskIsNoLongerDue(): void
    {
        $ended = RecurringMessage::every('1 hour', new Ping(), '@' . (self::NOW - 90000), '@' . (self::NOW - 3000));

        static::assertNull(self::only($ended, self::NOW - 80000)->due);
    }

    public function testATaskWithoutANextRun(): void
    {
        $ended = RecurringMessage::every('1 hour', new Ping(), '@' . (self::NOW - 7200), '@' . (self::NOW - 3600));

        $tasks = (new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($ended)])))->all(self::NOW);

        static::assertCount(1, $tasks);
        static::assertNull($tasks[0]->nextRun);
    }

    public function testAProviderWrittenByTheApplicationIsDescribedWithoutAskingForItsMessages(): void
    {
        $described = new class implements MessageProviderInterface, \Stringable {
            public int $messageCalls = 0;

            public function getMessages(MessageContext $context): iterable
            {
                ++$this->messageCalls;

                return [];
            }

            public function getId(): string
            {
                return 'nightly';
            }

            public function __toString(): string
            {
                return 'Nightly reports';
            }
        };
        $plain = new class implements MessageProviderInterface {
            public int $messageCalls = 0;

            public function getMessages(MessageContext $context): iterable
            {
                ++$this->messageCalls;

                return [];
            }

            public function getId(): string
            {
                return 'cleanup';
            }
        };
        $schedule = (new Schedule())->add(
            RecurringMessage::every('1 day', $described, '@' . self::NOW),
            RecurringMessage::every('1 hour', $plain, '@' . self::NOW),
        );

        $tasks = (new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => $schedule])))->all(self::NOW);

        static::assertSame(['Nightly reports', 'cleanup'], array_map(static fn(DeclaredTask $task): string => $task->label, $tasks));
        static::assertSame(0, $described->messageCalls);
        static::assertSame(0, $plain->messageCalls);
    }

    public function testAFailingScheduleIsSkippedAndLoggedOnce(): void
    {
        $logger = self::logger();
        $ping = RecurringMessage::every('1 hour', new Ping(), '@' . self::NOW);

        $tasks = (new DeclaredTasks(FixedSchedules::locator([
            'broken' => static fn(): Schedule => throw new \RuntimeException('No schedule today'),
            'default' => static fn(): Schedule => (new Schedule())->add($ping),
        ]), $logger))->all(self::NOW);

        static::assertSame(['default'], array_map(static fn(DeclaredTask $task): string => $task->schedule, $tasks));
        static::assertSame(['error JMonitor could not read the "broken" schedule: No schedule today'], $logger->messages);
    }

    public function testAScheduleWhoseTriggerFailsIsSkippedWhole(): void
    {
        $logger = self::logger();
        $broken = (new Schedule())->add(
            RecurringMessage::every('1 hour', new Ping(), '@' . self::NOW),
            RecurringMessage::trigger(new FailingTrigger(), new Ping('other')),
        );
        $ping = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . self::NOW);

        $tasks = (new DeclaredTasks(FixedSchedules::locator([
            'broken' => static fn(): Schedule => $broken,
            'default' => static fn(): Schedule => (new Schedule())->add($ping),
        ]), $logger))->all(self::NOW);

        static::assertSame(['app:work'], array_map(static fn(DeclaredTask $task): string => $task->label, $tasks));
        static::assertSame(['error JMonitor could not read the "broken" schedule: Broken trigger'], $logger->messages);
    }

    public function testATriggerThatFollowsTheTimeOfTheQuestionHasNoKnownNextRun(): void
    {
        $unanchored = RecurringMessage::every('1 hour', new Ping());
        $anchored = RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . (self::NOW - 600));

        $tasks = (new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($unanchored, $anchored)])))->all(self::NOW);

        static::assertSame([null, self::NOW + 3000], array_map(static fn(DeclaredTask $task): ?int => $task->nextRun, $tasks));
    }

    public function testATriggerThatCannotBeCopiedHasNoKnownNextRunAndTheScheduleIsStillListed(): void
    {
        $logger = self::logger();
        $closure = static fn(): int => 1;
        $uncopyable = new class ($closure) implements TriggerInterface {
            public function __construct(private readonly \Closure $closure) {}

            public function __toString(): string
            {
                return 'custom ' . ($this->closure)();
            }

            public function getNextRunDate(\DateTimeImmutable $run): ?\DateTimeImmutable
            {
                return new \DateTimeImmutable('@1900000000');
            }
        };
        $schedule = (new Schedule())->add(
            RecurringMessage::trigger($uncopyable, new Ping()),
            RecurringMessage::every('1 hour', new RunCommandMessage('app:work'), '@' . (self::NOW - 600)),
        );

        $tasks = (new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => $schedule]), $logger))->all(self::NOW);

        static::assertSame(
            [[Ping::class, 'custom 1', null], ['app:work', 'every 1 hour', self::NOW + 3000]],
            array_map(static fn(DeclaredTask $task): array => [$task->label, $task->trigger, $task->nextRun], $tasks),
        );
        static::assertSame([], $logger->messages);
    }

    public function testReadingASharedScheduleLeavesItsTriggerUntouched(): void
    {
        $periodical = new PeriodicalTrigger('1 hour');
        $shared = (new Schedule())->add(RecurringMessage::trigger($periodical, new Ping()));

        (new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => $shared])))->all(self::NOW);

        $later = new \DateTimeImmutable('@' . (self::NOW + 100));
        static::assertEquals((new PeriodicalTrigger('1 hour'))->getNextRunDate($later), $periodical->getNextRunDate($later));
    }

    public function testReadingASharedScheduleLeavesTheTriggerUnderAJitterUntouched(): void
    {
        $inner = new PeriodicalTrigger('1 day');
        $shared = (new Schedule())->add(RecurringMessage::trigger(new JitterTrigger($inner, 60), new Ping()));

        (new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => $shared])))->all(self::NOW);

        $later = new \DateTimeImmutable('@' . (self::NOW + 100));
        static::assertEquals((new PeriodicalTrigger('1 day'))->getNextRunDate($later), $inner->getNextRunDate($later));
    }

    public function testWithoutSchedulesThereIsNoTask(): void
    {
        static::assertSame([], (new DeclaredTasks())->all(self::NOW));
        static::assertSame([], (new DeclaredTasks(FixedSchedules::locator([])))->all(self::NOW));
    }

    private static function only(RecurringMessage $message, ?int $lastRun = null): DeclaredTask
    {
        $tasks = new DeclaredTasks(FixedSchedules::locator(['default' => static fn(): Schedule => (new Schedule())->add($message)]));

        return $tasks->all(self::NOW, $lastRun === null ? [] : [$tasks->all(self::NOW)[0]->identity() => $lastRun])[0];
    }

    private static function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = $level . ' ' . $message;
            }
        };
    }
}
