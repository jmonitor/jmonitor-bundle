<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNav;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\StackReaderInterface;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Screen\CardBuilder;
use Jmonitor\JmonitorBundle\Stack\Screen\ComponentScreen;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ApacheDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\FrankenPhpDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\MysqlDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\NginxDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\PhpDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\PostgresqlDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\RedisDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ServerDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\SymfonyDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\StackScreenParts;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\DatabasePayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\FakeStackReader;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\RedisPayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class ComponentScreenTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('@' . Snapshots::NOW);
    }

    public function testEachComponentIsAScreen(): void
    {
        $reader = new FakeStackReader(self::stack());
        $screens = [
            $this->screen($reader, Component::System),
            $this->screen($reader, Component::Php),
            $this->screen($reader, Component::Symfony),
        ];

        self::assertSame(['system', 'php', 'symfony'], array_map(static fn(ComponentScreen $screen): string => $screen->id(), $screens));
        self::assertSame(['Server', 'PHP', 'Symfony'], array_map(static fn(ComponentScreen $screen): string => $screen->label(), $screens));
        self::assertSame([
            'The server answering this page, read live',
            'The PHP runtime of this web server, read live',
            'The Symfony application, read live',
        ], array_map(static fn(ComponentScreen $screen): string => $screen->heading(), $screens));

        foreach ($screens as $screen) {
            self::assertTrue($screen->isAvailable());
            self::assertSame(['refresh' => 'Read again now'], $screen->actions());
        }
        self::assertSame([], $reader->calls);
    }

    public function testTheDetailShowsItsHeadItsChecksThenItsCards(): void
    {
        $php = Snapshots::php();
        $php['display_errors'] = '1';
        $state = self::stack(Snapshots::of(Component::Php, ['php' => $php]));

        $blocks = $this->screen(new FakeStackReader($state), Component::Php)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW], self::types($blocks));
        self::assertEquals(new ComponentHead('php', 'PHP', 'warn', notes: ['read just now'], readAt: Snapshots::NOW, node: 'web-1'), $blocks[0]->content, 'the version is in its card, the age of its read in its head');
        self::assertSame(
            [['php.display_errors', 'Warning', 'warn'], ['php.fpm_max_children', 'Info', 'info']],
            array_map(static fn(ComponentCheck $check): array => [$check->id, $check->word, $check->tone], self::checks($blocks)),
        );
        self::assertInstanceOf(DetailRow::class, $blocks[2]->content);
        self::assertSame(['version', 'mode'], array_map(static fn(DetailCard $card): string => $card->key, $blocks[2]->content->items));
        self::assertSame(['config', 'opcache', 'apcu', 'fpm', 'inventory'], array_map(static fn(Block $block): string => $block->content->items[0]->key, array_slice($blocks, 3)));
        self::assertSame([false, false, false, false, false, false, false, false], array_map(static fn(Block $block): bool => $block->reading, $blocks));
    }

    public function testTheNoticesOfADetailComeBeforeItsCardsAndATableStandsUnderTheCardItDetails(): void
    {
        $activity = DatabasePayloads::postgresqlActivity();
        $activity['connections']['unknown'] = 4;
        $activity['hidden_sessions'] = 4;
        $snapshot = Snapshots::of(Component::Postgresql, [
            'postgresql' => $activity,
            'postgresql.settings' => DatabasePayloads::postgresqlSettings(),
            'postgresql.database' => DatabasePayloads::postgresqlDatabase(),
            'postgresql.slow_queries' => DatabasePayloads::postgresqlSlowQueries(),
        ]);
        $state = Snapshots::state(['postgresql' => [new InstanceState('main', 'shop', null, $snapshot, new Server('db1:5432', 'db1:5432'))]]);

        $blocks = $this->screen(new FakeStackReader($state), Component::Postgresql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::NOTICE, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::TABLE, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::TABLE], self::types($blocks));
        self::assertInstanceOf(Notice::class, $blocks[2]->content);
        self::assertSame('This role cannot read the sessions of other roles', $blocks[2]->content->title);
        self::assertSame(['version', 'information', 'config', 'database', 'connections', 'transactions', 'cache', 'tables'], self::cardKeys($blocks), 'every row after the checks and the notices');
        self::assertSame(['Blocked sessions', 'Slowest queries'], array_map(static fn(Block $block): string => $block->content instanceof Table ? $block->content->title : '', [$blocks[5], $blocks[8]]));
        self::assertSame('connections', self::cardKeys([$blocks[4]])[0], 'the blocked sessions under the connections');

        $waiting = Snapshots::of(Component::Postgresql, [
            'postgresql' => $activity,
            'postgresql.settings' => DatabasePayloads::postgresqlSettings(),
            'postgresql.slow_queries' => DatabasePayloads::postgresqlSlowQueries(),
        ], ['postgresql.database' => ResultState::Pending]);
        $state = Snapshots::state(['postgresql' => [new InstanceState('main', 'shop', null, $waiting)]]);

        self::assertSame(
            [Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::NOTICE, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::TABLE, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::FIGURE_BOXES, Block::TABLE],
            self::types($this->screen(new FakeStackReader($state), Component::Postgresql)->blocks(new ScreenRequest(Snapshots::NOW))),
            'what is still being read is told after the last row of cards',
        );
    }

    public function testAComponentWithoutACheckSaysThatNoneIsRaised(): void
    {
        $blocks = $this->screen(new FakeStackReader(self::stack(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]))), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW], self::types($blocks));
        self::assertEquals(new ComponentHead('symfony', 'Symfony', 'ok', notes: ['read just now'], readAt: Snapshots::NOW, node: 'web-1'), $blocks[0]->content);
        self::assertSame([], $blocks[1]->content);
        self::assertFalse($blocks[1]->reading);
    }

    public function testNoCheckIsNotSaidToBeNoProblemWhileAValueIsStillRead(): void
    {
        $waiting = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]);

        $blocks = $this->screen(new FakeStackReader(self::stack($waiting)), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame(Block::COMPONENT_CHECKS, $blocks[1]->type);
        self::assertSame([], $blocks[1]->content);
        self::assertTrue($blocks[1]->reading, 'a check may still come with the value');

        $never = Snapshots::of(Component::Symfony, [], ['symfony' => ResultState::Pending]);

        self::assertNotContains(Block::COMPONENT_CHECKS, self::types($this->screen(new FakeStackReader(self::stack($never)), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW))), 'nothing was read yet');
    }

    public function testTheChecksComeInTheOrderOfTheHealthWithTheirCauseAndTheirAge(): void
    {
        $system = Snapshots::system();
        $system['disk']['free'] = 3_000_000_000;
        $system['ram']['available'] = 1_000_000_000;
        $snapshot = new ComponentSnapshot(Component::System, [
            'system' => new CollectorResult('system', $system, ResultState::Stale, 'open_basedir forbids /proc', Snapshots::NOW - 185, expiresAt: Snapshots::NOW + 60),
        ]);

        $blocks = $this->screen(new FakeStackReader(self::stack($snapshot)), Component::System)->blocks(new ScreenRequest(Snapshots::NOW));
        $checks = self::checks($blocks);

        self::assertSame(
            [['system.disk', 'Critical', 'bad'], ['system.failed', 'Warning', 'warn'], ['system.memory', 'Warning', 'warn']],
            array_map(static fn(ComponentCheck $check): array => [$check->id, $check->word, $check->tone], $checks),
        );
        self::assertSame(
            ['Server could not be read again', 'open_basedir forbids /proc', 'What is shown is the last value read, and the checks judge it until it can be read again. Fix the cause given, then refresh.'],
            [$checks[1]->title, $checks[1]->cause, $checks[1]->explanation],
            'the title of a failure goes without its cause, which has a line of its own',
        );
        self::assertSame("read 3\u{00A0}min ago", $checks[1]->age);
        self::assertSame(["read 3\u{00A0}min ago", "read 3\u{00A0}min ago"], [$checks[0]->age, $checks[2]->age], 'a check that judges an older value says how old');
        self::assertNull($checks[0]->cause);
        self::assertNotSame('', $checks[0]->explanation);

        $fresh = $this->screen(new FakeStackReader(self::stack(Snapshots::of(Component::System, ['system' => $system]))), Component::System)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([null, null], array_map(static fn(ComponentCheck $check): ?string => $check->age, self::checks($fresh)));
    }

    public function testTheDetailOfTheServerJudgesItsMemoryOverTheLastMinutes(): void
    {
        $reader = new FixedReader();
        $reader->averages = [Metric::SYSTEM_MEMORY => array_fill(0, 60, 88.0)];

        $blocks = $this->screen(new FakeStackReader(self::stack(Snapshots::of(Component::System, ['system' => Snapshots::system()]))), Component::System)
            ->blocks(new ScreenRequest(Snapshots::NOW, period: Period::SixHours, reader: $reader));

        self::assertSame(["Memory is 88\u{00A0}% used over the last 10 minutes"], array_map(static fn(ComponentCheck $check): string => $check->title, self::checks($blocks)));
        self::assertContains([Period::OneHour, Snapshots::NOW, [Metric::SYSTEM_MEMORY], 'web-1', 0], $reader->averageRequests);

        $reader->averageRequests = [];
        $this->screen(new FakeStackReader(self::stack(Snapshots::of(Component::Php, ['php' => Snapshots::php()]))), Component::Php)->blocks(new ScreenRequest(Snapshots::NOW, reader: $reader));

        self::assertSame([], $reader->averageRequests, 'another component does not read it');
    }

    public function testTheHeadOfACardedDetailSaysTheAgeOfAnOlderMainValueAndItsNextTry(): void
    {
        $head = function (Component $component, InstanceState $instance): ComponentHead {
            $blocks = $this->screen(new FakeStackReader(Snapshots::state([$component->value => [$instance]])), $component)->blocks(new ScreenRequest(Snapshots::NOW));

            return self::head($blocks);
        };
        $mysql = static fn(array $results): ComponentSnapshot => new ComponentSnapshot(Component::Mysql, [
            'mysql.variables' => new CollectorResult('mysql.variables', DatabasePayloads::mysqlVariables(), ResultState::Fresh, collectedAt: Snapshots::NOW, expiresAt: Snapshots::NOW + 60),
            ...$results,
        ]);
        $read = $mysql(['mysql' => new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Fresh, collectedAt: Snapshots::NOW - 4, expiresAt: Snapshots::NOW + 60)]);
        $older = $mysql(['mysql' => new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, collectedAt: Snapshots::NOW - 125, expiresAt: Snapshots::NOW - 65)]);
        $unreachable = $mysql(['mysql' => new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, 'Connection refused', Snapshots::NOW - 125, expiresAt: Snapshots::NOW + 60, failure: FailureKind::Unreachable)]);
        $undated = $mysql(['mysql' => new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale)]);
        $later = $mysql(['mysql' => new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, 'Connection refused', Snapshots::NOW - 125, expiresAt: Snapshots::NOW + 480, failure: FailureKind::Unreachable)]);
        $unscheduled = $mysql(['mysql' => new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, 'Connection refused', Snapshots::NOW - 125)]);
        $server = new Server('db.internal:3306', 'db.internal:3306');

        self::assertEquals(
            new ComponentHead('mysql.main', 'MySQL · main', 'ok', notes: ['read just now'], readAt: Snapshots::NOW - 4),
            $head(Component::Mysql, new InstanceState('main', 'shop', null, $read, $server, 2)),
            'neither the count of its connections nor a word for a healthy verdict; its version and its address are in its cards',
        );
        self::assertSame(["read 2\u{00A0}min ago"], $head(Component::Mysql, new InstanceState('main', 'shop', null, $older, $server))->notes);
        self::assertSame(["read 2\u{00A0}min ago", "next try in 1\u{00A0}min"], $head(Component::Mysql, new InstanceState('main', 'shop', null, $unreachable, $server))->notes, 'a renewal that failed says when it is tried again: its check says why');
        self::assertSame(["read 2\u{00A0}min ago", "next try in 8\u{00A0}min"], $head(Component::Mysql, new InstanceState('main', 'shop', null, $later))->notes);
        self::assertSame(["read 2\u{00A0}min ago"], $head(Component::Mysql, new InstanceState('main', 'shop', null, $unscheduled))->notes, 'nothing to say of a try that has no date');
        self::assertSame(['bad', Snapshots::NOW - 125], [$head(Component::Mysql, new InstanceState('main', 'shop', null, $unreachable, $server))->verdict, $head(Component::Mysql, new InstanceState('main', 'shop', null, $unreachable, $server))->readAt]);
        self::assertSame(['read earlier'], $head(Component::Mysql, new InstanceState('main', 'shop', null, $undated))->notes);
        self::assertSame(['read just now'], $head(Component::Mysql, new InstanceState('main', 'shop', null, $read))->notes, 'a fresh value says its age too');

        $redis = Snapshots::of(Component::Redis, ['redis' => RedisPayloads::kept()]);
        $cache = $head(Component::Redis, new InstanceState('cache:6379', null, null, $redis, new Server('cache:6379', 'cache:6379')));

        self::assertSame(['redis.cache:6379', 'Redis · cache:6379', ['read just now']], [$cache->id, $cache->name, $cache->notes], 'its name is its address');

        $container = Snapshots::system();
        $container['cgroup'] = ['memory_limit' => 2_147_483_648, 'cpu_quota' => 1.5];
        $host = $head(Component::System, new InstanceState(null, null, null, Snapshots::of(Component::System, ['system' => $container])));

        self::assertSame(['system', 'Server', null, ['read just now']], [$host->id, $host->name, $host->version, $host->notes], 'the OS is in the card of the system, and where the load is measured is read on hover of the load');
    }

    public function testTheDetailOnlyReadsItsComponent(): void
    {
        $reader = new FakeStackReader(self::stack(Snapshots::of(Component::Php, ['php' => Snapshots::php()])));
        $screen = $this->screen($reader, Component::Php);

        $screen->blocks(new ScreenRequest(Snapshots::NOW));
        $screen->blocks(new ScreenRequest(Snapshots::NOW, true));

        self::assertSame(['component php Page', 'component php Fragment'], $reader->calls);
    }

    public function testAComponentThatIsNotPartOfTheStackSaysSo(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], ['symfony' => 'No kernel was found']);

        $blocks = $this->screen(new FakeStackReader($state), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::NOTICE], self::types($blocks));
        self::assertEquals(new ComponentHead('symfony', 'Symfony', 'unknown', node: 'web-1'), $blocks[0]->content, 'the head only names the component');
        self::assertEquals(new Notice('info', 'Symfony is not part of this stack', 'No kernel was found'), $blocks[1]->content);

        $off = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], []);
        $blocks = $this->screen(new FakeStackReader($off), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertEquals(new Notice('info', 'Symfony is not part of this stack', 'It is turned off, or was not found on this server.'), $blocks[1]->content);
        self::assertCount(2, $blocks);
    }

    public function testAnEngineFailureIsToldAndNothingElse(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], [], 'Cannot reach redis://cache:6379: Connection refused');

        $blocks = $this->screen(new FakeStackReader($state), Component::Php)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::NOTICE], self::types($blocks));
        self::assertEquals(new ComponentHead('php', 'PHP', 'unknown', node: 'web-1'), $blocks[0]->content);
        self::assertEquals(new Notice('bad', 'The stack could not be read', 'Cannot reach redis://cache:6379: Connection refused'), $blocks[1]->content);
    }

    public function testACacheOutOfOrderIsToldAndNothingKeepsReading(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]);
        $state = new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, Snapshots::stack($snapshot)->components, []);

        $blocks = $this->screen(new FakeStackReader($state), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::NOTICE, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW], self::types($blocks), 'the head titles the page, the notice follows it, and nothing says that no problem is detected');
        self::assertEquals(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown. Check the cache.app pool of the application.'), $blocks[1]->content);
        self::assertNotContains(true, array_map(static fn(Block $block): bool => $block->reading, $blocks));
        self::assertFalse(self::head($blocks)->reading);
        self::assertSame(['version', 'environment', 'deploy', 'recommendations', 'bundles'], self::cardKeys($blocks), 'no box stays in reading');
        self::assertSame([], self::boxes($blocks));

        $never = new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, Snapshots::stack(Snapshots::of(Component::Symfony, [], ['symfony' => ResultState::Pending, 'symfony.flex' => ResultState::Pending]))->components, []);
        $blocks = $this->screen(new FakeStackReader($never), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::NOTICE], self::types($blocks));
        self::assertEquals(new ComponentHead('symfony', 'Symfony', 'unknown', node: 'web-1'), $blocks[0]->content);
        self::assertNotContains(true, array_map(static fn(Block $block): bool => $block->reading, $blocks));
    }

    public function testWhatIsStillReadingIsSaidOnceByTheLastBoxOfTheRow(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]);

        $blocks = $this->screen(new FakeStackReader(self::stack($snapshot)), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::FIGURE_BOXES], self::types($blocks));
        self::assertSame([true, true, false, false, false, true], array_map(static fn(Block $block): bool => $block->reading, $blocks));
        self::assertFalse(self::head($blocks)->reading, 'the component itself was read');
        self::assertSame(['More figures'], array_map(static fn(FigureBox $box): string => $box->title, self::boxes($blocks)));

        $mysql = Snapshots::of(
            Component::Mysql,
            ['mysql' => DatabasePayloads::mysqlStatus()],
            ['mysql.variables' => ResultState::Pending, 'mysql.sizes' => ResultState::Busy, 'mysql.slow_queries' => ResultState::Pending],
        );
        $state = Snapshots::state(['mysql' => [new InstanceState('main', 'shop', null, $mysql)]]);
        $blocks = $this->screen(new FakeStackReader($state), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame(['connections', 'queries', 'innodb'], self::cardKeys($blocks));
        self::assertSame(
            ['More figures'],
            array_map(static fn(FigureBox $box): string => $box->title, self::boxes($blocks)),
            'three collectors are awaited: one box says so',
        );
    }

    public function testAComponentNeverReadSaysReadingInItsHeadAndShowsNoBox(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, [], ['symfony' => ResultState::Pending, 'symfony.flex' => ResultState::Pending]);

        $blocks = $this->screen(new FakeStackReader(self::stack($snapshot)), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD], self::types($blocks));
        self::assertEquals(new ComponentHead('symfony', 'Symfony', 'unknown', reading: true, node: 'web-1'), $blocks[0]->content);
        self::assertTrue($blocks[0]->reading, 'the page asks for its rest');

        $unread = Snapshots::state(['mysql' => [new InstanceState('main', 'shop', null, null, new Server('db1:3306', 'db1:3306'))]]);
        $blocks = $this->screen(new FakeStackReader($unread), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD], self::types($blocks));
        self::assertEquals(new ComponentHead('mysql.main', 'MySQL · main', 'unknown', reading: true, address: 'db1:3306'), $blocks[0]->content);
        self::assertTrue($blocks[0]->reading);
    }

    public function testAHeadThatSaysReadingAlwaysAsksForTheRestOfThePage(): void
    {
        $state = self::stack(Snapshots::of(Component::Symfony, ['symfony.flex' => ['up_to_date' => true, 'outdated_recipes' => []]]));

        self::assertFalse(StackScreenParts::followUp($state), 'nothing of the snapshot is being read');

        $blocks = $this->screen(new FakeStackReader($state), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD], self::types($blocks));
        self::assertTrue(self::head($blocks)->reading);
        self::assertTrue($blocks[0]->reading);

        $read = self::stack(Snapshots::of(Component::Php, ['php' => Snapshots::php()]));
        $blocks = $this->screen(new FakeStackReader($read), Component::Php)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([false, false], [self::head($blocks)->reading, $blocks[0]->reading]);
    }

    public function testWhileTheHeadSaysReadingNeitherABoxNorATableIsRenderedEvenForWhatWasRead(): void
    {
        $partly = Snapshots::of(
            Component::Mysql,
            ['mysql.variables' => DatabasePayloads::mysqlVariables(), 'mysql.sizes' => DatabasePayloads::mysqlSizes(), 'mysql.slow_queries' => DatabasePayloads::mysqlSlowQueries()],
            ['mysql' => ResultState::Pending],
        );
        $state = Snapshots::state(['mysql' => [new InstanceState('main', 'shop', null, $partly)]]);
        $detail = (new MysqlDetail(new StackChecks([], false, $this->clock)))->sections(new InstanceState('main', 'shop', null, $partly), [], Snapshots::NOW);

        self::assertGreaterThan(0, \count(array_filter($detail, static fn(FigureBox|Notice|Table|DetailRow $section): bool => $section instanceof Table)), 'the detail has a table and cards to give');
        self::assertGreaterThan(0, \count(array_filter($detail, static fn(FigureBox|Notice|Table|DetailRow $section): bool => $section instanceof DetailRow)));

        $blocks = $this->screen(new FakeStackReader($state), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD], self::types($blocks));
        self::assertTrue(self::head($blocks)->reading);

        $noticed = Snapshots::of(Component::Postgresql, ['postgresql.slow_queries' => ['queries' => [], 'hidden' => 3]], ['postgresql' => ResultState::Pending]);
        $blocks = $this->screen(new FakeStackReader(Snapshots::state(['postgresql' => [new InstanceState('main', 'shop', null, $noticed)]])), Component::Postgresql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::NOTICE], self::types($blocks), 'a notice of the detail still says what a role cannot see');
    }

    public function testATableOfOlderValuesSaysItsAgeBesideItsTitleLikeABox(): void
    {
        $fresh = static fn(string $name, array $data): CollectorResult => new CollectorResult($name, $data, ResultState::Fresh, collectedAt: Snapshots::NOW, expiresAt: Snapshots::NOW + 60);
        $snapshot = new ComponentSnapshot(Component::Mysql, [
            'mysql' => $fresh('mysql', DatabasePayloads::mysqlStatus()),
            'mysql.variables' => $fresh('mysql.variables', DatabasePayloads::mysqlVariables()),
            'mysql.sizes' => $fresh('mysql.sizes', DatabasePayloads::mysqlSizes()),
            'mysql.slow_queries' => new CollectorResult('mysql.slow_queries', DatabasePayloads::mysqlSlowQueries(), ResultState::Stale, 'Access denied.', Snapshots::NOW - 125, expiresAt: Snapshots::NOW + 480),
        ]);

        $blocks = $this->screen(new FakeStackReader(Snapshots::state(['mysql' => [new InstanceState('main', 'shop', null, $snapshot)]])), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));
        $table = $blocks[\count($blocks) - 1]->content;

        self::assertInstanceOf(Table::class, $table);
        self::assertSame('Slowest queries', $table->title);
        self::assertNotNull($table->age);
        self::assertSame(["read 2\u{00A0}min ago", 'warn', "Could not be read again: Access denied. (next try in 8\u{00A0}min)"], [$table->age->text, $table->age->tone, $table->age->reason]);
        self::assertSame(['read just now'], self::head($blocks)->notes, 'the main value is fresh');
        self::assertSame([null, null, null, null, null, null, null], array_map(static fn(DetailCard $card): ?string => $card->age?->text, self::cards($blocks)));
    }

    public function testAServerThatCannotBeReachedShowsItsHeadAndTheCardOfItsCheck(): void
    {
        $refused = 'An exception occurred in the driver: SQLSTATE[HY000] [2002] Connection refused';
        $failed = static fn(string $name, FailureKind $kind): CollectorResult => new CollectorResult($name, [], ResultState::Failed, $refused, expiresAt: Snapshots::NOW + 30, failure: $kind);
        $never = new ComponentSnapshot(Component::Mysql, array_combine(
            ['mysql', 'mysql.variables', 'mysql.sizes', 'mysql.slow_queries'],
            array_map(static fn(string $name): CollectorResult => $failed($name, FailureKind::Unreachable), ['mysql', 'mysql.variables', 'mysql.sizes', 'mysql.slow_queries']),
        ));
        $server = new Server('db.internal:3306', 'db.internal:3306');

        $blocks = $this->screen(new FakeStackReader(Snapshots::state(['mysql' => [new InstanceState('main', 'shop', null, $never, $server)]])), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS], self::types($blocks), 'nothing else');
        self::assertEquals(new ComponentHead('mysql.main', 'MySQL · main', 'bad', address: 'db.internal:3306'), $blocks[0]->content);
        self::assertSame(
            [['mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', $refused]],
            array_map(static fn(ComponentCheck $check): array => [$check->id, $check->word, $check->tone, $check->title, $check->cause], self::checks($blocks)),
            'the failures of its other collectors are those of its server: one card',
        );

        $after = new ComponentSnapshot(Component::Mysql, [
            'mysql' => new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, $refused, Snapshots::NOW - 125, expiresAt: Snapshots::NOW + 30, failure: FailureKind::Unreachable),
            'mysql.variables' => new CollectorResult('mysql.variables', DatabasePayloads::mysqlVariables(), ResultState::Stale, $refused, Snapshots::NOW - 125, expiresAt: Snapshots::NOW + 30, failure: FailureKind::Unreachable),
            'mysql.sizes' => $failed('mysql.sizes', FailureKind::Unreachable),
            'mysql.slow_queries' => $failed('mysql.slow_queries', FailureKind::Unreachable),
        ]);

        $blocks = $this->screen(new FakeStackReader(Snapshots::state(['mysql' => [new InstanceState('main', 'shop', null, $after, $server)]])), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW], self::types($blocks));
        self::assertEquals(
            new ComponentHead('mysql.main', 'MySQL · main', 'bad', notes: ["read 2\u{00A0}min ago", "next try in 30\u{00A0}s"], readAt: Snapshots::NOW - 125),
            $blocks[0]->content,
        );
        self::assertSame(
            [['mysql.failed', 'MySQL cannot be reached', $refused, "read 2\u{00A0}min ago"]],
            array_map(static fn(ComponentCheck $check): array => [$check->id, $check->title, $check->cause, $check->age], self::checks($blocks)),
        );
        self::assertSame(['version', 'information', 'config', 'connections', 'queries', 'innodb'], self::cardKeys($blocks), 'the last values read');
        self::assertSame([null, null, null, null, null, null], array_map(static fn(DetailCard $card): ?string => $card->age?->text, self::cards($blocks)), 'the head says their age once');
    }

    public function testALocalComponentThatFailsOrAnInstanceInErrorShowsItsHeadAndTheCardOfItsCheck(): void
    {
        $failed = Snapshots::of(Component::Php, [], ['php' => ResultState::Failed]);

        $blocks = $this->screen(new FakeStackReader(self::stack($failed)), Component::Php)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS], self::types($blocks));
        self::assertEquals(new ComponentHead('php', 'PHP', 'warn', node: 'web-1'), $blocks[0]->content, 'in the tone of its check');
        self::assertSame(
            [['php.failed', 'Warning', 'PHP could not be read', Snapshots::FAILURE]],
            array_map(static fn(ComponentCheck $check): array => [$check->id, $check->word, $check->title, $check->cause], self::checks($blocks)),
        );

        $broken = Snapshots::state(['mysql' => [new InstanceState('broken', null, 'Unknown Doctrine connection "broken".', null)]]);
        $blocks = $this->screen(new FakeStackReader($broken), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS], self::types($blocks));
        self::assertEquals(new ComponentHead('mysql.broken', 'MySQL · broken', 'warn'), $blocks[0]->content);
        self::assertSame(
            [['mysql.failed', 'Warning', 'MySQL is not available', 'Unknown Doctrine connection "broken".']],
            array_map(static fn(ComponentCheck $check): array => [$check->id, $check->word, $check->title, $check->cause], self::checks($blocks)),
        );
    }

    public function testAFailureWhoseCheckIsIgnoredIsStillToldByANotice(): void
    {
        $failed = Snapshots::of(Component::Php, [], ['php' => ResultState::Failed]);

        $blocks = $this->screen(new FakeStackReader(self::stack($failed)), Component::Php, ['php.failed'])->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::NOTICE], self::types($blocks), 'the page never stays silent');
        self::assertEquals(new Notice('warn', 'PHP could not be read', Snapshots::FAILURE), $blocks[1]->content);

        $broken = Snapshots::state(['mysql' => [new InstanceState('broken', null, 'Unknown Doctrine connection "broken".', null)]]);
        $blocks = $this->screen(new FakeStackReader($broken), Component::Mysql, ['mysql.failed'])->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertEquals(new Notice('warn', 'MySQL could not be read', 'Unknown Doctrine connection "broken".'), $blocks[1]->content);

        $twice = new ComponentSnapshot(Component::Nginx, [
            'nginx' => new CollectorResult('nginx', [], ResultState::Failed, Snapshots::FAILURE, expiresAt: Snapshots::NOW + 60),
            'nginx.config' => new CollectorResult('nginx.config', [], ResultState::Failed, 'sh: nginx: not found', expiresAt: Snapshots::NOW + 60),
        ]);
        $blocks = $this->screen(new FakeStackReader(self::stack($twice)), Component::Nginx, ['nginx.failed'])->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::NOTICE], self::types($blocks));
        self::assertSame([['nginx.config.failed', 'sh: nginx: not found']], array_map(static fn(ComponentCheck $check): array => [$check->id, $check->cause], $blocks[1]->content));
        self::assertEquals(new Notice('warn', 'Nginx could not be read', Snapshots::FAILURE), $blocks[2]->content, 'the cause of another check does not stand for the one of the failure');

        $quiet = self::stack(Snapshots::of(Component::Php, ['php' => Snapshots::php()]));

        self::assertNotContains(Block::NOTICE, self::types($this->screen(new FakeStackReader($quiet), Component::Php, ['php.failed'])->blocks(new ScreenRequest(Snapshots::NOW))));
    }

    public function testASecondaryReadingThatFailsLeavesItsCardsOutAndItsCauseToAnInfoCheck(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus()], ['nginx.config' => ResultState::Failed]);

        $blocks = $this->screen(new FakeStackReader(self::stack($snapshot)), Component::Nginx)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::DETAIL_ROW], self::types($blocks), 'no notice');
        self::assertSame(
            [['nginx.config.failed', 'Info', 'info', 'The Nginx settings could not be read', Snapshots::FAILURE]],
            array_map(static fn(ComponentCheck $check): array => [$check->id, $check->word, $check->tone, $check->title, $check->cause], self::checks($blocks)),
        );
        self::assertSame(['connections'], self::cardKeys($blocks));

        $ignored = $this->screen(new FakeStackReader(self::stack($snapshot)), Component::Nginx, ['nginx.config.failed'])->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::DETAIL_ROW], self::types($ignored), 'an ignored check leaves no trace');
        self::assertSame([], self::checks($ignored));
    }

    public function testOlderValuesOfASecondaryReadingSayTheirAgeInTheHeadOfTheirCard(): void
    {
        $flex = ['up_to_date' => false, 'outdated_recipes' => ['symfony/flex']];
        $failed = new ComponentSnapshot(Component::Symfony, [
            'symfony' => new CollectorResult('symfony', Snapshots::symfony(), ResultState::Fresh, collectedAt: Snapshots::NOW, expiresAt: Snapshots::NOW + 60),
            'symfony.flex' => new CollectorResult('symfony.flex', $flex, ResultState::Stale, 'composer could not run', Snapshots::NOW - 720, expiresAt: Snapshots::NOW + 30),
        ]);

        $blocks = $this->screen(new FakeStackReader(self::stack($failed)), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));
        $age = ["read 12\u{00A0}min ago", 'warn', "Could not be read again: composer could not run (next try in 30\u{00A0}s)"];

        self::assertNotContains(Block::NOTICE, self::types($blocks));
        self::assertSame(['read just now'], self::head($blocks)->notes, 'the main value is fresh');
        self::assertSame(
            ['version' => null, 'environment' => null, 'deploy' => null, 'recommendations' => null, 'bundles' => null, 'flex' => $age],
            array_column(array_map(static fn(DetailCard $card): array => [$card->key, $card->age === null ? null : [$card->age->text, $card->age->tone, $card->age->reason]], self::cards($blocks)), 1, 0),
        );
    }

    public function testAnOutdatedValueIsReadAgainUnlessItsRenewalFailed(): void
    {
        $flex = ['up_to_date' => true, 'outdated_recipes' => []];
        $outdated = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => $flex], ['symfony.flex' => ResultState::Stale]);

        $blocks = $this->screen(new FakeStackReader(self::stack($outdated)), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame(Block::COMPONENT_HEAD, $blocks[0]->type);
        self::assertSame([0, 1], array_keys(array_filter(array_map(static fn(Block $block): bool => $block->reading, $blocks))), 'the head, and the checks that wait for the value');
        self::assertFalse(self::head($blocks)->reading, 'the page asks for its rest without the head saying that it is being read');

        $failed = new ComponentSnapshot(Component::Symfony, [
            ...$outdated->results,
            'symfony.flex' => new CollectorResult('symfony.flex', $flex, ResultState::Stale, 'composer could not run', Snapshots::NOW - Snapshots::STALE_AGE, expiresAt: Snapshots::NOW + 60),
        ]);

        $blocks = $this->screen(new FakeStackReader(self::stack($failed)), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertNotContains(true, array_map(static fn(Block $block): bool => $block->reading, $blocks));

        $outOfOrder = new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, Snapshots::stack($outdated)->components, []);

        $blocks = $this->screen(new FakeStackReader($outOfOrder), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertNotContains(true, array_map(static fn(Block $block): bool => $block->reading, $blocks));

        $fresh = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => $flex]);

        $blocks = $this->screen(new FakeStackReader(self::stack($fresh)), Component::Symfony)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertNotContains(true, array_map(static fn(Block $block): bool => $block->reading, $blocks));
    }

    public function testRefreshOnlyForgetsItsComponent(): void
    {
        $reader = new FakeStackReader(self::stack());

        $this->screen($reader, Component::Symfony)->run('refresh');

        self::assertSame(['refresh symfony'], $reader->calls);
    }

    public function testTheConnectionAskedForIsShown(): void
    {
        $reader = new FakeStackReader(self::databases(['main' => 'db1:3306', 'reports' => 'db1:3306'], 'reports'));

        $blocks = $this->screen($reader, Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW, instance: 'reports'));

        self::assertSame(['reports'], $reader->instances);
        self::assertSame([Block::COMPONENT_HEAD, Block::INSTANCES, Block::COMPONENT_CHECKS, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::FIGURE_BOXES], self::types($blocks), 'the head titles the page, the selector follows it');
        self::assertSame(['mysql.reports', null, ['read just now']], [self::head($blocks)->id, self::head($blocks)->address, self::head($blocks)->notes], 'the address is in a card');
    }

    public function testTheHeadKeepsTheAddressWhileTheCardOfTheVersionIsMissing(): void
    {
        $snapshot = Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus()], ['mysql.variables' => ResultState::Failed]);
        $reader = new FakeStackReader(Snapshots::state(['mysql' => [new InstanceState('main', 'main', null, $snapshot, new Server('db1:3306', 'db1:3306'))]]));

        $blocks = $this->screen($reader, Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame(['connections', 'queries', 'innodb'], self::cardKeys($blocks));
        self::assertSame('db1:3306', self::head($blocks)->address);
    }

    public function testWithoutOneTheFirstIsShown(): void
    {
        $reader = new FakeStackReader(self::databases(['main' => 'db1:3306', 'reports' => 'db1:3306'], 'main'));

        $blocks = $this->screen($reader, Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([null], $reader->instances);
        self::assertSame('mysql.main', self::head($blocks)->id);
    }

    public function testAnUnknownConnectionSaysSoAndOffersTheOthers(): void
    {
        $reader = new FakeStackReader(self::databases(['main' => 'db1:3306', 'reports' => 'db1:3306']));

        $blocks = $this->screen($reader, Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW, instance: '<b>nope</b>'));

        self::assertSame([Block::NOTICE, Block::COMPONENT_HEAD, Block::INSTANCES], self::types($blocks));
        self::assertEquals(new ComponentHead('mysql', 'MySQL', 'unknown'), $blocks[1]->content, 'the head only names the component');
        self::assertInstanceOf(Notice::class, $blocks[0]->content);
        self::assertSame('No connection named "<b>nope</b>" is read', $blocks[0]->content->title);
        self::assertEquals(new InstanceNav([new InstanceNavRow('Databases', [
            new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], false, 'main'),
            new InstanceNavItem('reports', 'stack/mysql', ['connection' => 'reports'], false, 'reports'),
        ])]), $blocks[2]->content);
    }

    public function testALocalComponentIgnoresTheConnectionAskedFor(): void
    {
        $reader = new FakeStackReader(self::stack(Snapshots::of(Component::Php, ['php' => Snapshots::php()])));

        $blocks = $this->screen($reader, Component::Php)->blocks(new ScreenRequest(Snapshots::NOW, instance: 'reports'));

        self::assertSame([null], $reader->instances);
        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::DETAIL_ROW], array_slice(self::types($blocks), 0, 3));
    }

    public function testALongUnknownConnectionNameIsCut(): void
    {
        $reader = new FakeStackReader(self::databases(['main' => 'db1:3306', 'reports' => 'db1:3306']));

        $blocks = $this->screen($reader, Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW, instance: str_repeat('é', 64) . str_repeat('x', 1000)));

        self::assertInstanceOf(Notice::class, $blocks[0]->content);
        self::assertSame('No connection named "' . str_repeat('é', 64) . '…" is read', $blocks[0]->content->title);

        $blocks = $this->screen($reader, Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW, instance: str_repeat('x', 64)));

        self::assertInstanceOf(Notice::class, $blocks[0]->content);
        self::assertSame('No connection named "' . str_repeat('x', 64) . '" is read', $blocks[0]->content->title);
    }

    public function testASingleConnectionHasNoSelector(): void
    {
        $blocks = $this->screen(new FakeStackReader(self::databases(['main' => 'db1:3306'], 'main')), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::COMPONENT_HEAD, Block::COMPONENT_CHECKS, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::DETAIL_ROW, Block::FIGURE_BOXES], self::types($blocks));
    }

    public function testTwoDatabasesOfOneServerHaveOnlyADatabasesRow(): void
    {
        $blocks = $this->screen(new FakeStackReader(self::databases(['main' => 'db1:3306', 'reports' => 'db1:3306'], 'reports')), Component::Mysql)
            ->blocks(new ScreenRequest(Snapshots::NOW, instance: 'reports'));

        self::assertEquals(new InstanceNav([new InstanceNavRow('Databases', [
            new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], false, 'main'),
            new InstanceNavItem('reports', 'stack/mysql', ['connection' => 'reports'], true, 'reports'),
        ])]), $blocks[1]->content, 'a healthy connection goes without a word');
    }

    public function testTwoServersHaveAServersRow(): void
    {
        $servers = ['main' => 'db1:3306', 'reports' => 'db1:3306', 'archive' => 'db2:3306'];

        $archive = $this->screen(new FakeStackReader(self::databases($servers, 'archive')), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW, instance: 'archive'));

        self::assertEquals(new InstanceNav([new InstanceNavRow('Servers', [
            new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], false, 'db1:3306'),
            new InstanceNavItem('archive', 'stack/mysql', ['connection' => 'archive'], true, 'db2:3306'),
        ])]), $archive[1]->content);

        $reports = $this->screen(new FakeStackReader(self::databases($servers, 'reports')), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW, instance: 'reports'));

        self::assertEquals(new InstanceNav([
            new InstanceNavRow('Servers', [
                new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], true, 'db1:3306'),
                new InstanceNavItem('archive', 'stack/mysql', ['connection' => 'archive'], false, 'db2:3306'),
            ]),
            new InstanceNavRow('Databases', [
                new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], false, 'main'),
                new InstanceNavItem('reports', 'stack/mysql', ['connection' => 'reports'], true, 'reports'),
            ]),
        ]), $reports[1]->content);
    }

    public function testAConnectionInErrorCarriesAMarkWithAWord(): void
    {
        $state = Snapshots::state(['mysql' => [
            self::database('main', 'db1:3306', true),
            new InstanceState('broken', null, 'Unknown Doctrine connection "broken".', null),
        ]]);

        $blocks = $this->screen(new FakeStackReader($state), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertInstanceOf(InstanceNav::class, $blocks[1]->content);
        $broken = $blocks[1]->content->rows[0]->items[1];
        self::assertSame('broken', $broken->label);
        self::assertNull($broken->detail);
        self::assertNotNull($broken->mark);
        self::assertSame('warn', $broken->mark->tone);
        self::assertNotSame('', $broken->mark->label);
        self::assertNull($blocks[1]->content->rows[0]->items[0]->mark, 'the healthy one beside it has none');
    }

    public function testAConnectionThatIsNotHealthyKeepsTheWordOfItsVerdictInTheSelector(): void
    {
        $full = DatabasePayloads::mysqlStatus();
        $full['Threads_connected'] = '99';
        $warned = ['Threads_connected' => '86'] + DatabasePayloads::mysqlStatus();
        $read = static fn(string $name, array $status): InstanceState => new InstanceState($name, $name, null, Snapshots::of(Component::Mysql, ['mysql' => $status, 'mysql.variables' => DatabasePayloads::mysqlVariables()]), new Server('db1:3306', 'db1:3306'), 3);
        $state = Snapshots::state(['mysql' => [
            $read('main', DatabasePayloads::mysqlStatus()),
            $read('reports', $full),
            $read('archive', $warned),
            new InstanceState('unread', 'unread', null, null, new Server('db1:3306', 'db1:3306'), 3),
        ]]);

        $blocks = $this->screen(new FakeStackReader($state), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertInstanceOf(InstanceNav::class, $blocks[1]->content);
        self::assertEquals(
            [null, new Mark('bad', 'Critical'), new Mark('warn', 'Warning'), null],
            array_map(static fn(InstanceNavItem $item): ?Mark => $item->mark, $blocks[1]->content->rows[0]->items),
        );
    }

    public function testTheChecksShownAreThoseOfTheConnection(): void
    {
        $full = DatabasePayloads::mysqlStatus();
        $full['Threads_connected'] = '99';
        $state = Snapshots::state(['mysql' => [
            self::database('main', 'db1:3306', true),
            new InstanceState('reports', 'reports', null, Snapshots::of(Component::Mysql, ['mysql' => $full, 'mysql.variables' => DatabasePayloads::mysqlVariables()]), new Server('db1:3306', 'db1:3306'), 1),
        ]]);
        $checks = fn(?string $instance): array => array_map(
            static fn(ComponentCheck $check): string => $check->id,
            self::checks($this->screen(new FakeStackReader($state), Component::Mysql)->blocks(new ScreenRequest(Snapshots::NOW, instance: $instance))),
        );

        self::assertSame([], $checks('main'));
        self::assertSame(['mysql.connections'], $checks('reports'));
    }

    public function testThePostgresqlDetailHasItsSelectorOfConnections(): void
    {
        $snapshot = Snapshots::of(Component::Postgresql, ['postgresql' => DatabasePayloads::postgresqlActivity(), 'postgresql.settings' => DatabasePayloads::postgresqlSettings()]);
        $connection = static fn(string $name, string $server, bool $read): InstanceState => new InstanceState($name, $name . '_db', null, $read ? $snapshot : null, new Server($server, $server));
        $state = Snapshots::state(['postgresql' => [
            $connection('main', 'db1:5432', false),
            $connection('reports', 'db1:5432', true),
            $connection('archive', 'db2:5432', false),
        ]]);

        $blocks = $this->screen(new FakeStackReader($state), Component::Postgresql)->blocks(new ScreenRequest(Snapshots::NOW, instance: 'reports'));

        self::assertSame([Block::COMPONENT_HEAD, Block::INSTANCES], array_slice(self::types($blocks), 0, 2));
        $nav = $blocks[1]->content;
        self::assertInstanceOf(InstanceNav::class, $nav);
        self::assertSame(['Connections'], array_map(static fn(InstanceNavRow $row): string => $row->label, $nav->rows));
        self::assertSame(
            [['main', 'main_db', false], ['reports', 'reports_db', true], ['archive', 'archive_db', false]],
            array_map(static fn(InstanceNavItem $item): array => [$item->label, $item->detail, $item->current], $nav->rows[0]->items),
        );
        self::assertSame(['connection' => 'archive'], $nav->rows[0]->items[2]->query);
        self::assertSame('stack/postgresql', $nav->rows[0]->items[2]->path);
        self::assertSame(['postgresql.reports', null, ['read just now']], [self::head($blocks)->id, self::head($blocks)->address, self::head($blocks)->notes]);
    }

    public function testTheRedisDetailHasItsSelectorOfServers(): void
    {
        $snapshot = Snapshots::of(Component::Redis, ['redis' => RedisPayloads::kept()]);
        $server = static fn(string $address): InstanceState => new InstanceState($address, null, null, $snapshot, new Server($address, $address));
        $state = Snapshots::state(['redis' => [$server('cache:6379'), $server('sessions:6379')]]);

        $blocks = $this->screen(new FakeStackReader($state), Component::Redis)->blocks(new ScreenRequest(Snapshots::NOW, instance: 'sessions:6379'));

        self::assertSame([Block::COMPONENT_HEAD, Block::INSTANCES], array_slice(self::types($blocks), 0, 2));
        $nav = $blocks[1]->content;
        self::assertInstanceOf(InstanceNav::class, $nav);
        self::assertSame(['Connections'], array_map(static fn(InstanceNavRow $row): string => $row->label, $nav->rows), 'one row, under the word every component not grouped by server uses');
        self::assertSame(
            [['cache:6379', null, false], ['sessions:6379', null, true]],
            array_map(static fn(InstanceNavItem $item): array => [$item->label, $item->detail, $item->current], $nav->rows[0]->items),
        );
        self::assertSame(['connection' => 'cache:6379'], $nav->rows[0]->items[0]->query);
        self::assertSame('stack/redis', $nav->rows[0]->items[0]->path);
        self::assertSame(['redis.sessions:6379', null, ['read just now']], [self::head($blocks)->id, self::head($blocks)->address, self::head($blocks)->notes], 'its id is its address');
    }

    /**
     * @param array<string, string> $servers the server key of each connection, whose database is named after it
     */
    private static function databases(array $servers, ?string $read = null): StackState
    {
        $siblings = array_count_values($servers);

        return Snapshots::state(['mysql' => array_map(
            static fn(string $name, string $server): InstanceState => self::database($name, $server, $name === $read, $siblings[$server] - 1),
            array_keys($servers),
            array_values($servers),
        )]);
    }

    private static function database(string $name, string $server, bool $read, int $siblings = 0): InstanceState
    {
        $snapshot = $read ? Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus(), 'mysql.variables' => DatabasePayloads::mysqlVariables()]) : null;

        return new InstanceState($name, $name, null, $snapshot, new Server($server, $server), $siblings);
    }

    /**
     * @param list<Block> $blocks
     *
     * @return list<string>
     */
    private static function types(array $blocks): array
    {
        return array_map(static fn(Block $block): string => $block->type, $blocks);
    }

    /**
     * @param list<Block> $blocks
     */
    private static function head(array $blocks): ComponentHead
    {
        foreach ($blocks as $block) {
            if ($block->content instanceof ComponentHead) {
                return $block->content;
            }
        }

        throw new \LogicException('No head.');
    }

    /**
     * @param list<Block> $blocks
     *
     * @return list<ComponentCheck>
     */
    private static function checks(array $blocks): array
    {
        foreach ($blocks as $block) {
            if ($block->type === Block::COMPONENT_CHECKS && \is_array($block->content)) {
                return array_values(array_filter($block->content, static fn(mixed $check): bool => $check instanceof ComponentCheck));
            }
        }

        return [];
    }

    /**
     * @param list<Block> $blocks
     *
     * @return list<FigureBox>
     */
    private static function boxes(array $blocks): array
    {
        foreach ($blocks as $block) {
            if ($block->type === Block::FIGURE_BOXES && \is_array($block->content)) {
                return array_values(array_filter($block->content, static fn(mixed $box): bool => $box instanceof FigureBox));
            }
        }

        return [];
    }

    /**
     * @param list<Block> $blocks
     *
     * @return list<DetailCard>
     */
    private static function cards(array $blocks): array
    {
        $cards = [];

        foreach ($blocks as $block) {
            foreach ($block->content instanceof DetailRow ? $block->content->items : [] as $item) {
                array_push($cards, ...($item instanceof DetailColumn ? $item->cards : [$item]));
            }
        }

        return $cards;
    }

    /**
     * @param list<Block> $blocks
     *
     * @return list<string>
     */
    private static function cardKeys(array $blocks): array
    {
        return array_map(static fn(DetailCard $card): string => $card->key, self::cards($blocks));
    }

    private static function stack(ComponentSnapshot ...$snapshots): StackState
    {
        $state = $snapshots === [] ? Snapshots::state([]) : Snapshots::stack(...$snapshots);

        return new StackState('web-1', $state->readAt, $state->cache, $state->components, $state->notDetected, $state->error);
    }

    /**
     * @param list<string> $ignored the checks of ignore_checks
     */
    private function screen(StackReaderInterface $reader, Component $component, array $ignored = []): ComponentScreen
    {
        $detail = match ($component) {
            Component::System => new ServerDetail(new StackChecks($ignored, false, $this->clock)),
            Component::Php => new PhpDetail(new StackChecks($ignored, false, $this->clock)),
            Component::Symfony => new SymfonyDetail(new StackChecks($ignored, false, $this->clock)),
            Component::FrankenPhp => new FrankenPhpDetail(new StackChecks($ignored, false, $this->clock)),
            Component::Apache => new ApacheDetail(new StackChecks($ignored, false, $this->clock)),
            Component::Nginx => new NginxDetail(new StackChecks($ignored, false, $this->clock)),
            Component::Mysql => new MysqlDetail(new StackChecks($ignored, false, $this->clock)),
            Component::Postgresql => new PostgresqlDetail(new StackChecks($ignored, false, $this->clock)),
            Component::Redis => new RedisDetail(new StackChecks($ignored, false, $this->clock)),
        };

        return new ComponentScreen($component, $detail, new ServiceLocator([
            StackReaderInterface::class => static fn(): StackReaderInterface => $reader,
            StackChecks::class => fn(): StackChecks => new StackChecks($ignored, false, $this->clock),
        ]), new CardBuilder($this->clock), $this->clock);
    }
}
