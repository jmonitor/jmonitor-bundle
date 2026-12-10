<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Read;

use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Read\StackSummary;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Stack\WebNode;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\CountingCachePool;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\ThrowingCachePool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class StackSummaryTest extends TestCase
{
    private const EXPECTED = [
        'at' => Snapshots::NOW,
        'critical' => 1,
        'warning' => 1,
        'components' => ['system' => 'warning', 'php' => 'healthy', 'symfony' => 'critical'],
    ];

    private const KEPT = [
        'at' => Snapshots::NOW,
        'components' => [
            'system' => ['' => ['verdict' => 'warning', 'critical' => 0, 'warning' => 1]],
            'php' => ['' => ['verdict' => 'healthy', 'critical' => 0, 'warning' => 0]],
            'symfony' => ['' => ['verdict' => 'critical', 'critical' => 1, 'warning' => 0]],
        ],
    ];

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('@' . Snapshots::NOW);
    }

    public function testWhatIsRememberedIsReadBack(): void
    {
        $pool = new ArrayAdapter();
        [$state, $health] = $this->visit();

        $this->summary($pool)->remember($state, $health);

        self::assertSame(self::EXPECTED, $this->summary($pool)->last());
    }

    public function testEachWebServerHasItsOwnSummary(): void
    {
        $pool = new ArrayAdapter();
        [$state, $health] = $this->visit();

        $this->summary($pool, 'web-1')->remember($state, $health);

        self::assertNull($this->summary($pool, 'web-2')->last());
        self::assertNull($this->summary($pool, null)->last());
        self::assertSame(self::EXPECTED, $this->summary($pool, 'web-1')->last());
    }

    public function testItIsForgottenAfterFifteenMinutes(): void
    {
        $pool = new ArrayAdapter();
        [$state, $health] = $this->visit();
        $this->summary($pool)->remember($state, $health);

        $this->clock->sleep(900);
        self::assertSame(self::EXPECTED, $this->summary($pool)->last());

        $this->clock->sleep(1);
        self::assertNull($this->summary($pool)->last());
    }

    public function testNothingIsWrittenForAnEngineFailureNorACacheOutOfOrder(): void
    {
        $pool = new CountingCachePool();
        [$state, $health] = $this->visit();
        $failed = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], [], 'Cannot reach redis://cache');
        $outOfOrder = new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, $state->components, []);

        $this->summary($pool)->remember($failed, new StackHealth([], []));
        $this->summary($pool)->remember($outOfOrder, $health);

        self::assertSame([], $pool->calls);
        self::assertNull($this->summary($pool)->last());
    }

    public function testReadingBackWhatWasJustRememberedCostsNoCacheRead(): void
    {
        $pool = new CountingCachePool();
        [$state, $health] = $this->visit();
        $summary = $this->summary($pool);

        $summary->remember($state, $health);
        $pool->reset();

        self::assertSame(self::EXPECTED, $summary->last());
        self::assertSame(0, $pool->roundTrips());

        $other = $this->summary($pool);
        self::assertSame(self::EXPECTED, $other->last());
        self::assertSame(self::EXPECTED, $other->last());
        self::assertSame(1, $pool->roundTrips());
    }

    public function testTheDetailOfAComponentReplacesWhatIsKeptOfIt(): void
    {
        $pool = new CountingCachePool();
        [$state, $health] = $this->visit();
        $this->summary($pool)->remember($state, $health);
        $this->clock->sleep(60);
        $pool->reset();

        $summary = $this->summary($pool);
        $summary->update(Component::Symfony, ...$this->read(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()])));

        $expected = ['at' => Snapshots::NOW, 'critical' => 0, 'warning' => 1, 'components' => ['system' => 'warning', 'php' => 'healthy', 'symfony' => 'healthy']];
        self::assertSame($expected, $summary->last());
        self::assertSame($expected, $this->summary($pool)->last(), 'it keeps the date of the read of the whole stack');
        self::assertSame(['getItem' => 3, 'save' => 1], $pool->calls);
    }

    public function testADetailThatFindsNothingNewWritesNothing(): void
    {
        $pool = new CountingCachePool();
        [$state, $health] = $this->visit();
        $this->summary($pool)->remember($state, $health);
        $pool->reset();

        $this->summary($pool)->update(Component::Symfony, ...$this->read(Snapshots::of(Component::Symfony, ['symfony' => ['debug' => true] + Snapshots::symfony()])));

        self::assertSame(['getItem' => 1], $pool->calls);
    }

    public function testADetailAddsNeitherASummaryNorAComponentNorAnInstance(): void
    {
        $pool = new CountingCachePool();
        $php = $this->read(Snapshots::of(Component::Php, ['php' => ['display_errors' => '1'] + Snapshots::php()]));

        $this->summary($pool)->update(Component::Php, ...$php);
        self::assertNull($this->summary($pool)->last());

        $this->summary($pool)->remember(...$this->read(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()])));
        $this->summary($pool)->update(Component::Php, ...$php);
        $this->summary($pool)->update(Component::Symfony, ...$this->read(new InstanceState('other', null, 'No such kernel', null)));

        self::assertSame(['at' => Snapshots::NOW, 'critical' => 0, 'warning' => 0, 'components' => ['symfony' => 'healthy']], $this->summary($pool)->last());
        self::assertSame(1, $pool->calls['save'] ?? 0);
    }

    public function testADetailLeavesTheOtherInstancesOfItsComponent(): void
    {
        $pool = new ArrayAdapter();
        $healthy = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]);
        $this->summary($pool)->remember(...$this->read(
            new InstanceState('main', null, null, $healthy),
            new InstanceState('reports', null, 'Connection refused', null),
        ));

        $this->summary($pool)->update(Component::Symfony, ...$this->read(new InstanceState('main', null, null, Snapshots::of(Component::Symfony, ['symfony' => ['debug' => true] + Snapshots::symfony()]))));

        self::assertSame(['at' => Snapshots::NOW, 'critical' => 1, 'warning' => 1, 'components' => ['symfony' => 'critical']], $this->summary($pool)->last());
    }

    public function testADetailStillReadingOnlyWorsensWhatIsKept(): void
    {
        $pool = new ArrayAdapter();
        [$state, $health] = $this->visit();
        $this->summary($pool)->remember($state, $health);
        $reading = fn(array $symfony, array $states = []): array => $this->read(Snapshots::of(Component::Symfony, ['symfony' => $symfony], $states + ['symfony.advisories' => ResultState::Pending]));

        $this->summary($pool)->update(Component::Symfony, ...$reading(Snapshots::symfony()));
        $this->summary($pool)->update(Component::Symfony, ...$reading([], ['symfony' => ResultState::Pending]));
        self::assertSame(self::EXPECTED, $this->summary($pool)->last(), 'neither a healthy verdict nor an unknown one replaces a critical one');

        $this->summary($pool)->remember(...$this->read(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()])));
        $this->summary($pool)->update(Component::Symfony, ...$reading([], ['symfony' => ResultState::Pending]));
        self::assertSame(['symfony' => 'healthy'], $this->summary($pool)->last()['components'] ?? null, 'a value not read yet tells nothing');

        $this->summary($pool)->update(Component::Symfony, ...$reading(['debug' => true] + Snapshots::symfony()));
        self::assertSame(['at' => Snapshots::NOW, 'critical' => 1, 'warning' => 0, 'components' => ['symfony' => 'critical']], $this->summary($pool)->last());
    }

    public function testADetailUpdatesNothingOfAnEngineFailureACacheOutOfOrderNorASummaryForgotten(): void
    {
        $pool = new CountingCachePool();
        [$state, $health] = $this->visit();
        $this->summary($pool)->remember($state, $health);
        [$read, $healthy] = $this->read(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]));
        $pool->reset();

        $this->summary($pool)->update(Component::Symfony, new StackState('web-1', Snapshots::NOW, CacheState::Working, $read->components, [], 'Cannot reach redis://cache'), $healthy);
        $this->summary($pool)->update(Component::Symfony, new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, $read->components, []), $healthy);

        self::assertSame(self::EXPECTED, $this->summary($pool)->last());

        $this->clock->sleep(901);
        $this->summary($pool)->update(Component::Symfony, $read, $healthy);

        self::assertSame(0, $pool->calls['save'] ?? 0);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function payloadsOfUnknownShape(): iterable
    {
        $instance = self::KEPT['components']['php'][''];

        yield 'a string' => ['2 critical'];
        yield 'an empty array' => [[]];
        yield 'a date as a string' => [['at' => '1780000000'] + self::KEPT];
        yield 'no components' => [array_diff_key(self::KEPT, ['components' => true])];
        yield 'components as a string' => [['components' => 'php'] + self::KEPT];
        yield 'a component without name' => [['components' => [['' => $instance]]] + self::KEPT];
        yield 'a component without its instances' => [['components' => ['php' => 'healthy']] + self::KEPT];
        yield 'an instance as a string' => [['components' => ['php' => ['' => 'healthy']]] + self::KEPT];
        yield 'a verdict as a number' => [['components' => ['php' => ['' => ['verdict' => 1] + $instance]]] + self::KEPT];
        yield 'a verdict that is none' => [['components' => ['php' => ['' => ['verdict' => 'flaky'] + $instance]]] + self::KEPT];
        yield 'a count as a float' => [['components' => ['php' => ['' => ['critical' => 1.0] + $instance]]] + self::KEPT];
        yield 'a negative critical count' => [['components' => ['php' => ['' => ['critical' => -1] + $instance]]] + self::KEPT];
        yield 'a negative warning count' => [['components' => ['php' => ['' => ['warning' => -2] + $instance]]] + self::KEPT];
        yield 'no warning count' => [['components' => ['php' => ['' => array_diff_key($instance, ['warning' => true])]]] + self::KEPT];
    }

    #[DataProvider('payloadsOfUnknownShape')]
    public function testAPayloadOfUnknownShapeIsNoSummary(mixed $payload): void
    {
        $pool = new ArrayAdapter();
        $pool->save($pool->getItem('jmonitor.stack.summary.' . (new WebNode('web-1'))->keyPrefix() . 'last')->set($payload));

        self::assertNull($this->summary($pool)->last());
    }

    public function testAPayloadIsReadWhateverTheOrderOfItsKeysAndWithoutItsExtraKeys(): void
    {
        $pool = new ArrayAdapter();
        $components = self::KEPT['components'];
        $components['php'][''] = ['warning' => 0, 'hint' => 'none', 'critical' => 0, 'verdict' => 'healthy'];
        $payload = ['components' => $components, 'warning' => 7, 'node' => 'web-1', 'at' => Snapshots::NOW];
        $pool->save($pool->getItem('jmonitor.stack.summary.' . (new WebNode('web-1'))->keyPrefix() . 'last')->set($payload));

        self::assertSame(self::EXPECTED, $this->summary($pool)->last());
    }

    public function testAPoolThatThrowsGivesNoSummaryAndNoException(): void
    {
        $logger = self::logger();
        [$state, $health] = $this->visit();
        $summary = new StackSummary(new ServiceLocator(['cache' => static fn(): ThrowingCachePool => new ThrowingCachePool()]), new WebNode('web-1'), $this->clock, $logger);
        $broken = new StackSummary(new ServiceLocator(['cache' => static fn(): never => throw new \RuntimeException('No such pool')]), new WebNode('web-1'), $this->clock, $logger);

        self::assertNull($summary->last());
        self::assertNull($broken->last());
        $summary->remember($state, $health);

        self::assertSame([
            'warning The summary of the live stack could not be read: Connection refused',
            'warning The summary of the live stack could not be read: No such pool',
            'warning The summary of the live stack could not be written: Connection refused',
        ], $logger->messages);
    }

    public function testItForgetsBetweenTwoRequests(): void
    {
        $pool = new CountingCachePool();
        [$state, $health] = $this->visit();
        $summary = $this->summary($pool);
        $summary->remember($state, $health);
        $pool->clear();

        self::assertSame(self::EXPECTED, $summary->last());

        $summary->reset();
        $pool->reset();

        self::assertNull($summary->last());
        self::assertSame(1, $pool->roundTrips());
    }

    /**
     * @return array{StackState, StackHealth} a disk 90 % full, debug mode in prod
     */
    private function visit(): array
    {
        $system = Snapshots::system();
        $system['disk']['free'] = 10_000_000_000;
        $state = Snapshots::stack(
            Snapshots::of(Component::System, ['system' => $system]),
            Snapshots::of(Component::Php, ['php' => Snapshots::php()]),
            Snapshots::of(Component::Symfony, ['symfony' => ['debug' => true] + Snapshots::symfony()]),
        );

        return [$state, (new StackChecks([], false, $this->clock))->health($state)];
    }

    /**
     * @param ComponentSnapshot|InstanceState ...$instances snapshots of any component, or instances of Symfony
     *
     * @return array{StackState, StackHealth}
     */
    private function read(ComponentSnapshot|InstanceState ...$instances): array
    {
        $symfony = array_values(array_filter($instances, static fn(ComponentSnapshot|InstanceState $instance): bool => $instance instanceof InstanceState));
        $state = $symfony === [] ? Snapshots::stack(...$instances) : Snapshots::state(['symfony' => $symfony]);

        return [$state, (new StackChecks([], false, $this->clock))->health($state)];
    }

    private function summary(CacheItemPoolInterface $pool, ?string $node = 'web-1'): StackSummary
    {
        return new StackSummary(new ServiceLocator(['cache' => static fn(): CacheItemPoolInterface => $pool]), new WebNode($node ?? ''), $this->clock);
    }

    /** @return AbstractLogger&object{messages: list<string>} */
    private static function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = $level . ' ' . strtr((string) $message, ['{reason}' => (string) ($context['reason'] ?? '')]);
            }
        };
    }
}
