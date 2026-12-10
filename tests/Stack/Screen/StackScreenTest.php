<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\NavBadge;
use Jmonitor\JmonitorBundle\Dashboard\Page;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentComponent;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTile;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTiles;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNav;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Vital;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Check\Verdict;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\ComponentState;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\StackReaderInterface;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Read\StackSummary;
use Jmonitor\JmonitorBundle\Stack\Screen\CardBuilder;
use Jmonitor\JmonitorBundle\Stack\Screen\ComponentScreen;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\NginxDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\PhpDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ServerDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\SymfonyDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\StackScreen;
use Jmonitor\JmonitorBundle\Stack\Screen\StackScreenParts;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Stack\WebNode;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\CountingCachePool;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\DatabasePayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\FakeStackReader;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class StackScreenTest extends TestCase
{
    private MockClock $clock;

    private CountingCachePool $pool;

    /** @var list<string> the services asked to the locator of the screen */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('@' . Snapshots::NOW);
        $this->pool = new CountingCachePool();
    }

    public function testTheScreenIsTheStack(): void
    {
        $screen = $this->screen(new FakeStackReader(self::healthy()));

        self::assertSame('stack', $screen->id());
        self::assertSame('Stack', $screen->label());
        self::assertSame('What runs the application, read live', $screen->heading());
        self::assertTrue($screen->isAvailable());
        self::assertSame([], $this->asked);
    }

    public function testTheActionIsNamedReadAgainNow(): void
    {
        self::assertSame(['refresh' => 'Read again now'], $this->screen(new FakeStackReader(self::healthy()))->actions());
    }

    public function testTheOverviewShowsTheSecondNavigationThenTheTilesOfTheComponents(): void
    {
        $blocks = $this->screen(new FakeStackReader(self::troubled()))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::SUBNAV, Block::COMPONENT_TILES], array_map(static fn(Block $block): string => $block->type, $blocks));

        self::assertEquals(new SubNav('Stack', [
            new SubNavItem('All components', 'stack', true, icon: 'stack'),
            new SubNavItem('Server', 'stack/system', false, new Mark('warn', 'Warning'), icon: 'system'),
            new SubNavItem('PHP', 'stack/php', false, icon: 'php'),
            new SubNavItem('Symfony', 'stack/symfony', false, new Mark('bad', 'Critical'), icon: 'symfony'),
        ], 'web-1'), $blocks[0]->content);

        $tiles = $blocks[1]->content;
        self::assertInstanceOf(ComponentTiles::class, $tiles);
        self::assertSame(['system', 'php', 'symfony'], array_map(static fn(ComponentTile $tile): string => $tile->id, $tiles->tiles));
        self::assertSame(['stack/system', 'stack/php', 'stack/symfony'], array_map(static fn(ComponentTile $tile): ?string => $tile->path, $tiles->tiles));
        self::assertSame(['warn', 'ok', 'bad'], array_map(static fn(ComponentTile $tile): string => $tile->verdict, $tiles->tiles));
        self::assertSame(['warn', 'ok', 'bad'], array_map(static fn(ComponentTile $tile): string => $tile->tone(), $tiles->tiles));
        self::assertSame([['system.disk', 'Warning', 'warn', "Disk is 90\u{00A0}% full", null]], self::lines($tiles->tiles[0]));
        self::assertSame([], self::lines($tiles->tiles[1]), 'the Info check on PHP-FPM stays on the detail');
        self::assertSame([['symfony.debug_in_prod', 'Critical', 'bad', 'Debug mode is on in the prod environment', null]], self::lines($tiles->tiles[2]));
        self::assertNull($tiles->more);
        self::assertSame([], $tiles->absent);
        self::assertTrue($blocks[1]->reading, 'the disk read an hour ago is read again');
    }

    /**
     * @return iterable<string, array{StackState}>
     */
    public static function states(): iterable
    {
        yield 'healthy' => [self::healthy()];
        yield 'troubled' => [self::troubled()];
        yield 'reading' => [self::reading()];
        yield 'a cache out of order' => [new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, self::troubled()->components, ['redis' => 'No Redis DSN found.'])];
        yield 'no component' => [new StackState('web-1', Snapshots::NOW, CacheState::Working, [], ['symfony' => 'No kernel'])];
        yield 'an engine failure' => [new StackState('web-1', Snapshots::NOW, CacheState::Working, [], [], 'Cannot reach redis://cache:6379: Connection refused')];
    }

    #[DataProvider('states')]
    public function testTheOverviewHasNeitherSentenceNorListOfChecksNorGuideNorFullCards(StackState $state): void
    {
        $types = array_map(static fn(Block $block): string => $block->type, $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW)));

        self::assertSame(Block::SUBNAV, $types[0]);
        self::assertSame([], array_values(array_diff($types, [Block::SUBNAV, Block::NOTICE, Block::COMPONENT_TILES])));
    }

    public function testTheTilesOpenThePageUnlessANoticeComesFirst(): void
    {
        $opening = function (StackState $state): string {
            $screen = $this->screen(new FakeStackReader($state));

            return (new Page($screen, $screen->blocks(new ScreenRequest(Snapshots::NOW)), null, '', '', []))->body()[0]->type;
        };

        self::assertSame(Block::COMPONENT_TILES, $opening(self::healthy()));
        self::assertSame(Block::COMPONENT_TILES, $opening(self::reading()));
        self::assertSame(Block::NOTICE, $opening(new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, self::healthy()->components, [])));
        self::assertSame(Block::NOTICE, $opening(new StackState('web-1', Snapshots::NOW, CacheState::Working, [], ['symfony' => 'No kernel'])));
        self::assertSame(Block::NOTICE, $opening(new StackState('web-1', Snapshots::NOW, CacheState::Working, [], [], 'Cannot reach the cache.')));
    }

    public function testAHealthyTileShowsItsFiguresWithoutLineAndAHealthyDot(): void
    {
        $tiles = $this->tiles(self::healthy());

        foreach ($tiles->tiles as $tile) {
            self::assertSame([[], 'ok', 'ok', false, Snapshots::NOW], [$tile->lines, $tile->tone(), $tile->verdict, $tile->reading, $tile->readAt], $tile->id);
            self::assertNotSame([], $tile->figures, $tile->id);
        }

        self::assertSame(['Server', 'PHP', 'Symfony'], array_map(static fn(ComponentTile $tile): string => $tile->name, $tiles->tiles));
        self::assertSame(['Load', 'Memory', 'Disk'], array_map(static fn(Vital $figure): string => $figure->label, $tiles->tiles[0]->figures));
        self::assertSame([[], [], []], array_map(static fn(ComponentTile $tile): array => $tile->query, $tiles->tiles));
    }

    #[DataProvider('states')]
    public function testATileSaysWhatTheCardOfItsDetailSays(StackState $state): void
    {
        $health = (new StackChecks([], false, $this->clock))->health($state);
        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));
        $tiles = array_values(array_filter($blocks, static fn(Block $block): bool => $block->type === Block::COMPONENT_TILES))[0]->content ?? new ComponentTiles([]);
        self::assertInstanceOf(ComponentTiles::class, $tiles);
        $cards = [];

        foreach ($state->components as $component) {
            foreach ($component->instances as $instance) {
                $cards[] = (new CardBuilder($this->clock))->card($component->component, $instance, $health, StackScreenParts::path($component->component), $state->cache !== CacheState::OutOfOrder);
            }
        }

        self::assertCount(\count($cards), $tiles->tiles);

        foreach ($cards as $i => $card) {
            $tile = $tiles->tiles[$i];

            self::assertSame(
                [$card->id, $card->name, $card->mark->tone, $card->version, $card->path, $card->query, $card->note, $card->reading, $card->readAt],
                [$tile->id, $tile->name, $tile->verdict, $tile->version, $tile->path, $tile->query, $tile->hint, $tile->reading, $tile->readAt],
            );
            self::assertEquals($card->reading ? [] : $card->vitals, $tile->figures, $card->id);
            if ($card->reason !== null) {
                self::assertSame([], $tile->figures, $card->id . ': a card with a reason brings no figure');
            }
        }
    }

    public function testTheLinesOfATileAreItsCriticalThenItsWarningChecksNeverAnInfo(): void
    {
        $system = Snapshots::system();
        $system['disk']['free'] = 1_000_000_000;
        $system['ram']['available'] = 800_000_000;
        $state = self::withNode(Snapshots::stack(
            Snapshots::of(Component::System, ['system' => $system]),
            Snapshots::of(Component::Php, ['php' => Snapshots::php()]),
        ));
        $health = (new StackChecks([], false, $this->clock))->health($state);

        $tiles = $this->tiles($state);

        self::assertSame(['system.disk', 'system.memory'], array_column(self::lines($tiles->tiles[0]), 0));
        self::assertSame([['Critical', 'bad'], ['Warning', 'warn']], array_map(static fn(array $line): array => [$line[1], $line[2]], self::lines($tiles->tiles[0])));
        self::assertSame(
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->headline], $health->of(Component::System)),
            array_map(static fn(array $line): array => [$line[0], $line[3]], self::lines($tiles->tiles[0])),
            'in the order of the checks of its instance',
        );
        self::assertSame('bad', $tiles->tiles[0]->tone());
        self::assertSame([Severity::Info], array_map(static fn(Finding $finding): Severity => $finding->severity, $health->of(Component::Php)));
        self::assertSame([[], 'ok', 'ok'], [$tiles->tiles[1]->lines, $tiles->tiles[1]->tone(), $tiles->tiles[1]->verdict]);
    }

    public function testTwoInstancesOfAComponentKeepTheirOwnLines(): void
    {
        $busy = ['Threads_connected' => '99'] + DatabasePayloads::mysqlStatus();
        $snapshot = static fn(array $status): ComponentSnapshot => Snapshots::of(Component::Mysql, ['mysql' => $status, 'mysql.variables' => DatabasePayloads::mysqlVariables()]);
        $dead = new ComponentSnapshot(Component::Mysql, ['mysql' => new CollectorResult('mysql', [], ResultState::Failed, 'Nothing answers on db3:3306.', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable)]);
        $state = self::withNode(Snapshots::state(['mysql' => [
            new InstanceState('main', 'shop', null, $snapshot(DatabasePayloads::mysqlStatus()), new Server('db1:3306', 'db1:3306')),
            new InstanceState('reports', 'reports', null, $snapshot($busy), new Server('db2:3306', 'db2:3306')),
            new InstanceState('archive', 'archive', null, $dead, new Server('db3:3306', 'db3:3306')),
        ]]));

        $tiles = $this->tiles($state);

        self::assertSame(['mysql.main', 'mysql.reports', 'mysql.archive'], array_map(static fn(ComponentTile $tile): string => $tile->id, $tiles->tiles));
        self::assertSame([], self::lines($tiles->tiles[0]));
        self::assertSame(['mysql.connections'], array_column(self::lines($tiles->tiles[1]), 0));
        self::assertSame([['mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', 'Nothing answers on db3:3306.']], self::lines($tiles->tiles[2]));
        self::assertSame([$tiles->tiles[0]->verdict, self::lines($tiles->tiles[1])[0][2], 'bad'], array_map(static fn(ComponentTile $tile): string => $tile->tone(), $tiles->tiles));
        self::assertSame([['connection' => 'main'], ['connection' => 'reports'], ['connection' => 'archive']], array_map(static fn(ComponentTile $tile): array => $tile->query, $tiles->tiles));
        self::assertSame(['stack/mysql'], array_values(array_unique(array_map(static fn(ComponentTile $tile): ?string => $tile->path, $tiles->tiles))));
    }

    /**
     * @return iterable<string, array{StackState, list<string>, string, string, list<array{string, string, string, string, ?string}>}>
     */
    public static function unread(): iterable
    {
        $failed = static fn(Component $component, ?FailureKind $failure = null, string $error = 'Nothing answers.'): ComponentSnapshot => new ComponentSnapshot($component, [
            $component->value => new CollectorResult($component->value, [], ResultState::Failed, $error, expiresAt: Snapshots::NOW + 300, failure: $failure),
        ]);
        $dsn = 'The DSN of this connection cannot be read: an environment variable is missing ("CACHE_URL").';
        $ended = new ComponentSnapshot(Component::Mysql, [
            ...$failed(Component::Mysql, FailureKind::Other, 'Access denied.')->results,
            ...Snapshots::of(Component::Mysql, [
                'mysql.variables' => ['version' => '8.0.40'] + DatabasePayloads::mysqlVariables(),
                'eol.mysql' => ['cycles' => ['8.0' => ['eol' => '2026-04-30', 'support' => '2023-07-18']]],
            ])->results,
        ]);

        yield 'a remote server that cannot be reached' => [Snapshots::stack($failed(Component::Mysql, FailureKind::Unreachable)), [], 'mysql', 'bad', [['mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', 'Nothing answers.']]];
        yield 'a remote server that answers an error' => [Snapshots::stack($failed(Component::Postgresql, FailureKind::Other, 'Access denied.')), [], 'postgresql', 'unknown', [['postgresql.failed', 'Warning', 'warn', 'PostgreSQL could not be read', 'Access denied.']]];
        yield 'a local component that fails' => [Snapshots::stack($failed(Component::Php)), [], 'php', 'unknown', [['php.failed', 'Warning', 'warn', 'PHP could not be read', 'Nothing answers.']]];
        yield 'an instance in error' => [Snapshots::state(['redis' => [new InstanceState('cache', null, $dsn, new ComponentSnapshot(Component::Redis, [], $dsn))]]), [], 'redis.cache', 'unknown', [['redis.failed', 'Warning', 'warn', 'Redis is not available', $dsn]]];
        yield 'the status page of a web server' => [Snapshots::stack($failed(Component::Apache, FailureKind::Unreachable)), [], 'apache', 'unknown', [['apache.failed', 'Unknown', 'unknown', 'The Apache status page could not be read', 'Nothing answers.']]];
        yield 'the metrics of FrankenPHP' => [Snapshots::stack($failed(Component::FrankenPhp, null, 'It answered HTTP 404: it is not a status page.')), [], 'frankenphp', 'unknown', [['frankenphp.failed', 'Unknown', 'unknown', 'The FrankenPHP metrics could not be read', 'It answered HTTP 404: it is not a status page.']]];
        yield 'a failure that is ignored' => [Snapshots::stack($failed(Component::Mysql, FailureKind::Unreachable)), ['mysql.failed'], 'mysql', 'unknown', [['mysql.failed', 'Unknown', 'unknown', 'MySQL could not be read', 'Nothing answers.']]];
        yield 'a local failure that is ignored' => [Snapshots::stack($failed(Component::System)), ['system.failed'], 'system', 'unknown', [['system.failed', 'Unknown', 'unknown', 'Server could not be read', 'Nothing answers.']]];
        yield 'an unavailable instance that is ignored' => [Snapshots::state(['redis' => [new InstanceState('cache', null, $dsn, new ComponentSnapshot(Component::Redis, [], $dsn))]]), ['redis.failed'], 'redis.cache', 'unknown', [['redis.failed', 'Unknown', 'unknown', 'Redis could not be read', $dsn]]];
        yield 'an ignored failure beside a critical check' => [Snapshots::stack($ended), ['mysql.failed'], 'mysql', 'unknown', [
            ['mysql.end_of_life', 'Critical', 'bad', 'MySQL 8.0.40 has reached its end of life', null],
            ['mysql.failed', 'Unknown', 'unknown', 'MySQL could not be read', 'Access denied.'],
        ]];
        yield 'a failure beside a critical check' => [Snapshots::stack($ended), [], 'mysql', 'unknown', [
            ['mysql.end_of_life', 'Critical', 'bad', 'MySQL 8.0.40 has reached its end of life', null],
            ['mysql.failed', 'Warning', 'warn', 'MySQL could not be read', 'Access denied.'],
        ]];
    }

    /**
     * @param list<string>                                             $ignored
     * @param list<array{string, string, string, string, ?string}> $lines
     */
    #[DataProvider('unread')]
    public function testATileWithoutFiguresAlwaysSaysWhy(StackState $state, array $ignored, string $id, string $verdict, array $lines): void
    {
        $tiles = $this->tiles(self::withNode($state), $ignored);

        self::assertCount(1, $tiles->tiles);
        $tile = $tiles->tiles[0];
        self::assertSame([$id, $verdict, [], false], [$tile->id, $tile->verdict, $tile->figures, $tile->reading]);
        self::assertSame($lines, self::lines($tile));
        self::assertSame($lines[0][2], $tile->tone());
        self::assertNotNull($lines[array_key_last($lines)][4], 'the technical cause is kept for the hover');
    }

    public function testAFailureSeenOnTwoConnectionsOfOneServerIsToldOnEachTile(): void
    {
        $dead = static fn(): ComponentSnapshot => new ComponentSnapshot(Component::Postgresql, [
            'postgresql' => new CollectorResult('postgresql', [], ResultState::Failed, 'Nothing answers on db1:5432.', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
            'postgresql.settings' => new CollectorResult('postgresql.settings', [], ResultState::Failed, 'Nothing answers on db1:5432.', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]);
        $server = new Server('db1:5432', 'db1:5432');
        $state = self::withNode(Snapshots::state(['postgresql' => [
            new InstanceState('main', 'shop', null, $dead(), $server),
            new InstanceState('reports', 'reports', null, $dead(), $server),
        ]]));

        $tiles = $this->tiles($state);

        foreach ($tiles->tiles as $tile) {
            self::assertSame([['postgresql.failed', 'Critical', 'bad', 'PostgreSQL cannot be reached', 'Nothing answers on db1:5432.']], self::lines($tile), $tile->id);
            self::assertSame([[], 'bad', 'db1:5432'], [$tile->figures, $tile->verdict, $tile->hint], $tile->id);
        }
        self::assertSame(['postgresql.main', 'postgresql.reports'], array_map(static fn(ComponentTile $tile): string => $tile->id, $tiles->tiles));
    }

    public function testATileNeverReadSaysReadingOnceInPlaceOfItsFigures(): void
    {
        $state = self::withNode(Snapshots::stack(
            Snapshots::of(Component::Php, ['php' => Snapshots::php()]),
            Snapshots::of(Component::Mysql, [], ['mysql' => ResultState::Pending]),
            Snapshots::of(Component::Redis, [], ['redis' => ResultState::Busy]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]),
        ));

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertInstanceOf(ComponentTiles::class, $blocks[1]->content);
        self::assertSame([false, true], array_map(static fn(Block $block): bool => $block->reading, $blocks));
        $tiles = array_combine(array_map(static fn(ComponentTile $tile): string => $tile->id, $blocks[1]->content->tiles), $blocks[1]->content->tiles);
        self::assertSame(['php' => false, 'symfony' => false, 'mysql' => true, 'redis' => true], array_map(static fn(ComponentTile $tile): bool => $tile->reading, $tiles));
        self::assertSame([[], [], 'unknown', null], [$tiles['mysql']->figures, $tiles['mysql']->lines, $tiles['mysql']->verdict, $tiles['mysql']->readAt]);
        self::assertSame([[], []], [$tiles['redis']->figures, $tiles['redis']->lines]);
        self::assertSame(['Environment' => 'prod', 'Debug' => 'off', 'Flex recipes' => Vital::READING], array_combine(array_map(static fn(Vital $figure): string => $figure->label, $tiles['symfony']->figures), array_map(static fn(Vital $figure): string => $figure->value, $tiles['symfony']->figures)), 'a figure read apart waits alone');
    }

    public function testAnOutdatedValueKeptAfterANewFailureKeepsItsFiguresAndSaysSo(): void
    {
        $php = Snapshots::php();
        unset($php['fpm']);
        $state = self::withNode(Snapshots::stack(new ComponentSnapshot(Component::Php, [
            'php' => new CollectorResult('php', $php, ResultState::Stale, 'The PHP endpoint answered 502.', Snapshots::NOW - 120, expiresAt: Snapshots::NOW + 300),
        ])));

        $tile = $this->tiles($state)->tiles[0];

        self::assertSame(['OPcache memory', 'OPcache hit rate'], array_map(static fn(Vital $figure): string => $figure->label, $tile->figures));
        self::assertSame([['php.failed', 'Warning', 'warn', 'PHP could not be read again', 'The PHP endpoint answered 502.']], self::lines($tile));
        self::assertSame('Read 2 min ago, could not be read again', str_replace(["\u{00A0}", "\u{202F}"], ' ', (string) $tile->hint));
        self::assertSame(['warn', 'warn', false, Snapshots::NOW - 120], [$tile->verdict, $tile->tone(), $tile->reading, $tile->readAt]);
    }

    public function testAStackWithoutComponentSaysSoThenNamesWhatWasNotDetected(): void
    {
        $notice = new Notice('info', 'No component is read', 'Every component of the stack is turned off or was not found.');
        $off = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], []);

        $blocks = $this->screen(new FakeStackReader($off))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::SUBNAV, Block::NOTICE], array_map(static fn(Block $block): string => $block->type, $blocks));
        self::assertEquals(new SubNav('Stack', [new SubNavItem('All components', 'stack', true, icon: 'stack')], 'web-1'), $blocks[0]->content);
        self::assertEquals($notice, $blocks[1]->content);

        $notFound = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], ['symfony' => 'No kernel']);

        $blocks = $this->screen(new FakeStackReader($notFound))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::SUBNAV, Block::NOTICE, Block::COMPONENT_TILES], array_map(static fn(Block $block): string => $block->type, $blocks));
        self::assertEquals($notice, $blocks[1]->content);
        self::assertEquals(new ComponentTiles([], absent: [new AbsentComponent('Symfony', 'No kernel')]), $blocks[2]->content);
        self::assertSame([false, false, false], array_map(static fn(Block $block): bool => $block->reading, $blocks));

        $withoutCache = new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, [], ['symfony' => 'No kernel']);

        $blocks = $this->screen(new FakeStackReader($withoutCache))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::SUBNAV, Block::NOTICE, Block::NOTICE, Block::COMPONENT_TILES], array_map(static fn(Block $block): string => $block->type, $blocks));
        self::assertEquals(StackScreenParts::cacheOutOfOrder(), $blocks[1]->content);
        self::assertEquals($notice, $blocks[2]->content);
    }

    public function testAComponentThatCouldNotBeReadKeepsItsTileAndItsMarkInTheNavigation(): void
    {
        $state = self::withNode(Snapshots::state([
            'php' => [new InstanceState(null, null, null, Snapshots::of(Component::Php, [], ['php' => ResultState::Failed]))],
            'symfony' => [new InstanceState(null, null, null, Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]))],
        ]));

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));
        $tiles = $blocks[1]->content;

        self::assertInstanceOf(ComponentTiles::class, $tiles);
        self::assertSame(['php', 'unknown', []], [$tiles->tiles[0]->id, $tiles->tiles[0]->verdict, $tiles->tiles[0]->figures]);
        self::assertSame([['php.failed', 'Warning', 'warn', 'PHP could not be read', Snapshots::FAILURE]], self::lines($tiles->tiles[0]));
        self::assertInstanceOf(SubNav::class, $blocks[0]->content);
        self::assertEquals(new Mark('unknown', 'Unknown'), $blocks[0]->content->items[1]->mark);
    }

    public function testNotDetectedComponentsAreNamedWithTheirReasonApart(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, self::healthy()->components, [
            'system' => 'Server metrics are only read on Linux, this server runs on Darwin.',
            'symfony' => 'No kernel',
            'memcached' => 'Not looked for.',
        ]);

        self::assertEquals([
            new AbsentComponent('Server', 'Server metrics are only read on Linux, this server runs on Darwin.'),
            new AbsentComponent('Symfony', 'No kernel'),
            new AbsentComponent('memcached', 'Not looked for.'),
        ], $this->tiles($state)->absent);
    }

    public function testWebServersThatDoNotServeThePageAreLeftOutWhenOneDoes(): void
    {
        $nginx = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => WebServerPayloads::nginxConfig()]);
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, [...self::healthy()->components, ...Snapshots::stack($nginx)->components], [
            'frankenphp' => 'FrankenPHP is not serving this page.',
            'apache' => 'Apache is not serving this page.',
        ]);

        $tiles = $this->tiles($state);

        self::assertSame([], $tiles->absent);
        self::assertSame(['system', 'php', 'symfony', 'nginx'], array_map(static fn(ComponentTile $tile): string => $tile->id, $tiles->tiles));
        self::assertSame('stack/nginx', $tiles->tiles[3]->path);

        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, Snapshots::stack($nginx)->components, [
            'system' => 'Server metrics are only read on Linux, this server runs on Darwin.',
            'frankenphp' => 'FrankenPHP is not serving this page.',
            'apache' => 'Apache is not serving this page.',
        ]);

        self::assertEquals([new AbsentComponent('Server', 'Server metrics are only read on Linux, this server runs on Darwin.')], $this->tiles($state)->absent);
    }

    public function testWithoutAnyWebServerOneNameSaysSo(): void
    {
        $missing = new AbsentComponent('Web server', 'FrankenPHP, Apache and Nginx were not found serving this page.');
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, self::healthy()->components, [
            'frankenphp' => 'FrankenPHP is not serving this page.',
            'apache' => 'Apache is not serving this page.',
            'nginx' => 'Nginx is not serving this page.',
        ]);

        self::assertEquals([$missing], $this->tiles($state)->absent);

        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], [
            'frankenphp' => 'FrankenPHP is not serving this page.',
            'system' => 'Server metrics are only read on Linux, this server runs on Darwin.',
            'apache' => 'Apache is not serving this page.',
            'nginx' => 'Nginx is not serving this page.',
        ]);

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertEquals(new ComponentTiles([], absent: [
            $missing,
            new AbsentComponent('Server', 'Server metrics are only read on Linux, this server runs on Darwin.'),
        ]), $blocks[2]->content);
    }

    public function testAWebServerTurnedOffIsNotCalledMissing(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, self::healthy()->components, [
            'apache' => 'Apache is not serving this page.',
            'nginx' => 'Nginx is not serving this page.',
        ]);

        self::assertEquals([
            new AbsentComponent('Apache', 'Apache is not serving this page.'),
            new AbsentComponent('Nginx', 'Nginx is not serving this page.'),
        ], $this->tiles($state)->absent);
    }

    public function testAnIncompleteReadDoesNotReplaceTheSummaryOfACompleteOne(): void
    {
        $this->screen(new FakeStackReader(self::troubled()))->blocks(new ScreenRequest(Snapshots::NOW));
        $complete = $this->summary()->last();
        $this->clock->sleep(30);

        $this->screen(new FakeStackReader(self::reading()))->blocks(new ScreenRequest(Snapshots::NOW, true));

        self::assertNotNull($complete);
        self::assertSame($complete, $this->summary()->last());

        $this->screen(new FakeStackReader(self::healthy()))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame(
            ['at' => Snapshots::NOW + 30, 'critical' => 0, 'warning' => 0, 'components' => ['system' => 'healthy', 'php' => 'healthy', 'symfony' => 'healthy']],
            $this->summary()->last(),
        );
    }

    public function testAFirstReadStillWritesASummary(): void
    {
        $this->screen(new FakeStackReader(self::reading()))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame(['at' => Snapshots::NOW, 'critical' => 0, 'warning' => 0, 'components' => ['php' => 'healthy', 'symfony' => 'healthy']], $this->summary()->last());
    }

    public function testAWebServerHasItsDetailOnceWired(): void
    {
        $screen = $this->screen(new FakeStackReader(self::healthy()), [
            'nginx' => fn(): NginxDetail => new NginxDetail(new StackChecks([], false, $this->clock)),
        ]);

        $child = $screen->child('nginx');

        self::assertInstanceOf(ComponentScreen::class, $child);
        self::assertSame('Nginx', $child->label());
        self::assertNull($screen->child('apache'));
    }

    public function testInstancesBeyondTheEighthAreCountedNotRead(): void
    {
        $read = static fn(string $id): InstanceState => new InstanceState($id, null, null, Snapshots::of(Component::System, ['system' => Snapshots::system()]));
        $unread = static fn(string $id): InstanceState => new InstanceState($id, null, null, null);
        $instances = [...array_map($read, range('a', 'h')), $unread('i'), $unread('j')];

        $tiles = $this->tiles(self::withNode(Snapshots::state(['system' => $instances])));

        self::assertCount(8, $tiles->tiles);
        self::assertSame('2 more connections', $tiles->more);

        $tiles = $this->tiles(self::withNode(Snapshots::state(['system' => [...array_map($read, range('a', 'h')), $unread('i')]])));

        self::assertSame('1 more connection', $tiles->more);
    }

    public function testAnInstanceInErrorBeyondThoseReadKeepsItsTileAndIsNotCountedAsOneMore(): void
    {
        $read = array_map(static fn(int $i): InstanceState => self::postgresql('c' . $i, 'db1:5432', true), range(1, 8));
        $ghost = new InstanceState('ghost', null, 'Unknown Doctrine connection "ghost".', null);
        $spare = self::postgresql('spare', 'db1:5432', false);

        $tiles = $this->tiles(self::withNode(Snapshots::state(['postgresql' => [...$read, $ghost, $spare]])));

        self::assertSame([...array_map(static fn(int $i): string => 'postgresql.c' . $i, range(1, 8)), 'postgresql.ghost'], array_map(static fn(ComponentTile $tile): string => $tile->id, $tiles->tiles), 'the instance listed without being read nor in error has no tile');
        $tile = $tiles->tiles[8];
        self::assertSame(
            ['PostgreSQL · ghost', 'unknown', [], null, 'stack/postgresql', ['connection' => 'ghost'], false, null],
            [$tile->name, $tile->verdict, $tile->figures, $tile->version, $tile->path, $tile->query, $tile->reading, $tile->readAt],
        );
        self::assertSame([['postgresql.failed', 'Warning', 'warn', 'PostgreSQL is not available', 'Unknown Doctrine connection "ghost".']], self::lines($tile));
        self::assertSame('1 more connection', $tiles->more, 'the connection shown is not one more');

        $tiles = $this->tiles(self::withNode(Snapshots::state(['postgresql' => [...$read, $ghost]])));

        self::assertCount(9, $tiles->tiles);
        self::assertNull($tiles->more);
    }

    public function testAnInstanceInErrorThatWasReadLeavesTheCountOfTheOthersAlone(): void
    {
        $error = 'The DSN of this connection cannot be read.';
        $broken = new InstanceState('broken', null, $error, new ComponentSnapshot(Component::Postgresql, [], $error));

        $tiles = $this->tiles(self::withNode(Snapshots::state(['postgresql' => [self::postgresql('main', 'db1:5432', true), $broken, self::postgresql('spare', 'db1:5432', false)]])));

        self::assertSame(['postgresql.main', 'postgresql.broken'], array_map(static fn(ComponentTile $tile): string => $tile->id, $tiles->tiles));
        self::assertSame([['postgresql.failed', 'Warning', 'warn', 'PostgreSQL is not available', $error]], self::lines($tiles->tiles[1]));
        self::assertSame('1 more connection', $tiles->more, 'the connection in error was read: it was never counted among those left out');

        $server = new Server('db1:3306', 'db1:3306');
        $state = self::withNode(new StackState(null, Snapshots::NOW, CacheState::Working, [new ComponentState(Component::Mysql, [
            new InstanceState('broken', null, $error, new ComponentSnapshot(Component::Mysql, [], $error)),
            new InstanceState('c9', 'shop', null, null, $server),
        ], 1)], []));

        self::assertSame('1 more server', $this->tiles($state)->more);
    }

    public function testAServerInErrorBeyondThoseReadKeepsItsTileAndIsNotCountedAsOneMore(): void
    {
        $server = static fn(int $i): Server => new Server('db' . $i . ':3306', 'db' . $i . ':3306');
        $read = array_map(static fn(int $i): InstanceState => new InstanceState('c' . $i, 'shop', null, Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus()]), $server($i)), range(1, 8));
        $sibling = new InstanceState('reports', 'reports', null, null, $server(1), 1);
        $ghost = new InstanceState('ghost', null, 'Unknown Doctrine connection "ghost".', null);
        $broken = new InstanceState('broken', null, 'Its parameters cannot be read.', null, $server(2), 1);
        $ninth = new InstanceState('c9', 'shop', null, null, $server(9));
        $state = self::withNode(new StackState(null, Snapshots::NOW, CacheState::Working, [new ComponentState(Component::Mysql, [...$read, $sibling, $ghost, $broken, $ninth], 2)], []));

        $tiles = $this->tiles($state);

        self::assertSame([...array_map(static fn(int $i): string => 'mysql.c' . $i, range(1, 8)), 'mysql.ghost', 'mysql.broken'], array_map(static fn(ComponentTile $tile): string => $tile->id, $tiles->tiles));
        self::assertSame([['mysql.failed', 'Warning', 'warn', 'MySQL is not available', 'Unknown Doctrine connection "ghost".']], self::lines($tiles->tiles[8]));
        self::assertSame([['mysql.failed', 'Warning', 'warn', 'MySQL is not available', 'Its parameters cannot be read.']], self::lines($tiles->tiles[9]));
        self::assertSame('1 more server', $tiles->more, 'the server of the ghost is shown, the one of the broken connection was read: only the ninth is one more');

        $alone = self::withNode(new StackState(null, Snapshots::NOW, CacheState::Working, [new ComponentState(Component::Mysql, [new InstanceState('first', null, 'No server.', null, $server(1), 1), new InstanceState('second', null, 'No server either.', null, $server(1), 1), $ninth], 2)], []));

        self::assertSame('1 more server', $this->tiles($alone)->more, 'two connections in error of one server that was not read are one server shown');
    }

    /**
     * @return iterable<string, array{StackState}>
     */
    public static function flagged(): iterable
    {
        yield from self::states();

        $read = array_map(static fn(int $i): InstanceState => self::postgresql('c' . $i, 'db1:5432', true), range(1, 8));
        $dead = static fn(Component $component): ComponentSnapshot => new ComponentSnapshot($component, [
            $component->value => new CollectorResult($component->value, [], ResultState::Failed, 'Nothing answers.', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]);
        $system = Snapshots::system();
        $system['disk']['free'] = 1_000_000_000;
        $system['ram']['available'] = 800_000_000;

        yield 'an instance in error beyond those read' => [self::withNode(Snapshots::state(['postgresql' => [...$read, new InstanceState('ghost', null, 'Unknown Doctrine connection "ghost".', null), self::postgresql('spare', 'db1:5432', false)]]))];
        yield 'two instances in error, one of them read' => [self::withNode(Snapshots::state(['redis' => [
            new InstanceState('cache', null, 'No DSN.', new ComponentSnapshot(Component::Redis, [], 'No DSN.')),
            new InstanceState('queues', null, 'No DSN either.', null),
        ]]))];
        yield 'a critical and a warning on one component, servers that cannot be reached' => [self::withNode(Snapshots::stack(
            Snapshots::of(Component::System, ['system' => $system]),
            Snapshots::of(Component::Php, ['php' => Snapshots::php()]),
            $dead(Component::Mysql),
            $dead(Component::Apache),
            new InstanceState('main', 'shop', null, $dead(Component::Postgresql), new Server('db1:5432', 'db1:5432')),
            new InstanceState('reports', 'reports', null, $dead(Component::Postgresql), new Server('db1:5432', 'db1:5432')),
        ))];
    }

    #[DataProvider('flagged')]
    public function testTheTilesCarryAsManyCriticalAndWarningLinesAsTheBadgeOfTheStackCounts(StackState $state): void
    {
        $screen = $this->screen(new FakeStackReader($state));
        $lines = ['bad' => 0, 'warn' => 0, 'unknown' => 0];

        foreach ($screen->blocks(new ScreenRequest(Snapshots::NOW)) as $block) {
            foreach ($block->content instanceof ComponentTiles ? $block->content->tiles : [] as $tile) {
                foreach ($tile->lines as $line) {
                    ++$lines[$line->tone];
                }
            }
        }

        $health = (new StackChecks([], false, $this->clock))->health($state);
        $summary = $this->summary()->last();

        $found = array_count_values(array_map(static fn(Finding $finding): string => $finding->severity->name, $health->findings));
        self::assertSame([$found['Critical'] ?? 0, $found['Warning'] ?? 0], [$lines['bad'], $lines['warn']]);
        self::assertSame($state->error === null && $state->cache !== CacheState::OutOfOrder, $summary !== null, 'the badge keeps nothing of a stack that could not be read or kept');

        if ($summary !== null) {
            $badge = $screen->navBadge();

            self::assertSame([$summary['critical'], $summary['warning']], [$lines['bad'], $lines['warn']]);
            self::assertSame([$badge->critical ?? 0, $badge->warning ?? 0], [$lines['bad'], $lines['warn']]);
        }
    }

    public function testATileAndItsLineLinkToTheirConnection(): void
    {
        $status = DatabasePayloads::mysqlStatus();
        $status['Threads_connected'] = '99';
        $snapshot = Snapshots::of(Component::Mysql, ['mysql' => $status, 'mysql.variables' => DatabasePayloads::mysqlVariables()]);
        $state = self::withNode(Snapshots::state(['mysql' => [new InstanceState('a/b é', 'app', null, $snapshot, new Server('db1:3306', 'db1:3306'))]]));

        $tile = $this->tiles($state)->tiles[0];

        self::assertSame(['mysql.a/b é', 'MySQL · a/b é', 'stack/mysql', ['connection' => 'a/b é']], [$tile->id, $tile->name, $tile->path, $tile->query]);
        self::assertSame(['mysql.connections'], array_column(self::lines($tile), 0));
    }

    public function testAServerWithTwoConnectionsHasOneTileThatSaysSoOnHover(): void
    {
        $snapshot = Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus(), 'mysql.variables' => DatabasePayloads::mysqlVariables()]);
        $server = new Server('db1:3306', 'db1:3306');
        $state = self::withNode(Snapshots::state(['mysql' => [
            new InstanceState('main', 'shop', null, $snapshot, $server, 1),
            new InstanceState('reports', 'reports', null, null, $server, 1),
        ]]));
        $state = new StackState($state->node, $state->readAt, $state->cache, [new ComponentState(Component::Mysql, $state->components[0]->instances, 0)], []);

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertEquals(new SubNav('Stack', [
            new SubNavItem('All components', 'stack', true, icon: 'stack'),
            new SubNavItem('MySQL', 'stack/mysql', false, icon: 'mysql'),
        ], 'web-1'), $blocks[0]->content);
        $tiles = $blocks[1]->content;
        self::assertInstanceOf(ComponentTiles::class, $tiles);
        self::assertSame(['mysql.main'], array_map(static fn(ComponentTile $tile): string => $tile->id, $tiles->tiles));
        self::assertSame('MySQL · main', $tiles->tiles[0]->name);
        self::assertSame('db1:3306 · 2 connections', $tiles->tiles[0]->hint);
        self::assertNull($tiles->more);
        self::assertSame(['mysql' => 'healthy'], $this->summary()->last()['components'] ?? null);
    }

    public function testMoreThanEightServersAreCounted(): void
    {
        $read = static fn(int $i): InstanceState => new InstanceState('c' . $i, 'shop', null, Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus()]), new Server('db' . $i . ':3306', 'db' . $i . ':3306'));
        $unread = static fn(int $i): InstanceState => new InstanceState('c' . $i, 'shop', null, null, new Server('db' . $i . ':3306', 'db' . $i . ':3306'));

        foreach ([9 => '1 more server', 10 => '2 more servers'] as $servers => $more) {
            $tiles = $this->tiles(self::withNode(Snapshots::state(['mysql' => [...array_map($read, range(1, 8)), ...array_map($unread, range(9, $servers))]])));

            self::assertCount(8, $tiles->tiles);
            self::assertSame($more, $tiles->more);
        }
    }

    public function testEachPostgresqlConnectionHasItsTile(): void
    {
        $state = self::withNode(Snapshots::state(['postgresql' => [
            self::postgresql('main', 'db1:5432', true),
            self::postgresql('reports', 'db1:5432', true),
            self::postgresql('archive', 'db2:5432', true),
            self::postgresql('spare', 'db1:5432', false),
        ]]));

        $tiles = $this->tiles($state);

        self::assertSame(['postgresql.main', 'postgresql.reports', 'postgresql.archive'], array_map(static fn(ComponentTile $tile): string => $tile->id, $tiles->tiles));
        self::assertSame(['db1:5432', 'db1:5432', 'db2:5432'], array_map(static fn(ComponentTile $tile): ?string => $tile->hint, $tiles->tiles));
        self::assertSame([['connection' => 'main'], ['connection' => 'reports'], ['connection' => 'archive']], array_map(static fn(ComponentTile $tile): array => $tile->query, $tiles->tiles));
        self::assertSame(['stack/postgresql'], array_values(array_unique(array_map(static fn(ComponentTile $tile): ?string => $tile->path, $tiles->tiles))));
        self::assertSame('1 more connection', $tiles->more);
    }

    public function testBeyondEightPostgresqlConnectionsTheRestIsCounted(): void
    {
        foreach ([9 => '1 more connection', 10 => '2 more connections'] as $connections => $more) {
            $tiles = $this->tiles(self::withNode(Snapshots::state(['postgresql' => array_map(
                static fn(int $i): InstanceState => self::postgresql('c' . $i, 'db1:5432', $i <= 8),
                range(1, $connections),
            )])));

            self::assertCount(8, $tiles->tiles);
            self::assertSame($more, $tiles->more);
        }
    }

    public function testACacheOutOfOrderIsToldAndNothingKeepsReading(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, Snapshots::stack(
            Snapshots::of(Component::Php, ['php' => Snapshots::php()], ['eol.php' => ResultState::Pending]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]),
            Snapshots::of(Component::Mysql, [], ['mysql' => ResultState::Pending]),
        )->components, []);

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::SUBNAV, Block::NOTICE, Block::COMPONENT_TILES], array_map(static fn(Block $block): string => $block->type, $blocks));
        self::assertEquals(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown. Check the cache.app pool of the application.'), $blocks[1]->content);
        self::assertSame([false, false, false], array_map(static fn(Block $block): bool => $block->reading, $blocks));
        self::assertInstanceOf(ComponentTiles::class, $blocks[2]->content);
        self::assertSame([false, false, false], array_map(static fn(ComponentTile $tile): bool => $tile->reading, $blocks[2]->content->tiles));

        foreach ($blocks[2]->content->tiles as $tile) {
            self::assertNotSame([], $tile->figures, $tile->id);
            foreach ($tile->figures as $figure) {
                self::assertNotSame(Vital::READING, $figure->value, $tile->id . ' ' . $figure->label);
            }
        }
        self::assertSame('—', $blocks[2]->content->tiles[1]->figures[2]->value);
        self::assertSame([['—', '—', '—'], [], 'unknown'], [array_map(static fn(Vital $figure): string => $figure->value, $blocks[2]->content->tiles[2]->figures), $blocks[2]->content->tiles[2]->lines, $blocks[2]->content->tiles[2]->verdict], 'what was never read shows as missing, under the notice that says why');
    }

    public function testAColdCacheIsNotTold(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Cold, self::healthy()->components, []);

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::SUBNAV, Block::COMPONENT_TILES], array_map(static fn(Block $block): string => $block->type, $blocks));
    }

    public function testAFigureStillReadingMarksTheBlock(): void
    {
        $state = self::withNode(Snapshots::stack(
            Snapshots::of(Component::Php, ['php' => Snapshots::php()]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]),
        ));

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([false, true], array_map(static fn(Block $block): bool => $block->reading, $blocks));
    }

    public function testAnOutdatedValueIsReadAgainUnlessItsRenewalFailed(): void
    {
        $php = Snapshots::php();
        unset($php['fpm']);
        $outdated = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => ['up_to_date' => true, 'outdated_recipes' => []]], ['symfony.flex' => ResultState::Stale]);
        $state = self::withNode(Snapshots::stack(Snapshots::of(Component::Php, ['php' => $php]), $outdated));

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([false, true], array_map(static fn(Block $block): bool => $block->reading, $blocks));
        self::assertInstanceOf(ComponentTiles::class, $blocks[1]->content);
        self::assertSame([false, false], array_map(static fn(ComponentTile $tile): bool => $tile->reading, $blocks[1]->content->tiles));
        self::assertSame([[], []], array_map(static fn(ComponentTile $tile): array => $tile->lines, $blocks[1]->content->tiles));

        $failed = new ComponentSnapshot(Component::Symfony, [
            ...$outdated->results,
            'symfony.flex' => new CollectorResult('symfony.flex', ['up_to_date' => true, 'outdated_recipes' => []], ResultState::Stale, 'composer could not run', Snapshots::NOW - Snapshots::STALE_AGE, expiresAt: Snapshots::NOW + 60),
        ]);
        $state = self::withNode(Snapshots::stack(Snapshots::of(Component::Php, ['php' => $php]), $failed));

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([false, false], array_map(static fn(Block $block): bool => $block->reading, $blocks));

        $outOfOrder = new StackState('web-1', Snapshots::NOW, CacheState::OutOfOrder, Snapshots::stack($outdated)->components, []);

        $blocks = $this->screen(new FakeStackReader($outOfOrder))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([false, false, false], array_map(static fn(Block $block): bool => $block->reading, $blocks));

        $blocks = $this->screen(new FakeStackReader(self::healthy()))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([false, false], array_map(static fn(Block $block): bool => $block->reading, $blocks));
    }

    #[DataProvider('states')]
    public function testTheTilesAskForTheRestExactlyWhenTheScreenFollowsUp(StackState $state): void
    {
        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));
        $tiles = array_values(array_filter($blocks, static fn(Block $block): bool => $block->type === Block::COMPONENT_TILES && $block->content instanceof ComponentTiles && $block->content->tiles !== []));

        foreach ($blocks as $block) {
            self::assertSame($block === ($tiles[0] ?? null) && StackScreenParts::followUp($state), $block->reading, $block->type);
        }
    }

    public function testAnEngineFailureIsToldInsteadOfAnEmptyStack(): void
    {
        $state = new StackState('web-1', Snapshots::NOW, CacheState::Working, [], [], 'Cannot reach redis://cache:6379: Connection refused');

        $blocks = $this->screen(new FakeStackReader($state))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame([Block::SUBNAV, Block::NOTICE], array_map(static fn(Block $block): string => $block->type, $blocks));
        self::assertEquals(new SubNav('Stack', [new SubNavItem('All components', 'stack', true, icon: 'stack')], 'web-1'), $blocks[0]->content);
        self::assertEquals(new Notice('bad', 'The stack could not be read', 'Cannot reach redis://cache:6379: Connection refused'), $blocks[1]->content);
        self::assertSame([], $this->pool->calls, 'nothing is remembered');
    }

    public function testAPageReadsAsAPageAndAFollowUpAsAFragment(): void
    {
        $reader = new FakeStackReader(self::healthy());
        $screen = $this->screen($reader);

        $screen->blocks(new ScreenRequest(Snapshots::NOW));
        $screen->blocks(new ScreenRequest(Snapshots::NOW, true));

        self::assertSame(['overview Page', 'overview Fragment'], $reader->calls);
    }

    public function testRefreshForgetsTheWholeStack(): void
    {
        $reader = new FakeStackReader(self::healthy());

        $this->screen($reader)->run('refresh');

        self::assertSame(['refresh all'], $reader->calls);
    }

    public function testTheOverviewIsRememberedForTheBadge(): void
    {
        $this->screen(new FakeStackReader(self::troubled()))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertSame(
            ['at' => Snapshots::NOW, 'critical' => 1, 'warning' => 1, 'components' => ['system' => 'warning', 'php' => 'healthy', 'symfony' => 'critical']],
            $this->summary()->last(),
        );
    }

    public function testTheBadgeCountsTheCriticalAndWarningChecksOfTheLastVisit(): void
    {
        $this->screen(new FakeStackReader(self::troubled()))->blocks(new ScreenRequest(Snapshots::NOW));
        $this->clock->sleep(185);

        self::assertEquals(
            NavBadge::of(1, 1, 'at the last read of the stack, 3 min ago'),
            $this->screen(new FakeStackReader(self::troubled()))->navBadge(),
        );

        $system = Snapshots::system();
        $system['disk']['free'] = 10_000_000_000;
        $system['ram']['available'] = 800_000_000;
        $warnings = self::withNode(Snapshots::stack(Snapshots::of(Component::System, ['system' => $system])));
        $this->screen(new FakeStackReader($warnings))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertEquals(
            NavBadge::of(0, 2, 'at the last read of the stack, just now'),
            $this->screen(new FakeStackReader(self::troubled()))->navBadge(),
        );

        $critical = self::withNode(Snapshots::stack(Snapshots::of(Component::Symfony, ['symfony' => ['debug' => true] + Snapshots::symfony()])));
        $this->screen(new FakeStackReader($critical))->blocks(new ScreenRequest(Snapshots::NOW));
        $this->clock->sleep(42);

        self::assertEquals(
            NavBadge::of(1, 0, 'at the last read of the stack, 42 s ago'),
            $this->screen(new FakeStackReader(self::troubled()))->navBadge(),
        );
    }

    /**
     * @return iterable<string, array{int, int, list<string>}>
     */
    public static function badgeWords(): iterable
    {
        yield '1 critical and 1 warning' => [1, 1, ['1 critical at the last read of the stack, just now', '1 warning at the last read of the stack, just now']];
        yield '2 critical' => [2, 0, ['2 critical at the last read of the stack, just now']];
        yield '1 warning' => [0, 1, ['1 warning at the last read of the stack, just now']];
        yield '3 warnings' => [0, 3, ['3 warnings at the last read of the stack, just now']];
    }

    /**
     * @param list<string> $mentions
     */
    #[DataProvider('badgeWords')]
    public function testTheBadgeSaysEachCountInWords(int $critical, int $warnings, array $mentions): void
    {
        $findings = [];

        for ($i = 0; $i < $critical; ++$i) {
            $findings[] = new Finding('symfony.debug_' . $i, Component::Symfony, null, Severity::Critical, 'Debug', 'Debug in prod');
        }

        for ($i = 0; $i < $warnings; ++$i) {
            $findings[] = new Finding('system.disk_' . $i, Component::System, null, Severity::Warning, 'Disk', 'Disk almost full');
        }

        $this->summary()->remember(self::healthy(), new StackHealth($findings, [
            ['component' => Component::System, 'instance' => null, 'verdict' => Verdict::Warning],
            ['component' => Component::Symfony, 'instance' => null, 'verdict' => Verdict::Critical],
        ]));

        $badge = $this->screen(new FakeStackReader(self::healthy()))->navBadge();

        self::assertNotNull($badge);
        self::assertSame([$critical, $warnings], [$badge->critical, $badge->warning]);
        self::assertSame($mentions, array_column($badge->pills(), 'mention'));
    }

    public function testNoVisitNoBadge(): void
    {
        self::assertNull($this->screen(new FakeStackReader(self::troubled()))->navBadge());
    }

    public function testNothingToCheckNoBadge(): void
    {
        $this->screen(new FakeStackReader(self::healthy()))->blocks(new ScreenRequest(Snapshots::NOW));

        self::assertNotNull($this->summary()->last());
        self::assertNull($this->screen(new FakeStackReader(self::healthy()))->navBadge());
    }

    public function testTheBadgeAsksForNothingButTheSummary(): void
    {
        $this->screen(new FakeStackReader(self::troubled()))->blocks(new ScreenRequest(Snapshots::NOW));
        $this->asked = [];
        $this->pool->reset();

        $badge = $this->screen(new FakeStackReader(self::troubled()))->navBadge();

        self::assertNotNull($badge);
        self::assertSame([StackSummary::class], $this->asked);
        self::assertSame(['getItem' => 1], $this->pool->calls);
    }

    public function testEachComponentHasItsDetailAsASubScreen(): void
    {
        $reader = new FakeStackReader(self::healthy());
        $screen = $this->screen($reader);

        foreach (['system' => 'Server', 'php' => 'PHP', 'symfony' => 'Symfony'] as $id => $label) {
            $child = $screen->child($id);

            self::assertInstanceOf(ComponentScreen::class, $child);
            self::assertSame($id, $child->id());
            self::assertSame($label, $child->label());
        }

        foreach (['mysql', 'overview', 'stack', 'php-fpm'] as $id) {
            self::assertNull($screen->child($id), $id);
        }

        self::assertSame([], $reader->calls);
        self::assertSame([], $this->asked);
    }

    public function testAVisitThenItsBadgeCostNoCacheReadForTheBadge(): void
    {
        $screen = $this->screen(new FakeStackReader(self::troubled()));
        $screen->blocks(new ScreenRequest(Snapshots::NOW));
        $this->pool->reset();

        self::assertNotNull($screen->navBadge());
        self::assertSame(0, $this->pool->roundTrips());
    }

    /**
     * Server, PHP and Symfony read; only an Info check on PHP-FPM.
     */
    private static function healthy(): StackState
    {
        return self::withNode(Snapshots::stack(
            Snapshots::of(Component::System, ['system' => Snapshots::system()]),
            Snapshots::of(Component::Php, ['php' => Snapshots::php()]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]),
        ));
    }

    /**
     * A disk 90 % full read an hour ago, debug mode in prod, the Info check on PHP-FPM.
     */
    private static function troubled(): StackState
    {
        $system = Snapshots::system();
        $system['disk']['free'] = 10_000_000_000;

        return self::withNode(Snapshots::stack(
            Snapshots::of(Component::System, ['system' => $system], ['system' => ResultState::Stale]),
            Snapshots::of(Component::Php, ['php' => Snapshots::php()]),
            Snapshots::of(Component::Symfony, ['symfony' => ['debug' => true] + Snapshots::symfony()]),
        ));
    }

    /**
     * PHP read, the Flex recipes of Symfony still read.
     */
    private static function reading(): StackState
    {
        $php = Snapshots::php();
        unset($php['fpm']);

        return self::withNode(Snapshots::stack(
            Snapshots::of(Component::Php, ['php' => $php]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]),
        ));
    }

    private static function postgresql(string $name, string $server, bool $read): InstanceState
    {
        $snapshot = $read ? Snapshots::of(Component::Postgresql, ['postgresql' => DatabasePayloads::postgresqlActivity(), 'postgresql.settings' => DatabasePayloads::postgresqlSettings()]) : null;

        return new InstanceState($name, $name, null, $snapshot, new Server($server, $server));
    }

    private static function withNode(StackState $state): StackState
    {
        return new StackState('web-1', $state->readAt, $state->cache, $state->components, $state->notDetected, $state->error);
    }

    private function summary(): StackSummary
    {
        return new StackSummary(new ServiceLocator(['cache' => fn(): CountingCachePool => $this->pool]), new WebNode('web-1'), $this->clock);
    }

    /**
     * @param list<string> $ignored
     */
    private function tiles(StackState $state, array $ignored = []): ComponentTiles
    {
        $blocks = $this->screen(new FakeStackReader($state), ignored: $ignored)->blocks(new ScreenRequest(Snapshots::NOW));
        $block = end($blocks);

        self::assertNotFalse($block);
        self::assertSame(Block::COMPONENT_TILES, $block->type);
        self::assertInstanceOf(ComponentTiles::class, $block->content);

        return $block->content;
    }

    /**
     * @return list<array{string, string, string, string, ?string}> the id, the word, the tone, the title and the cause of each line
     */
    private static function lines(ComponentTile $tile): array
    {
        return array_map(static fn(ComponentLine $line): array => [$line->id, $line->word, $line->tone, $line->title, $line->cause], $tile->lines);
    }

    /**
     * @param array<string, \Closure(): object> $details added to those of Server, PHP and Symfony
     * @param list<string>                      $ignored
     */
    private function screen(StackReaderInterface $reader, array $details = [], array $ignored = []): StackScreen
    {
        $summary = $this->summary();
        $services = [
            StackReaderInterface::class => static fn(): StackReaderInterface => $reader,
            StackChecks::class => fn(): StackChecks => new StackChecks($ignored, false, $this->clock),
            StackSummary::class => static fn(): StackSummary => $summary,
        ];

        return new StackScreen(new ServiceLocator(array_map(fn(\Closure $factory): \Closure => function () use ($factory): object {
            $service = $factory();
            $this->asked[] = $service instanceof StackReaderInterface ? StackReaderInterface::class : $service::class;

            return $service;
        }, $services)), new CardBuilder($this->clock), $this->clock, new ServiceLocator([
            'system' => fn(): ServerDetail => new ServerDetail(new StackChecks($ignored, false, $this->clock)),
            'php' => fn(): PhpDetail => new PhpDetail(new StackChecks($ignored, false, $this->clock)),
            'symfony' => fn(): SymfonyDetail => new SymfonyDetail(new StackChecks($ignored, false, $this->clock)),
            ...$details,
        ]));
    }
}
