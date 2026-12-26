<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\RecentMemory;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentComponent;
use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentPill;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\ServerCard;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\StackReaderInterface;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Screen\CardBuilder;
use Jmonitor\JmonitorBundle\Stack\Screen\OverviewGlance;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\DatabasePayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\FakeStackReader;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class OverviewGlanceTest extends TestCase
{
    private MockClock $clock;

    /** @var list<string> the services asked to the locator of the glance */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('@' . Snapshots::NOW);
    }

    public function testTheServerHasItsCardAndEveryOtherComponentOnePill(): void
    {
        $glance = $this->glance(new FakeStackReader(self::troubled()))->glance();

        self::assertNotNull($glance->server);
        self::assertSame(['stack/system', 'warn', false, null], [$glance->server->path, $glance->server->tone, $glance->server->reading, $glance->server->reason]);
        self::assertSame(
            [
                ['php', 'PHP', 'ok', '8.4.23', 'PHP-FPM reached pm.max_children 3 times since PHP-FPM started', 'stack/php', []],
                ['symfony', 'Symfony', 'bad', '7.4.2', 'Debug mode is on in the prod environment', 'stack/symfony', []],
            ],
            array_map(static fn(ComponentPill $pill): array => [$pill->id, $pill->name, $pill->tone, $pill->version, $pill->hint, $pill->path, $pill->query], $glance->pills),
            'the Info check of PHP-FPM tones nothing',
        );
        self::assertSame([true, false], array_map(static fn(ComponentPill $pill): bool => $pill->info, $glance->pills));
        self::assertSame('bad', $glance->tone());
        self::assertNull($glance->notice);
    }

    public function testTheCardOfTheServerHasThreeGauges(): void
    {
        $system = Snapshots::system();
        $system['disk']['free'] = 10_000_000_000;
        $state = Snapshots::stack(Snapshots::of(Component::System, ['system' => $system]));

        $server = $this->glance(new FakeStackReader($state))->glance()->server;

        self::assertNotNull($server);
        self::assertSame(['CPU', 'Memory', 'Disk'], array_map(static fn(Gauge $gauge): string => $gauge->label, $server->gauges));
        self::assertSame(['ok', 'ok', 'warn'], array_map(static fn(Gauge $gauge): string => $gauge->tone, $server->gauges));
        self::assertSame('warn', $server->tone);
        self::assertSame(Snapshots::NOW, $server->readAt);

        foreach ($server->gauges as $gauge) {
            self::assertNotNull($gauge->percent, $gauge->label);
            self::assertNotNull($gauge->detail, $gauge->label);
        }
    }

    public function testAServerThatCouldNotBeReadSaysWhyWithoutGauges(): void
    {
        $state = Snapshots::stack(new ComponentSnapshot(Component::System, [
            'system' => new CollectorResult('system', [], ResultState::Failed, '/proc is not readable', expiresAt: Snapshots::NOW + 300),
        ]));

        $server = $this->glance(new FakeStackReader($state))->glance()->server;

        self::assertNotNull($server);
        self::assertSame([], $server->gauges);
        self::assertNotNull($server->reason);
        self::assertFalse($server->reading);
    }

    public function testAServerNeverReadSaysReading(): void
    {
        $state = Snapshots::stack(Snapshots::of(Component::System, [], ['system' => ResultState::Pending]));

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertNotNull($glance->server);
        self::assertSame([[], true, 'unknown'], [$glance->server->gauges, $glance->server->reading, $glance->server->tone]);
        self::assertTrue($glance->reading);
    }

    public function testAPillTakesTheToneOfItsWorstInstanceAndOpensIt(): void
    {
        $state = Snapshots::state(['postgresql' => [
            self::postgresql('main', true),
            new InstanceState('reports', 'reports', null, new ComponentSnapshot(Component::Postgresql, [
                'postgresql' => new CollectorResult('postgresql', [], ResultState::Failed, 'SQLSTATE[08006] Connection refused', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
            ]), new Server('db2:5432', 'db2:5432')),
            self::postgresql('spare', false),
        ]]);

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertCount(1, $glance->pills);
        $pill = $glance->pills[0];
        self::assertSame(['postgresql', 'PostgreSQL', 'bad', 'stack/postgresql', ['connection' => 'reports']], [$pill->id, $pill->name, $pill->tone, $pill->path, $pill->query]);
        self::assertNotNull($pill->hint);
        self::assertStringNotContainsString('SQLSTATE', $pill->hint, 'the technical cause stays on the detail');
        self::assertFalse($pill->reading);
        self::assertSame('1 more connection', $glance->more);
    }

    public function testAPillOnlySaysAVersionItsInstancesShare(): void
    {
        $variables = DatabasePayloads::mysqlVariables();
        $mariadb = ['version' => '11.4.2-MariaDB', 'version_comment' => 'mariadb.org binary distribution'] + $variables;
        $main = new InstanceState('main', 'app', null, Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus(), 'mysql.variables' => $variables]), new Server('db1:3306', 'db1:3306'));
        $legacy = new InstanceState('legacy', 'app', null, Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus(), 'mysql.variables' => $mariadb]), new Server('db2:3306', 'db2:3306'));

        self::assertSame('8.4.0', $this->glance(new FakeStackReader(Snapshots::state(['mysql' => [$main]])))->glance()->pills[0]->version, 'without the name of the pill');
        self::assertSame('MariaDB 11.4.2', $this->glance(new FakeStackReader(Snapshots::state(['mysql' => [$legacy]])))->glance()->pills[0]->version, 'another product keeps its name');
        self::assertNull($this->glance(new FakeStackReader(Snapshots::state(['mysql' => [$main, $legacy]])))->glance()->pills[0]->version);
    }

    public function testAHealthyPillTellsItsInformativeChecksAndOpensTheFirstInstanceThatRaisesOne(): void
    {
        $limited = static fn(string $name): InstanceState => new InstanceState($name, $name, null, Snapshots::of(Component::Postgresql, [
            'postgresql' => ['hidden_sessions' => 4] + DatabasePayloads::postgresqlActivity(),
            'postgresql.settings' => DatabasePayloads::postgresqlSettings(),
        ]), new Server($name . ':5432', $name . ':5432'));
        $pill = fn(array $instances, string ...$ignored): ComponentPill => $this->glance(
            new FakeStackReader(Snapshots::state(['postgresql' => $instances])),
            ['postgresql.idle_in_transaction', 'postgresql.blocked_sessions', ...array_values($ignored)],
        )->glance()->pills[0];
        $main = self::postgresql('main', true);

        $healthy = $pill([$main]);
        self::assertSame(['ok', false, null], [$healthy->tone, $healthy->info, $healthy->hint]);

        $informed = $pill([$main, $limited('reports'), $limited('archive')]);
        self::assertSame(['ok', true, ['connection' => 'reports']], [$informed->tone, $informed->info, $informed->query]);
        self::assertNotNull($informed->hint);
        self::assertStringNotContainsString('info checks', $informed->hint, 'one check on two connections is told by its headline');

        $ignored = $pill([$main, $limited('reports')], 'postgresql.limited_role');
        self::assertSame([false, null], [$ignored->info, $ignored->hint]);
    }

    public function testAPillThatIsNotHealthyOnlyTellsWhatIsWrong(): void
    {
        $state = Snapshots::stack(Snapshots::of(Component::Symfony, [
            'symfony' => ['debug' => true] + Snapshots::symfony(),
            'symfony.flex' => ['up_to_date' => false, 'outdated_recipes' => ['symfony/console']],
        ]));

        $pill = $this->glance(new FakeStackReader($state))->glance()->pills[0];

        self::assertSame(['bad', false, 'Debug mode is on in the prod environment'], [$pill->tone, $pill->info, $pill->hint]);
    }

    public function testTheMemoryOfTheServerThatAnsweredIsJudgedOverTheLastMinutes(): void
    {
        $system = Snapshots::system();
        $system['ram']['available'] = (int) ($system['ram']['total'] * 0.1);
        $state = Snapshots::state(['system' => [new InstanceState(null, null, null, Snapshots::of(Component::System, ['system' => $system]))]]);
        $state = new StackState('web-1', $state->readAt, $state->cache, $state->components, $state->notDetected);
        $reader = new FixedReader();
        $server = fn(array $ignored = []): ?ServerCard => $this->glance(new FakeStackReader($state), $ignored)->glance(false, new RecentMemory($reader, Snapshots::NOW))->server;

        self::assertSame('warn', $server()?->tone, 'without a measure, the one of now is judged');
        self::assertSame([[Period::OneHour, Snapshots::NOW, [Metric::SYSTEM_MEMORY], 'web-1', 0]], $reader->averageRequests);

        $reader->averages = [Metric::SYSTEM_MEMORY => array_fill(0, 60, 80.0)];

        self::assertSame(['ok', "90\u{00A0}%"], [$server()?->tone, $server()?->gauges[1]->value], 'the gauge keeps the value of now');

        $reader->averageRequests = [];
        $server(['system.memory']);

        self::assertSame([], $reader->averageRequests, 'an ignored check reads nothing');
    }

    public function testAnInstanceWithACriticalAndAWarningCheckIsCritical(): void
    {
        $system = Snapshots::system();
        $system['ram']['available'] = 200_000_000;
        $system['disk']['free'] = 10_000_000_000;
        $state = Snapshots::stack(Snapshots::of(Component::System, ['system' => $system]));
        $health = (new StackChecks([], false, $this->clock))->health($state);

        $server = $this->glance(new FakeStackReader($state))->glance()->server;

        self::assertSame(
            [['system.memory', 'bad'], ['system.disk', 'warn']],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity === Severity::Critical ? 'bad' : 'warn'], $health->of(Component::System)),
        );
        self::assertNotNull($server);
        self::assertSame('bad', $server->tone);
    }

    public function testItListsTheCriticalAndWarningChecksOncePerComponentLeadingToTheFirstInstanceThatRaisesThem(): void
    {
        $system = Snapshots::system();
        $system['ram']['available'] = 200_000_000;
        $system['disk']['free'] = 10_000_000_000;
        $unreachable = static fn(string $name, string $server): InstanceState => new InstanceState($name, $name, null, new ComponentSnapshot(Component::Postgresql, [
            'postgresql' => new CollectorResult('postgresql', [], ResultState::Failed, 'SQLSTATE[08006] Connection refused', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]), new Server($server, $server));
        $state = Snapshots::stack(
            Snapshots::of(Component::System, ['system' => $system]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.advisories' => ResultState::Failed]),
            $unreachable('reports', 'db2:5432'),
            $unreachable('archive', 'db3:5432'),
        );
        $health = (new StackChecks([], false, $this->clock))->health($state);

        $alerts = $this->glance(new FakeStackReader($state))->glance()->alerts;

        self::assertContains('symfony.advisories.failed', array_map(static fn(Finding $finding): string => $finding->id, $health->findings));
        self::assertCount(2, array_filter($health->findings, static fn(Finding $finding): bool => $finding->id === 'postgresql.failed'), 'both connections raise it');
        self::assertSame(
            [
                ['system.memory', 'bad', 'Server', 'stack/system', []],
                ['postgresql.failed', 'bad', 'PostgreSQL', 'stack/postgresql', ['connection' => 'reports']],
                ['system.disk', 'warn', 'Server', 'stack/system', []],
            ],
            array_map(static fn(Alert $alert): array => [$alert->id, $alert->tone, $alert->source, $alert->path, $alert->query], $alerts),
        );
        self::assertStringNotContainsString('SQLSTATE', $alerts[1]->headline, 'the technical cause stays on the detail');
    }

    public function testACheckTonesAPillRatherThanAnUnknownVerdict(): void
    {
        $state = Snapshots::state(['redis' => [new InstanceState('ghost', null, 'Unknown Redis DSN "ghost".', null)]]);
        $health = (new StackChecks([], false, $this->clock))->health($state);

        $pill = $this->glance(new FakeStackReader($state))->glance()->pills[0];

        self::assertSame('Unknown', $health->verdict(Component::Redis, 'ghost')->label());
        self::assertSame('warn', $pill->tone);

        $failed = Snapshots::state(['mysql' => [new InstanceState('main', 'shop', null, new ComponentSnapshot(Component::Mysql, [
            'mysql' => new CollectorResult('mysql', [], ResultState::Failed, 'SQLSTATE[HY000] [2002]: Connection refused', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]), new Server('db1:3306', 'db1:3306'))]]);
        $ignored = $this->glance(new FakeStackReader($failed), ['mysql.failed'])->glance()->pills[0];

        self::assertSame(['unknown', false, 'MySQL could not be read'], [$ignored->tone, $ignored->reading, $ignored->hint], 'without a check, the verdict and why');
    }

    public function testAComponentNeverReadSaysReadingInGrey(): void
    {
        $state = Snapshots::stack(Snapshots::of(Component::Php, [], ['php' => ResultState::Pending]));

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertSame(['unknown', true, null], [$glance->pills[0]->tone, $glance->pills[0]->reading, $glance->pills[0]->version]);
        self::assertTrue($glance->reading);
    }

    public function testAGlanceAsksForItsRestExactlyWhenAValueIsStillRead(): void
    {
        $read = Snapshots::stack(Snapshots::of(Component::Php, ['php' => Snapshots::php()]), Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]));

        self::assertFalse($this->glance(new FakeStackReader($read))->glance()->reading);
        self::assertTrue($this->glance(new FakeStackReader(self::troubled()))->glance()->reading, 'an outdated value is read again');
        self::assertTrue($this->glance(new FakeStackReader(self::reading()))->glance()->reading);
    }

    public function testAnEngineFailureGivesANoticeAndTheWebServerAlone(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], [], 'Cannot reach redis://cache:6379: Connection refused');

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertEquals(new StackGlance(notice: new Notice('bad', 'The stack could not be read', 'Cannot reach redis://cache:6379: Connection refused'), node: 'web-1'), $glance);
    }

    public function testACacheOutOfOrderKeepsThePillsReadInProcessWithoutSayingReading(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, Snapshots::stack(
            Snapshots::of(Component::Php, ['php' => Snapshots::php()], ['eol.php' => ResultState::Pending]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]),
        )->components, []);

        $glance = $this->glance(new FakeStackReader($state))->glance();

        self::assertEquals(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown. Check the cache.app pool of the application.'), $glance->notice);
        self::assertSame(['php', 'symfony'], array_map(static fn(ComponentPill $pill): string => $pill->id, $glance->pills));
        self::assertSame([false, false], array_map(static fn(ComponentPill $pill): bool => $pill->reading, $glance->pills));
        self::assertFalse($glance->reading);
        self::assertSame('web-1', $glance->node);
    }

    public function testNoComponentGivesNeitherCardNorPillNorNoticeButWhatWasNotDetected(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], ['php' => 'turned off']);

        self::assertEquals(new StackGlance(node: 'web-1', absent: [new AbsentComponent('php', 'PHP', 'turned off')]), $this->glance(new FakeStackReader($state))->glance());
    }

    public function testItNamesTheComponentsNotDetected(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, Snapshots::stack(Snapshots::of(Component::Php, ['php' => Snapshots::php()]))->components, [
            'postgresql' => 'No PostgreSQL Doctrine connection found.',
            'frankenphp' => 'FrankenPHP is not serving this page.',
            'apache' => 'Apache is not serving this page.',
            'nginx' => 'Nginx is not serving this page.',
        ]);

        self::assertEquals(
            [new AbsentComponent('postgresql', 'PostgreSQL', 'No PostgreSQL Doctrine connection found.'), new AbsentComponent('web-server', 'Web server', 'FrankenPHP, Apache and Nginx were not found serving this page.')],
            $this->glance(new FakeStackReader($state))->glance()->absent,
        );
    }

    public function testBuildingItBuildsNoReader(): void
    {
        $reader = new FakeStackReader(self::troubled());

        $glance = $this->glance($reader);

        self::assertSame([], $this->asked);
        self::assertSame([], $reader->calls);

        $glance->glance();

        self::assertSame([StackReaderInterface::class, StackChecks::class], array_values(array_unique($this->asked)));
    }

    public function testAPageReadsAsAPageAndItsRefreshAsAFragmentNeverTheQueues(): void
    {
        $reader = new FakeStackReader(self::troubled());
        $glance = $this->glance($reader);

        $glance->glance();
        $glance->glance(true);

        self::assertSame(['overview Page', 'overview Fragment'], $reader->calls);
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

    /**
     * @param list<string> $ignored
     */
    private function glance(StackReaderInterface $reader, array $ignored = []): OverviewGlance
    {
        $services = [
            StackReaderInterface::class => static fn(): StackReaderInterface => $reader,
            StackChecks::class => fn(): StackChecks => new StackChecks($ignored, false, $this->clock),
        ];

        return new OverviewGlance(new ServiceLocator(array_map(fn(\Closure $factory): \Closure => function () use ($factory): object {
            $service = $factory();
            $this->asked[] = $service instanceof StackReaderInterface ? StackReaderInterface::class : $service::class;

            return $service;
        }, $services)), new CardBuilder($this->clock), $this->clock);
    }
}
