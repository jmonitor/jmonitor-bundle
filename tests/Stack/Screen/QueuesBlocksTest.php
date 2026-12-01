<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\TallyFigure;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\ComponentState;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\StackReaderInterface;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Screen\QueuesBlocks;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\FakeStackReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class QueuesBlocksTest extends TestCase
{
    private const NOW = 1_780_000_000;
    private const NBSP = "\u{a0}";
    private const TURN_OFF = 'Turn the count off with jmonitor.stack.symfony.messenger: false.';
    private const TRANSPORTS = [
        ['name' => 'async', 'count' => 1234, 'reason' => null],
        ['name' => 'failed', 'count' => null, 'reason' => 'this transport cannot count'],
    ];

    public function testNoQueuesGiveNoBlock(): void
    {
        self::assertSame([], $this->blocks(new FakeStackReader(self::stack(null))));
    }

    public function testAnEngineFailureIsNotCountedAndSaysWhy(): void
    {
        $state = new StackState('web-1', self::NOW, CacheState::Working, [], [], 'Cannot reach redis://cache:6379');

        $blocks = $this->blocks(new FakeStackReader(self::stack(null), $state));

        self::assertEquals([self::notCounted('Cannot reach redis://cache:6379. ' . self::TURN_OFF)], $blocks);
        self::assertFalse($blocks[0]->reading);
    }

    public function testACacheOutOfOrderAsksForAWorkingCacheAndLeavesNothingReading(): void
    {
        $blocks = $this->blocks(new FakeStackReader(self::stack(null), self::queues(new CollectorResult('queues', [], ResultState::Pending), CacheState::OutOfOrder)));

        self::assertEquals([self::notCounted('The queues need a working cache. Check the cache.app pool of the application.')], $blocks);
        self::assertFalse($blocks[0]->reading);
    }

    public function testQueuesNeverCountedAreBeingCounted(): void
    {
        foreach ([ResultState::Pending, ResultState::Busy] as $state) {
            $blocks = $this->blocks(new FakeStackReader(self::stack(null), self::queues(new CollectorResult('queues', [], $state))));

            self::assertEquals([self::counting()], $blocks, $state->name);
            self::assertTrue($blocks[0]->reading, $state->name);
        }

        $blocks = $this->blocks(new FakeStackReader(self::stack(null), self::queues(null)));

        self::assertEquals([self::counting()], $blocks);
        self::assertTrue($blocks[0]->reading);
    }

    public function testACountBeingMadeIsAWordWithoutTagNorFigure(): void
    {
        $tally = self::tally($this->blocks(new FakeStackReader(self::stack(null), self::queues(null))));

        self::assertSame(['Queues', 'Counting…', null, null, []], [$tally->label, $tally->status, $tally->tag, $tally->tone, $tally->figures]);
        self::assertSame('The messages waiting in each transport are being counted.', $tally->definition);
    }

    public function testAFailureWithoutValueSaysWhyAndWhenItIsTriedAgain(): void
    {
        $result = new CollectorResult('queues', [], ResultState::Failed, 'The command counting the queues failed (exit code: 255): Fatal error', expiresAt: self::NOW + 9 * 60);

        $blocks = $this->blocks(new FakeStackReader(self::stack(null), self::queues($result)));

        self::assertEquals(
            [self::notCounted('The command counting the queues failed (exit code: 255): Fatal error. Next try in 9' . self::NBSP . 'min. ' . self::TURN_OFF)],
            $blocks,
        );
        self::assertFalse($blocks[0]->reading);
    }

    public function testAFailureWithoutReasonNorNextTryStillSaysHowToTurnTheCountOff(): void
    {
        $result = new CollectorResult('queues', [], ResultState::Failed);

        self::assertEquals(
            [self::notCounted('no reason given. ' . self::TURN_OFF)],
            $this->blocks(new FakeStackReader(self::stack(null), self::queues($result))),
        );
    }

    public function testAFailureThatIsDueAsksForTheRest(): void
    {
        $result = new CollectorResult('queues', [], ResultState::Failed, 'did not answer.', expiresAt: self::NOW - 1);

        $blocks = $this->blocks(new FakeStackReader(self::stack(null), self::queues($result)));

        self::assertEquals([self::notCounted('did not answer. Next try now. ' . self::TURN_OFF)->withReading()], $blocks);
        self::assertTrue($blocks[0]->reading);
    }

    public function testAnInstanceThatCouldNotBeReadSaysWhy(): void
    {
        $snapshot = new ComponentSnapshot(Component::Symfony, [], 'The console was not found.');
        $state = new StackState('web-1', self::NOW, CacheState::Working, [new ComponentState(Component::Symfony, [new InstanceState('queues', null, null, $snapshot)], 0)], []);

        self::assertEquals(
            [self::notCounted('The console was not found. ' . self::TURN_OFF)],
            $this->blocks(new FakeStackReader(self::stack(null), $state)),
        );
    }

    public function testAnInstanceInErrorSaysWhy(): void
    {
        $state = new StackState('web-1', self::NOW, CacheState::Working, [new ComponentState(Component::Symfony, [new InstanceState('queues', null, 'The kernel could not be read', null)], 0)], []);

        self::assertEquals(
            [self::notCounted('The kernel could not be read. ' . self::TURN_OFF)],
            $this->blocks(new FakeStackReader(self::stack(null), $state)),
        );
    }

    public function testEachTransportIsAFigureOfATallyCountedNow(): void
    {
        $result = new CollectorResult('queues', ['transports' => self::TRANSPORTS, 'complete' => true], ResultState::Fresh, collectedAt: self::NOW - 12, expiresAt: self::NOW + 18);

        $blocks = $this->blocks(new FakeStackReader(self::stack(null), self::queues($result)));

        self::assertEquals([Block::tally(new Tally(
            'Queues',
            [new TallyFigure('async', '1,234'), new TallyFigure('failed', '—', 'this transport cannot count')],
            tag: 'now',
            definition: 'Messages waiting in each transport, counted 12' . self::NBSP . 's ago.',
        ))], $blocks);
        self::assertFalse($blocks[0]->reading);
        $tally = self::tally($blocks);
        self::assertSame([null, null], [$tally->status, $tally->tone]);
        self::assertSame([false, true], array_map(static fn(TallyFigure $figure): bool => $figure->isMissing(), $tally->figures));
    }

    public function testACountWithoutAgeStopsItsDefinitionAtTheTransports(): void
    {
        $result = new CollectorResult('queues', ['transports' => self::TRANSPORTS, 'complete' => true], ResultState::Fresh);

        self::assertSame('Messages waiting in each transport.', self::tally($this->blocks(new FakeStackReader(self::stack(null), self::queues($result))))->definition);
    }

    public function testAnEmptyQueueIsAFigureAtZero(): void
    {
        $result = new CollectorResult('queues', ['transports' => [['name' => 'async', 'count' => 0, 'reason' => null]], 'complete' => true], ResultState::Fresh, collectedAt: self::NOW, expiresAt: self::NOW + 30);

        $figures = self::tally($this->blocks(new FakeStackReader(self::stack(null), self::queues($result))))->figures;

        self::assertEquals([new TallyFigure('async', '0')], $figures);
        self::assertSame([true, false], [$figures[0]->isMuted(), $figures[0]->isMissing()]);
    }

    public function testAnIncompleteCountShowsNothingMoreThanTheReasonsOfItsTransports(): void
    {
        $result = new CollectorResult('queues', ['transports' => [
            ['name' => 'async', 'count' => 3, 'reason' => null],
            ['name' => 'slow', 'count' => null, 'reason' => 'did not answer in time'],
            ['name' => 'later', 'count' => null, 'reason' => 'not counted: an earlier transport did not answer in time'],
        ], 'complete' => false], ResultState::Fresh, collectedAt: self::NOW, expiresAt: self::NOW + 30);

        self::assertEquals([Block::tally(new Tally(
            'Queues',
            [
                new TallyFigure('async', '3'),
                new TallyFigure('slow', '—', 'did not answer in time'),
                new TallyFigure('later', '—', 'not counted: an earlier transport did not answer in time'),
            ],
            tag: 'now',
            definition: 'Messages waiting in each transport, counted just now.',
        ))], $this->blocks(new FakeStackReader(self::stack(null), self::queues($result))));
    }

    public function testAnOutdatedCountThatCouldNotBeRenewedKeepsItsFiguresUnderAStaleTag(): void
    {
        $result = new CollectorResult('queues', ['transports' => self::TRANSPORTS, 'complete' => true], ResultState::Stale, 'did not answer', self::NOW - 120, expiresAt: self::NOW + 9 * 60);

        $blocks = $this->blocks(new FakeStackReader(self::stack(null), self::queues($result)));

        self::assertEquals([Block::tally(new Tally(
            'Queues',
            [new TallyFigure('async', '1,234'), new TallyFigure('failed', '—', 'this transport cannot count')],
            tag: 'stale',
            tone: 'warn',
            definition: 'Counted 2' . self::NBSP . 'min ago. Could not be counted again: did not answer. Next try in 9' . self::NBSP . 'min.',
        ))], $blocks);
        self::assertFalse($blocks[0]->reading);
    }

    public function testAnOutdatedCountThatCouldNotBeRenewedSaysSoWithoutANextTry(): void
    {
        $result = new CollectorResult('queues', ['transports' => self::TRANSPORTS, 'complete' => true], ResultState::Stale, 'did not answer.', self::NOW - 120);

        $tally = self::tally($this->blocks(new FakeStackReader(self::stack(null), self::queues($result))));

        self::assertSame(['stale', 'warn', 'Counted 2' . self::NBSP . 'min ago. Could not be counted again: did not answer.'], [$tally->tag, $tally->tone, $tally->definition]);
    }

    public function testAnOutdatedCountWithoutAKnownAgeStartsAtItsFailure(): void
    {
        $withNextTry = new CollectorResult('queues', ['transports' => self::TRANSPORTS, 'complete' => true], ResultState::Stale, 'did not answer', expiresAt: self::NOW + 9 * 60);
        $bare = new CollectorResult('queues', ['transports' => self::TRANSPORTS, 'complete' => true], ResultState::Stale, 'did not answer');

        self::assertSame(
            'Could not be counted again: did not answer. Next try in 9' . self::NBSP . 'min.',
            self::tally($this->blocks(new FakeStackReader(self::stack(null), self::queues($withNextTry))))->definition,
        );
        self::assertSame('Could not be counted again: did not answer.', self::tally($this->blocks(new FakeStackReader(self::stack(null), self::queues($bare))))->definition);
    }

    public function testAnOutdatedCountJustMadeSaysSo(): void
    {
        $result = new CollectorResult('queues', ['transports' => self::TRANSPORTS, 'complete' => true], ResultState::Stale, 'did not answer', self::NOW - 2);

        self::assertSame('Counted just now. Could not be counted again: did not answer.', self::tally($this->blocks(new FakeStackReader(self::stack(null), self::queues($result))))->definition);
    }

    public function testAnOutdatedCountKeepsShowingAndAsksForTheRest(): void
    {
        $result = new CollectorResult('queues', ['transports' => self::TRANSPORTS, 'complete' => true], ResultState::Stale, collectedAt: self::NOW - 45, expiresAt: self::NOW - 15);

        $blocks = $this->blocks(new FakeStackReader(self::stack(null), self::queues($result)));

        self::assertEquals([Block::tally(new Tally(
            'Queues',
            [new TallyFigure('async', '1,234'), new TallyFigure('failed', '—', 'this transport cannot count')],
            tag: 'now',
            definition: 'Messages waiting in each transport, counted 45' . self::NBSP . 's ago.',
        ))->withReading()], $blocks);
        self::assertTrue($blocks[0]->reading);
    }

    public function testNoTransportToCountGivesNoBlock(): void
    {
        foreach ([
            'fresh' => new CollectorResult('queues', ['transports' => [], 'complete' => true], ResultState::Fresh, collectedAt: self::NOW, expiresAt: self::NOW + 30),
            'outdated' => new CollectorResult('queues', ['transports' => [], 'complete' => true], ResultState::Stale, collectedAt: self::NOW - 45, expiresAt: self::NOW - 15),
            'not renewed' => new CollectorResult('queues', ['transports' => [], 'complete' => true], ResultState::Stale, 'did not answer', self::NOW - 120, expiresAt: self::NOW + 9 * 60),
        ] as $case => $result) {
            self::assertSame([], $this->blocks(new FakeStackReader(self::stack(null), self::queues($result))), $case);
        }
    }

    public function testAPageReadsAsAPageAndAFollowUpAsAFragment(): void
    {
        $reader = new FakeStackReader(self::stack(null), self::queues(null));
        $blocks = $this->queuesBlocks($reader);

        $blocks->blocks(new ScreenRequest(self::NOW));
        $blocks->blocks(new ScreenRequest(self::NOW, true));

        self::assertSame(['queues Page', 'queues Fragment'], $reader->calls);
    }

    public function testATransportNameIsShownAsWritten(): void
    {
        $result = new CollectorResult('queues', ['transports' => [
            ['name' => '<b>x', 'count' => 1, 'reason' => null],
            ['name' => '2024', 'count' => null, 'reason' => 'Connection refused <i>'],
        ], 'complete' => true], ResultState::Fresh, collectedAt: self::NOW, expiresAt: self::NOW + 30);

        $figures = self::tally($this->blocks(new FakeStackReader(self::stack(null), self::queues($result))))->figures;

        self::assertSame(['<b>x', '2024'], array_map(static fn(TallyFigure $figure): string => $figure->name, $figures));
        self::assertSame('Connection refused <i>', $figures[1]->hint);
    }

    public function testNothingButTheReaderIsAskedFor(): void
    {
        $asked = [];
        $reader = new FakeStackReader(self::stack(null), self::queues(null));
        $services = new ServiceLocator([StackReaderInterface::class => static function () use ($reader, &$asked): StackReaderInterface {
            $asked[] = StackReaderInterface::class;

            return $reader;
        }]);

        (new QueuesBlocks($services, new MockClock('@' . self::NOW)))->blocks(new ScreenRequest(self::NOW));

        self::assertSame([StackReaderInterface::class], $asked);
    }

    private static function counting(): Block
    {
        return Block::tally(new Tally('Queues', status: 'Counting…', definition: 'The messages waiting in each transport are being counted.'))->withReading();
    }

    private static function notCounted(string $definition): Block
    {
        return Block::tally(new Tally('Queues', tag: 'Not counted', tone: 'warn', definition: $definition));
    }

    /**
     * @param list<Block> $blocks
     */
    private static function tally(array $blocks): Tally
    {
        self::assertCount(1, $blocks);
        self::assertSame([Block::TALLY, BlockState::Ready], [$blocks[0]->type, $blocks[0]->state]);
        self::assertInstanceOf(Tally::class, $blocks[0]->content);

        return $blocks[0]->content;
    }

    /**
     * @return list<Block>
     */
    private function blocks(FakeStackReader $reader): array
    {
        return $this->queuesBlocks($reader)->blocks(new ScreenRequest(self::NOW));
    }

    private function queuesBlocks(FakeStackReader $reader): QueuesBlocks
    {
        return new QueuesBlocks(new ServiceLocator([StackReaderInterface::class => static fn(): StackReaderInterface => $reader]), new MockClock('@' . self::NOW));
    }

    private static function stack(?string $error): StackState
    {
        return new StackState('web-1', self::NOW, CacheState::Working, [], [], $error);
    }

    private static function queues(?CollectorResult $result, CacheState $cache = CacheState::Working): StackState
    {
        $snapshot = new ComponentSnapshot(Component::Symfony, $result === null ? [] : ['queues' => $result]);

        return new StackState('web-1', self::NOW, $cache, [new ComponentState(Component::Symfony, [new InstanceState('queues', null, null, $snapshot)], 0)], []);
    }
}
