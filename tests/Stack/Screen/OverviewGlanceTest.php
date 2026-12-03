<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\View\CardMessage;
use Jmonitor\JmonitorBundle\Dashboard\View\CardRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\StackReaderInterface;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Read\StackSummary;
use Jmonitor\JmonitorBundle\Stack\Screen\CardBuilder;
use Jmonitor\JmonitorBundle\Stack\Screen\OverviewGlance;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Stack\WebNode;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\CountingCachePool;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\DatabasePayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\FakeStackReader;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class OverviewGlanceTest extends TestCase
{
    private MockClock $clock;

    private CountingCachePool $pool;

    /** @var list<string> the services asked to the locator of the glance */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('@' . Snapshots::NOW);
        $this->pool = new CountingCachePool();
    }

    public function testItGivesOneLinkedRowPerInstanceReadNamedByItsComponentWithItsInstanceApart(): void
    {
        $state = Snapshots::state([
            'php' => [new InstanceState(null, null, null, Snapshots::of(Component::Php, ['php' => Snapshots::php()]))],
            'postgresql' => [
                self::postgresql('main', true),
                self::postgresql('reports', true),
                self::postgresql('spare', false),
            ],
        ]);

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertSame(
            [
                ['component-php', 'PHP', null, 'stack/php', []],
                ['component-postgresql.main', 'PostgreSQL', 'main', 'stack/postgresql', ['connection' => 'main']],
                ['component-postgresql.reports', 'PostgreSQL', 'reports', 'stack/postgresql', ['connection' => 'reports']],
            ],
            array_map(static fn(CardRow $row): array => [$row->id, $row->name, $row->detail, $row->path, $row->query], $glance->rows),
        );
        self::assertSame(['8.4.23', '17.2', '17.2'], array_map(static fn(CardRow $row): ?string => $row->value, $glance->rows), 'the version of the card, without the name of the row');
        self::assertSame('1 more connection', $glance->more);
        self::assertNull($glance->notice);
    }

    public function testTheVersionOfARowLosesTheNameOfItsComponentButAnotherProductKeepsItsOwn(): void
    {
        $variables = DatabasePayloads::mysqlVariables();
        $mariadb = ['version' => '11.4.2-MariaDB', 'version_comment' => 'mariadb.org binary distribution'] + $variables;
        $state = Snapshots::state(['mysql' => [
            new InstanceState('main', 'app', null, Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus(), 'mysql.variables' => $variables]), new Server('db1:3306', 'db1:3306')),
            new InstanceState('legacy', 'app', null, Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus(), 'mysql.variables' => $mariadb]), new Server('db2:3306', 'db2:3306')),
        ]]);

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertSame(['8.4.0', 'MariaDB 11.4.2'], array_map(static fn(CardRow $row): ?string => $row->value, $glance->rows));
    }

    public function testUnderItsNameEachCriticalAndWarningPointOfTheInstanceInItsToneAndTheDotTellsTheVerdict(): void
    {
        $glance = $this->glance(new FakeStackReader(self::troubled()))->glance();

        self::assertSame(
            [
                ['Server', 'warn', [['Disk is 90' . Figures::NBSP . '% full', 'warn']]],
                ['PHP', 'ok', []],
                ['Symfony', 'bad', [['Debug mode is on in the prod environment', 'bad']]],
            ],
            array_map(static fn(CardRow $row): array => [$row->name, $row->tone, self::messages($row)], $glance->rows),
            'the Info point of PHP-FPM writes nothing',
        );
    }

    public function testAnInstanceWithACriticalAndAWarningPointWritesBothInTheOrderOfTheHealthUnderARedDot(): void
    {
        $system = Snapshots::system();
        $system['ram']['available'] = 200_000_000;
        $system['disk']['free'] = 10_000_000_000;
        $state = Snapshots::stack(Snapshots::of(Component::System, ['system' => $system]));
        $health = (new StackChecks([], false, $this->clock))->health($state);

        $row = $this->glance(new FakeStackReader($state))->glance()->rows[0];

        self::assertSame(
            [['system.memory', 'bad'], ['system.disk', 'warn']],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity === Severity::Critical ? 'bad' : 'warn'], $health->of(Component::System)),
        );
        self::assertSame(
            array_map(static fn(Finding $finding): array => [$finding->headline, $finding->severity === Severity::Critical ? 'bad' : 'warn'], $health->of(Component::System)),
            self::messages($row),
        );
        self::assertSame('bad', $row->tone);
    }

    public function testTheDotOfARowTakesTheToneOfItsWorstPointRatherThanAnUnknownVerdict(): void
    {
        $state = Snapshots::state(['redis' => [new InstanceState('ghost', null, 'Unknown Redis DSN "ghost".', null)]]);
        $health = (new StackChecks([], false, $this->clock))->health($state);

        $row = $this->glance(new FakeStackReader($state))->glance()->rows[0];

        self::assertSame('Unknown', $health->verdict(Component::Redis, 'ghost')->label());
        self::assertSame(['warn', [['Redis is not available', 'warn']]], [$row->tone, self::messages($row)]);

        $failed = Snapshots::state(['mysql' => [new InstanceState('main', 'shop', null, new ComponentSnapshot(Component::Mysql, [
            'mysql' => new CollectorResult('mysql', [], ResultState::Failed, 'SQLSTATE[HY000] [2002]: Connection refused', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]), new Server('db1:3306', 'db1:3306'))]]);
        $ignored = $this->glance(new FakeStackReader($failed), ['mysql.failed'])->glance()->rows[0];

        self::assertSame(['unknown', [['SQLSTATE[HY000] [2002]: Connection refused', 'unknown']]], [$ignored->tone, self::messages($ignored)], 'without a point, the dot is the verdict');
    }

    public function testAFailureToldByAPointWritesItsHeadlineNotItsCauseAndTheRowKeepsItsVersion(): void
    {
        $php = Snapshots::php();
        unset($php['fpm']);
        $state = Snapshots::state([
            'php' => [new InstanceState(null, null, null, new ComponentSnapshot(Component::Php, [
                'php' => new CollectorResult('php', $php, ResultState::Stale, 'The PHP endpoint answered 502: Bad Gateway.', Snapshots::NOW - 120, expiresAt: Snapshots::NOW + 300),
            ]))],
            'mysql' => [new InstanceState('main', 'shop', null, new ComponentSnapshot(Component::Mysql, [
                'mysql' => new CollectorResult('mysql', [], ResultState::Failed, 'SQLSTATE[HY000] [2002]: Connection refused', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
            ]), new Server('db1:3306', 'db1:3306'))],
        ]);

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertSame(
            [
                ['component-php', 'warn', [['PHP could not be read again', 'warn']]],
                ['component-mysql.main', 'bad', [['MySQL cannot be reached', 'bad']]],
            ],
            array_map(static fn(CardRow $row): array => [$row->id, $row->tone, self::messages($row)], $glance->rows),
        );
    }

    public function testWithoutAPointAnInstanceThatCouldNotBeReadSaysWhyInGrey(): void
    {
        $state = Snapshots::state([
            'mysql' => [new InstanceState('main', 'shop', null, new ComponentSnapshot(Component::Mysql, [
                'mysql' => new CollectorResult('mysql', [], ResultState::Failed, 'SQLSTATE[HY000] [2002]: Connection refused', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
            ]), new Server('db1:3306', 'db1:3306'))],
        ]);

        $row = $this->glance(new FakeStackReader($state), ['mysql.failed'])->glance()->rows[0];

        self::assertSame([['SQLSTATE[HY000] [2002]: Connection refused', 'unknown']], self::messages($row));
    }

    public function testAnInstanceNeverReadSaysReadingInGrey(): void
    {
        $state = Snapshots::stack(Snapshots::of(Component::Php, [], ['php' => ResultState::Pending]));

        $row = $this->glance(new FakeStackReader($state))->glance()->rows[0];

        self::assertSame(['unknown', [['Reading…', 'unknown']]], [$row->tone, self::messages($row)]);
    }

    public function testEveryCriticalAndWarningPointIsUnderTheRowOfItsInstance(): void
    {
        $status = DatabasePayloads::mysqlStatus();
        $status['Threads_connected'] = '99';
        $mysql = Snapshots::of(Component::Mysql, ['mysql' => $status, 'mysql.variables' => DatabasePayloads::mysqlVariables()]);
        $system = Snapshots::system();
        $system['disk']['free'] = 10_000_000_000;
        $state = Snapshots::state([
            'system' => [new InstanceState(null, null, null, Snapshots::of(Component::System, ['system' => $system]))],
            'php' => [new InstanceState(null, null, null, Snapshots::of(Component::Php, ['php' => Snapshots::php()]))],
            'symfony' => [new InstanceState(null, null, null, Snapshots::of(Component::Symfony, ['symfony' => ['debug' => true] + Snapshots::symfony()]))],
            'mysql' => [new InstanceState('default', 'app', null, $mysql, new Server('db1:3306', 'db1:3306')), new InstanceState('ghost', null, 'Unknown Doctrine connection "ghost".', null)],
        ]);
        $health = (new StackChecks([], false, $this->clock))->health($state);
        $points = array_values(array_filter($health->findings, static fn(Finding $finding): bool => $finding->severity !== Severity::Info));

        $rows = $this->glance(new FakeStackReader($state))->glance()->rows;
        $written = [];
        foreach ($rows as $row) {
            foreach ($row->messages as $message) {
                $written[] = [$row->id, $message->text];
            }
        }

        $expected = array_map(static fn(Finding $finding): array => ['component-' . $finding->component->value . ($finding->instance === null ? '' : '.' . $finding->instance), $finding->headline], $points);
        sort($expected);
        sort($written);

        self::assertGreaterThanOrEqual(4, \count($points));
        self::assertSame($expected, $written, 'each point under its instance, and no other line');
    }

    public function testAnInstanceInErrorBeyondThoseReadHasItsRowWithItsPointAndIsNotOneMore(): void
    {
        $read = array_map(static fn(int $i): InstanceState => self::postgresql('c' . $i, true), range(1, 8));
        $state = Snapshots::state(['postgresql' => [...$read, new InstanceState('ghost', null, 'Unknown Doctrine connection "ghost".', null), self::postgresql('spare', false)]]);

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertCount(9, $glance->rows);
        self::assertSame('1 more connection', $glance->more);
        $ghost = $glance->rows[8];
        self::assertSame(['component-postgresql.ghost', 'ghost', null, 'stack/postgresql', ['connection' => 'ghost']], [$ghost->id, $ghost->detail, $ghost->value, $ghost->path, $ghost->query]);
        self::assertSame([['PostgreSQL is not available', 'warn']], self::messages($ghost));
    }

    public function testAnEngineFailureGivesANoticeAndTheWebServerAlone(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], [], 'Cannot reach redis://cache:6379: Connection refused');

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertEquals(new StackGlance(notice: new Notice('bad', 'The stack could not be read', 'Cannot reach redis://cache:6379: Connection refused'), node: 'web-1'), $glance);
    }

    public function testACacheOutOfOrderKeepsTheRowsReadInProcessWithoutSayingReading(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, Snapshots::stack(
            Snapshots::of(Component::Php, ['php' => Snapshots::php()], ['eol.php' => ResultState::Pending]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]),
        )->components, []);

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertEquals(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown. Check the cache.app pool of the application.'), $glance->notice);
        self::assertSame(['component-php', 'component-symfony'], array_map(static fn(CardRow $row): string => $row->id, $glance->rows));
        self::assertSame([[], []], array_map(self::messages(...), $glance->rows));
        self::assertSame('web-1', $glance->node);
        self::assertNull($this->summary()->last(), 'a cache out of order keeps no summary');
    }

    public function testNoComponentGivesNeitherRowNorNotice(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], ['php' => 'turned off']);

        self::assertEquals(new StackGlance(node: 'web-1'), $this->glance(new FakeStackReader($state))->glance());
    }

    public function testItRemembersTheSummaryAtEveryRead(): void
    {
        $this->glance(new FakeStackReader(self::troubled()))->glance();

        self::assertSame(
            ['at' => Snapshots::NOW, 'critical' => 1, 'warning' => 1, 'components' => ['system' => 'warning', 'php' => 'healthy', 'symfony' => 'critical']],
            $this->summary()->last(),
        );

        $this->clock->sleep(30);
        $this->glance(new FakeStackReader(self::reading()))->glance();

        self::assertSame(
            ['at' => Snapshots::NOW + 30, 'critical' => 0, 'warning' => 0, 'components' => ['php' => 'healthy', 'symfony' => 'healthy']],
            $this->summary()->last(),
            'what is still read does not keep the summary of an earlier read',
        );
    }

    public function testItDoesNotRememberAFailedEngine(): void
    {
        $this->glance(new FakeStackReader(self::troubled()))->glance();
        $remembered = $this->summary()->last();
        $this->clock->sleep(30);
        $this->pool->reset();

        $this->glance(new FakeStackReader(new StackState('web-1', Snapshots::NOW, CacheState::Working, [], [], 'Connection refused')))->glance();

        self::assertNotNull($remembered);
        self::assertSame([], $this->pool->calls, 'nothing is written');
        self::assertSame($remembered, $this->summary()->last());
    }

    public function testBuildingItBuildsNoReader(): void
    {
        $reader = new FakeStackReader(self::troubled());

        $glance = $this->glance($reader);

        self::assertSame([], $this->asked);
        self::assertSame([], $reader->calls);

        $glance->glance();

        self::assertSame([StackReaderInterface::class, StackChecks::class, StackSummary::class], $this->asked);
    }

    public function testItAlwaysReadsAsAPageAndNeverTheQueues(): void
    {
        $reader = new FakeStackReader(self::troubled());
        $glance = $this->glance($reader);

        $glance->glance();
        $glance->glance();

        self::assertSame(['overview Page', 'overview Page'], $reader->calls);
    }

    /**
     * A disk 90 % full read an hour ago, debug mode in prod, the Info check on PHP-FPM.
     */
    private static function troubled(): StackState
    {
        $system = Snapshots::system();
        $system['disk']['free'] = 10_000_000_000;

        return Snapshots::stack(
            Snapshots::of(Component::System, ['system' => $system], ['system' => ResultState::Stale]),
            Snapshots::of(Component::Php, ['php' => Snapshots::php()]),
            Snapshots::of(Component::Symfony, ['symfony' => ['debug' => true] + Snapshots::symfony()]),
        );
    }

    /**
     * PHP read, the Flex recipes of Symfony still read.
     */
    private static function reading(): StackState
    {
        $php = Snapshots::php();
        unset($php['fpm']);

        return Snapshots::stack(
            Snapshots::of(Component::Php, ['php' => $php]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]),
        );
    }

    private static function postgresql(string $name, bool $read): InstanceState
    {
        $snapshot = $read ? Snapshots::of(Component::Postgresql, ['postgresql' => DatabasePayloads::postgresqlActivity(), 'postgresql.settings' => DatabasePayloads::postgresqlSettings()]) : null;

        return new InstanceState($name, $name, null, $snapshot, new Server('db1:5432', 'db1:5432'));
    }

    private function summary(): StackSummary
    {
        return new StackSummary(new ServiceLocator(['cache' => fn(): CountingCachePool => $this->pool]), new WebNode('web-1'), $this->clock);
    }

    /**
     * @return list<array{string, string}>
     */
    private static function messages(CardRow $row): array
    {
        return array_map(static fn(CardMessage $message): array => [$message->text, $message->tone], $row->messages);
    }

    /**
     * @param list<string> $ignored
     */
    private function glance(StackReaderInterface $reader, array $ignored = []): OverviewGlance
    {
        $summary = $this->summary();
        $services = [
            StackReaderInterface::class => static fn(): StackReaderInterface => $reader,
            StackChecks::class => fn(): StackChecks => new StackChecks($ignored, false, $this->clock),
            StackSummary::class => static fn(): StackSummary => $summary,
        ];

        return new OverviewGlance(new ServiceLocator(array_map(fn(\Closure $factory): \Closure => function () use ($factory): object {
            $service = $factory();
            $this->asked[] = $service instanceof StackReaderInterface ? StackReaderInterface::class : $service::class;

            return $service;
        }, $services)), new CardBuilder($this->clock), $this->clock);
    }
}
