<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use Jmonitor\JmonitorBundle\Dashboard\BlockScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedCommandsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Page;
use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\Release\Releases;
use Jmonitor\JmonitorBundle\Dashboard\ScreenBuilder;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewSettings;
use Jmonitor\JmonitorBundle\Dashboard\Screen\RequestsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Section\CommandsSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\MessagesSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\Section\TasksSection;
use Jmonitor\JmonitorBundle\Dashboard\StorageScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentPill;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\TallyFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimelines;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;
use Jmonitor\JmonitorBundle\Tests\Fixtures\Release\FakeReleaseSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ScreenBuilderTest extends TestCase
{
    private const SERVER_ERRORS = Metric::REQUEST_STATUS_PREFIX . '5xx';

    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->paths);
    }

    public function testInvalidParametersFallBackToTheDefaultsOfTheScreen(): void
    {
        $screen = $this->screen(rows: 1);
        $page = $this->builder()->create($screen, 'abc', 'x', 'sideways');

        static::assertSame(Period::OneHour, $page->period);
        static::assertSame('count', $page->sort);
        static::assertSame('desc', $page->direction);
        static::assertSame([[Period::OneHour, 1800000000, 'count', 'desc']], $screen->builds);
    }

    public function testAnUnknownSortFallsBackToTheFirstSortAndItsDirection(): void
    {
        $builder = $this->builder();

        $page = $builder->create($this->screen(rows: 1), '6h', 'nope', 'asc');
        static::assertSame(Period::SixHours, $page->period);
        static::assertSame('count', $page->sort);
        static::assertSame('desc', $page->direction);

        $page = $builder->create($this->screen(rows: 1), null, 'name', null);
        static::assertSame('name', $page->sort);
        static::assertSame('asc', $page->direction);

        $page = $builder->create($this->screen(rows: 1), null, 'max', 'asc');
        static::assertSame('max', $page->sort);
        static::assertSame('asc', $page->direction);
    }

    public function testAScreenCanShowAnotherColumnThanItsDefaultSortWhichNoLinkCarries(): void
    {
        $screen = new StubScreen('stub', view: static fn(): ScreenView => new ScreenView([new Table('stub', 'Stub', [new Column('name', 'Name')], [new Row('h', ['name' => new Cell('a')])])], sort: 'max'));

        $default = $this->builder()->create($screen, null, null, null);
        static::assertSame(['max', 'desc', []], [$default->sort, $default->direction, $default->sortQuery()]);
        static::assertSame('count', $screen->builds[0][2], 'it is read with its default sort');

        $chosen = $this->builder()->create($screen, null, 'name', 'asc');
        static::assertSame(['name', 'asc', ['sort' => 'name', 'dir' => 'asc']], [$chosen->sort, $chosen->direction, $chosen->sortQuery()]);
    }

    public function testDirectionFor(): void
    {
        $page = $this->builder()->create($this->screen(rows: 1), null, 'count', 'desc');

        static::assertSame('asc', $page->directionFor('count'));
        static::assertSame('asc', $page->directionFor('name'));
        static::assertSame('desc', $page->directionFor('max'));
        static::assertSame('desc', $this->builder()->create($this->screen(rows: 1), null, 'name', 'asc')->directionFor('name'));
    }

    public function testStates(): void
    {
        $reader = $this->reader();

        static::assertSame('storage_error', $this->builder($reader)->create($this->screen(rows: 1), null, null, null, true)->state());
        static::assertSame('no_connection', $this->builder(null)->create($this->screen(rows: 1), null, null, null)->state());
        static::assertSame('recording_disabled', $this->builder($reader, false)->create($this->screen(rows: 0), null, null, null)->state());
        static::assertSame('ready', $this->builder($reader, false)->create($this->screen(rows: 1), null, null, null)->state());
        static::assertSame('empty', $this->builder($reader)->create($this->screen(rows: 0), null, null, null)->state());

        $ready = $this->builder($reader)->create($this->screen(rows: 2), '6h', null, null);
        static::assertSame('ready', $ready->state());
        static::assertSame(Period::SixHours, $ready->period);
        $table = $ready->blocks[0]->content;
        static::assertInstanceOf(Table::class, $table);
        static::assertCount(2, $table->rows);
    }

    public function testAFailingReadIsLoggedAndShownAsAStorageError(): void
    {
        $logger = $this->logger();
        $screen = new StubScreen(view: static fn(ReaderInterface $reader): ScreenView => throw new \RuntimeException('Storage is down'));

        $page = (new ScreenBuilder($this->reader(), true, new MockClock('@1800000000'), logger: $logger))->create($screen, null, null, null);

        static::assertSame('storage_error', $page->state());
        static::assertEquals([Block::unavailable(Block::TABLE, BlockState::StorageError)], $page->blocks);
        static::assertSame(['error JMonitor could not read its data: Storage is down'], $logger->messages);
    }

    public function testAnEmptyScreenSaysWhenTheBufferDirectoryIsUnusable(): void
    {
        $file = $this->path();
        touch($file);
        $unusable = new BufferDirectory($file, 'test');
        $directory = $this->path();
        mkdir($directory);
        $usable = new BufferDirectory($directory, 'test');

        static::assertSame('buffer_unavailable', $this->builder(bufferDirectory: $unusable)->create($this->screen(rows: 0), null, null, null)->state());
        static::assertSame('ready', $this->builder(bufferDirectory: $unusable)->create($this->screen(rows: 1), null, null, null)->state());
        static::assertSame('recording_disabled', $this->builder(recordingEnabled: false, bufferDirectory: $unusable)->create($this->screen(rows: 0), null, null, null)->state());
        static::assertSame('empty', $this->builder(bufferDirectory: $usable)->create($this->screen(rows: 0), null, null, null)->state());
    }

    public function testThePageCarriesTheScreenAndItsView(): void
    {
        $screen = $this->screen(rows: 1);
        $page = $this->builder()->create($screen, null, null, null);

        static::assertInstanceOf(Page::class, $page);
        static::assertSame($screen, $page->screen);
        static::assertSame($screen->sorts(), $page->sorts);
        static::assertCount(1, $page->blocks);
        static::assertTrue((new ScreenView())->isEmpty());
        static::assertTrue((new ScreenView(tables: [new Table('t', 'T', [], [])]))->isEmpty());
    }

    public function testAReadyStorageScreenIsOneBlockPerTable(): void
    {
        $first = $this->table(rows: 1);
        $second = $this->table(rows: 0);
        $screen = new StubScreen(view: static fn(ReaderInterface $reader): ScreenView => new ScreenView([$first, $second]));

        $page = $this->builder()->create($screen, null, null, null);

        static::assertSame([Block::TABLE, Block::TABLE], array_map(static fn(Block $block): string => $block->type, $page->blocks));
        static::assertSame([BlockState::Ready, BlockState::Ready], array_map(static fn(Block $block): BlockState => $block->state, $page->blocks));
        static::assertSame([$first, $second], array_map(static fn(Block $block): mixed => $block->content, $page->blocks));
    }

    public function testAStorageScreenThatIsNotReadyIsOneBlockWithTheEmptyTexts(): void
    {
        $page = $this->builder()->create($this->screen(rows: 0), null, null, null);

        static::assertCount(1, $page->blocks);
        $block = $page->blocks[0];
        static::assertSame([Block::TABLE, BlockState::Empty, null, 'Nothing yet', 'No stub recorded yet.'], [$block->type, $block->state, $block->content, $block->title, $block->text]);

        $block = $this->builder(null)->create($this->screen(rows: 0), null, null, null)->blocks[0];
        static::assertSame([BlockState::NoConnection, '', ''], [$block->state, $block->title, $block->text]);
    }

    public function testABlockScreenShowsItsBlocksWithoutReaderNorPeriod(): void
    {
        $blocks = [Block::tiles([new Tile('Hits', '12')]), Block::unavailable(Block::TABLE, BlockState::Empty, 'Nothing', 'Not yet.')];
        $screen = new StubBlockScreen(blocks: $blocks);

        $page = $this->builder(null)->create($screen, '6h', 'name', 'asc');

        static::assertSame($blocks, $page->blocks);
        static::assertSame('mixed', $page->state());
        static::assertNull($page->period);
        static::assertSame([], $page->sorts);
        static::assertSame(['', ''], [$page->sort, $page->direction]);
        static::assertEquals([new ScreenRequest(1800000000, period: Period::SixHours)], $screen->requests);
    }

    public function testABlockScreenThatThrowsIsLoggedAndShownAsOneErrorBlock(): void
    {
        $logger = $this->logger();
        $screen = new StubBlockScreen(blocks: new \RuntimeException('Probe failed'));

        $page = (new ScreenBuilder(null, true, new MockClock('@1800000000'), logger: $logger))->create($screen, null, null, null);

        static::assertSame('error', $page->state());
        static::assertEquals([Block::unavailable(Block::TABLE, BlockState::Error)], $page->blocks);
        static::assertSame(['error JMonitor could not display the "probe" screen: Probe failed'], $logger->messages);
    }

    public function testAScreenOfBothKindsShowsItsOwnBlocksFirst(): void
    {
        $own = Block::unavailable(Block::TILES, BlockState::Empty, 'Nothing', 'Not yet.');
        $screen = new class ($this->screen(rows: 1), new StubBlockScreen(blocks: [$own])) implements StorageScreenInterface, BlockScreenInterface {
            public function __construct(
                private readonly StubScreen $storage,
                private readonly StubBlockScreen $blocks,
            ) {}

            public function id(): string
            {
                return 'both';
            }

            public function label(): string
            {
                return 'Both';
            }

            public function heading(): string
            {
                return 'Both kinds';
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function sorts(): array
            {
                return $this->storage->sorts();
            }

            public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction): ScreenView
            {
                return $this->storage->build($reader, $period, $now, $sort, $direction);
            }

            public function blocks(ScreenRequest $request): array
            {
                return $this->blocks->blocks($request);
            }
        };

        $page = $this->builder()->create($screen, '6h', null, null);

        static::assertSame([Block::TILES, Block::TABLE], array_map(static fn(Block $block): string => $block->type, $page->blocks));
        static::assertSame($own, $page->blocks[0]);
        static::assertSame('mixed', $page->state());
        static::assertSame(Period::SixHours, $page->period);
        static::assertSame(['count', 'desc'], [$page->sort, $page->direction]);
    }

    public function testACardSetAloneStandsOverTheTablesAndLeavesTheTilesAsTheyAre(): void
    {
        $tiles = [new Tile('Users', '12')];
        $card = new DetailCard('users-presence', 'Signed-in users');
        $table = $this->table(rows: 1);
        $view = new ScreenView([$table], tiles: $tiles, detail: [$card]);

        $page = $this->builder()->create(new StubScreen(view: static fn(ReaderInterface $reader): ScreenView => $view), null, null, null);

        static::assertFalse($view->hasCards());
        static::assertSame([Block::TILES, Block::DETAIL_ROW, Block::TABLE], self::types($page->blocks));
        static::assertInstanceOf(DetailRow::class, $page->blocks[1]->content);
        static::assertSame([$card], $page->blocks[1]->content->items);
        static::assertTrue((new ScreenView([$table], tiles: $tiles, detail: [new DetailRow([$card])]))->hasCards());
    }

    public function testTilesComeBeforeTheTables(): void
    {
        $tiles = [new Tile('Requests', '12'), new Tile('Average', '7 ms')];
        $first = $this->table(rows: 1);
        $view = static fn(ScreenView $view): StubScreen => new StubScreen(view: static fn(ReaderInterface $reader): ScreenView => $view);

        $page = $this->builder()->create($view(new ScreenView([$first], tiles: $tiles)), null, null, null);

        static::assertSame([Block::TILES, Block::TABLE], self::types($page->blocks));
        static::assertSame([$tiles, $first], array_map(static fn(Block $block): mixed => $block->content, $page->blocks));
        static::assertSame([Block::TABLE], self::types($this->builder()->create($view(new ScreenView([$first])), null, null, null)->blocks), 'A view without tiles is its tables alone.');
    }

    public function testAnEmptyScreenWithTilesShowsItsTilesAlone(): void
    {
        $tiles = [new Tile('Exceptions', '0'), new Tile('Last one', Tile::NO_VALUE)];
        $screen = new StubScreen(view: fn(ReaderInterface $reader): ScreenView => new ScreenView([$this->table(rows: 0)], tiles: $tiles));

        $page = $this->builder()->create($screen, null, null, null);

        static::assertSame(['tiles ready'], self::shape($page));
        static::assertSame($tiles, $page->blocks[0]->content);
        static::assertSame('ready', $page->state());
        static::assertFalse($page->showsTable('stubs'));
    }

    public function testAnEmptyScreenWithoutTilesShowsTheTextItsViewCarries(): void
    {
        $empty = ['title' => 'Waiting for stubs', 'text' => 'Stubs show up here.'];
        $page = $this->builder()->create(new StubScreen(view: fn(ReaderInterface $reader): ScreenView => new ScreenView([$this->table(rows: 0)], emptyState: $empty)), null, null, null);

        static::assertSame(['table empty'], self::shape($page));
        static::assertSame(['Waiting for stubs', 'Stubs show up here.'], [$page->blocks[0]->title, $page->blocks[0]->text]);
        static::assertSame([['tiles ready'], 'ready'], [self::shape($page = $this->builder()->create(new StubScreen(view: fn(ReaderInterface $reader): ScreenView => new ScreenView([$this->table(rows: 0)], emptyState: $empty, tiles: [new Tile('Stubs', '0')])), null, null, null)), $page->state()]);
    }

    public function testAnIdleScreenKeepsItsTableButForACauseOfThePage(): void
    {
        $screen = new StubScreen(view: fn(ReaderInterface $reader): ScreenView => new ScreenView([$this->table(rows: 2)], tiles: [new Tile('Stubs', '0')], idle: true));

        static::assertSame(['tiles ready', 'table ready'], self::shape($this->builder()->create($screen, null, null, null)));
        static::assertSame(['table recording_disabled'], self::shape($this->builder(recordingEnabled: false)->create($screen, null, null, null)));
    }

    public function testAnEmptyScreenWithoutTilesNorTextShowsNoBlock(): void
    {
        $page = $this->builder()->create(new StubScreen(view: fn(ReaderInterface $reader): ScreenView => new ScreenView([$this->table(rows: 0)])), null, null, null);

        static::assertSame([], $page->blocks);
        static::assertSame('ready', $page->state());
        static::assertSame(['table recording_disabled'], self::shape($this->builder(recordingEnabled: false)->create(new StubScreen(view: fn(ReaderInterface $reader): ScreenView => new ScreenView([$this->table(rows: 0)])), null, null, null)));
    }

    public function testACauseOfThePageLeavesOutTheTilesOfAnEmptyScreen(): void
    {
        $file = $this->path();
        touch($file);
        $screen = fn(): StubScreen => new StubScreen(view: fn(ReaderInterface $reader): ScreenView => new ScreenView([$this->table(rows: 0)], tiles: [new Tile('Exceptions', '0')]));
        $throwing = new StubScreen(view: static fn(ReaderInterface $reader): ScreenView => throw new \RuntimeException('Storage is down'));

        foreach ([
            'recording off' => [$this->builder(recordingEnabled: false)->create($screen(), null, null, null), 'table recording_disabled'],
            'unusable buffer directory' => [$this->builder(bufferDirectory: new BufferDirectory($file, 'test'))->create($screen(), null, null, null), 'table buffer_unavailable'],
            'no connection' => [$this->builder(null)->create($screen(), null, null, null), 'table no_connection'],
            'failed flush' => [$this->builder()->create($screen(), null, null, null, true), 'table storage_error'],
            'read that throws' => [(new ScreenBuilder($this->reader(), true, new MockClock('@1800000000'), logger: $this->logger()))->create($throwing, null, null, null), 'table storage_error'],
        ] as $case => [$page, $shape]) {
            static::assertSame([$shape], self::shape($page), $case);
            static::assertSame(['', ''], [$page->blocks[0]->title, $page->blocks[0]->text], $case);
        }
    }

    public function testAScreenWithTilesAndRowsShowsItsTilesThenItsTable(): void
    {
        $tiles = [new Tile('Exceptions', '2', series: new Series([0, 2], 0, 60))];
        $table = $this->table(rows: 1);

        $page = $this->builder()->create(new StubScreen(view: static fn(ReaderInterface $reader): ScreenView => new ScreenView([$table], tiles: $tiles)), null, null, null);

        static::assertSame(['tiles ready', 'table ready'], self::shape($page));
        static::assertSame([$tiles, $table], array_map(static fn(Block $block): mixed => $block->content, $page->blocks));
    }

    public function testTheScreenRequestSaysWhenItIsAFollowUp(): void
    {
        $screen = new StubBlockScreen();
        $builder = $this->builder(null);

        $builder->create($screen, null, null, null);
        $builder->create($screen, null, null, null, false, true);

        static::assertEquals([new ScreenRequest(1800000000), new ScreenRequest(1800000000, true)], $screen->requests);
        static::assertSame([false, true], array_map(static fn(ScreenRequest $request): bool => $request->fragment, $screen->requests));
    }

    public function testAPageIsReadingWhileOneOfItsBlocksIs(): void
    {
        $tiles = Block::tiles([new Tile('Hits', '12')]);

        static::assertFalse($this->builder(null)->create(new StubBlockScreen(blocks: [$tiles]), null, null, null)->isReading());
        static::assertTrue($this->builder(null)->create(new StubBlockScreen(blocks: [$tiles, $tiles->withReading()]), null, null, null)->isReading());
    }

    public function testAComposedScreenShowsEachAvailableSectionInOrder(): void
    {
        $first = $this->section('first', rows: 2);
        $second = $this->section('second', rows: 1);

        $page = $this->builder()->create(self::composed($first, $second), '6h', null, null);

        static::assertSame(['section first', 'section second'], self::shape($page));
        static::assertSame('ready', $page->state());
        static::assertSame(Period::SixHours, $page->period);
        static::assertSame(['', '', []], [$page->sort, $page->direction, $page->sorts]);
        $section = self::sectionOf($page, 'first');
        static::assertSame('First', $section->title);
        static::assertSame([Block::TABLE], self::types($section->blocks));
        static::assertSame([[Period::SixHours, 1800000000, 'count', 'desc']], $first->builds);
        static::assertSame([[Period::SixHours, 1800000000, 'count', 'desc']], $second->builds);
        static::assertSame(Period::OneHour, $this->builder()->create(self::composed($first), 'abc', null, null)->period);
    }

    public function testAnUnavailableSectionIsLeftOut(): void
    {
        $hidden = $this->section('hidden', rows: 1, available: false);

        $page = $this->builder()->create(self::composed($this->section('first', rows: 1), $hidden, $this->section('last', rows: 1)), null, null, null);

        static::assertSame(['section first', 'section last'], self::shape($page));
        static::assertSame([], $hidden->builds);
    }

    public function testAnEmptySectionWithoutTilesIsLeftOut(): void
    {
        $page = $this->builder()->create(self::composed($this->section('first', rows: 1), $this->section('quiet', rows: 0), $this->section('last', rows: 1)), '6h', null, null);

        static::assertSame(['section first', 'section last'], self::shape($page));
        static::assertSame('ready', $page->state());
        static::assertSame([Block::TABLE], self::types(self::sectionOf($page, 'last')->blocks));
    }

    public function testASectionKeepsItsOwnBlocksAboveItsFigures(): void
    {
        $notice = Block::notice(new Notice('info', 'Own'));
        $full = new StubSourceSection($this->section('full', rows: 1), [$notice]);
        $quiet = new StubSourceSection($this->section('quiet', rows: 0), [$notice]);

        $page = $this->builder()->create(self::composed($full, $quiet), null, null, null, false, true, 'reports');

        static::assertSame([Block::NOTICE, Block::TABLE], self::types(self::sectionOf($page, 'full')->blocks));
        static::assertSame($notice, self::sectionOf($page, 'full')->blocks[0]);
        static::assertSame([$notice], self::sectionOf($page, 'quiet')->blocks);
        static::assertEquals([new ScreenRequest(1800000000, true, 'reports')], $full->requests);
        static::assertSame(['connection' => 'reports'], $page->query);
        static::assertSame([], $this->builder()->create(self::composed($full), null, null, null)->query);
    }

    public function testWithoutAConnectionTheStateIsToldOnceAndOwnBlocksStay(): void
    {
        $notice = Block::notice(new Notice('info', 'Own'));
        $plain = $this->section('plain', rows: 1);
        $own = new StubSourceSection($this->section('own', rows: 1), [$notice]);
        $none = new StubSourceSection($this->section('none', rows: 1));

        $page = $this->builder(null)->create(self::composed($plain, $own, $none), null, null, null);

        static::assertSame(['table no_connection', 'section own'], self::shape($page));
        static::assertEquals(Block::unavailable(Block::TABLE, BlockState::NoConnection), $page->blocks[0]);
        static::assertSame([$notice], self::sectionOf($page, 'own')->blocks);
        static::assertSame([], $plain->builds);
        static::assertSame([], $own->section->builds);
        static::assertSame('no_connection', $this->builder(null)->create(self::composed($plain), null, null, null)->state());
    }

    public function testAFailedFlushIsToldOnce(): void
    {
        $reader = new FixedReader();
        $notice = Block::notice(new Notice('info', 'Own'));
        $plain = $this->section('plain', rows: 1);

        $page = $this->builder($reader)->create(self::composed($plain, new StubSourceSection($this->section('own', rows: 1), [$notice]), $this->section('other', rows: 1)), null, null, null, true);

        static::assertSame(['table storage_error', 'section own'], self::shape($page));
        static::assertSame([$notice], self::sectionOf($page, 'own')->blocks);
        static::assertSame([], $reader->queries);
        static::assertSame([], $plain->builds);
    }

    public function testAReadThatThrowsStopsTheNextOnes(): void
    {
        $reader = new FixedReader(static fn(): Report => throw new \RuntimeException('Storage is down'));
        $logger = $this->logger();
        $notice = Block::notice(new Notice('info', 'Own'));
        $first = $this->section('first', rows: 1);
        $second = $this->section('second', rows: 1);
        $own = new StubSourceSection($this->section('own', rows: 1), [$notice]);

        $page = (new ScreenBuilder($reader, true, new MockClock('@1800000000'), logger: $logger))->create(self::composed($first, $second, $own), null, null, null);

        static::assertCount(1, $reader->queries);
        static::assertCount(1, $first->builds);
        static::assertSame([], $second->builds);
        static::assertSame([], $own->section->builds);
        static::assertSame(['table storage_error', 'section own'], self::shape($page));
        static::assertSame([$notice], self::sectionOf($page, 'own')->blocks);
        static::assertSame(['error JMonitor could not read its data: Storage is down'], $logger->messages);
    }

    public function testAReadThatThrowsTakesTheFiguresOfTheSectionsAlreadyRead(): void
    {
        $reads = 0;
        $reader = new FixedReader(static function () use (&$reads): Report {
            if (++$reads === 2) {
                throw new \RuntimeException('Storage is down');
            }

            return new Report();
        });
        $notice = Block::notice(new Notice('info', 'Own'));
        $first = new StubSourceSection($this->section('first', rows: 1), [$notice]);

        $page = (new ScreenBuilder($reader, true, new MockClock('@1800000000'), logger: $this->logger()))->create(self::composed($first, $this->section('second', rows: 1), $this->section('third', rows: 1)), null, null, null);

        static::assertCount(1, $first->section->builds);
        static::assertCount(2, $reader->queries);
        static::assertSame(['table storage_error', 'section first'], self::shape($page));
        static::assertSame([$notice], self::sectionOf($page, 'first')->blocks);
    }

    public function testRecordingOffIsToldOnceWhenEverySectionIsEmpty(): void
    {
        $notice = Block::notice(new Notice('info', 'Own'));

        $page = $this->builder(recordingEnabled: false)->create(self::composed($this->section('first', rows: 0), new StubSourceSection($this->section('own', rows: 0), [$notice]), $this->section('last', rows: 0)), null, null, null);

        static::assertSame(['table recording_disabled', 'section own'], self::shape($page));
        static::assertSame([$notice], self::sectionOf($page, 'own')->blocks);
    }

    public function testAnUnusableBufferDirectoryIsToldOnceWhenEverySectionIsEmpty(): void
    {
        $file = $this->path();
        touch($file);
        $unusable = new BufferDirectory($file, 'test');
        $notice = Block::notice(new Notice('info', 'Own'));
        $screen = self::composed($this->section('first', rows: 0), new StubSourceSection($this->section('own', rows: 0), [$notice]));

        $page = $this->builder(bufferDirectory: $unusable)->create($screen, null, null, null);

        static::assertSame(['table buffer_unavailable', 'section own'], self::shape($page));
        static::assertSame([$notice], self::sectionOf($page, 'own')->blocks);
        static::assertSame(['table recording_disabled', 'section own'], self::shape($this->builder(recordingEnabled: false, bufferDirectory: $unusable)->create($screen, null, null, null)));
    }

    public function testRecordingOffSaysNothingWhenEverySectionHoldsFigures(): void
    {
        $page = $this->builder(recordingEnabled: false)->create(self::composed($this->section('first', rows: 1), $this->section('last', rows: 2)), null, null, null);

        static::assertSame(['section first', 'section last'], self::shape($page));
        static::assertSame('ready', $page->state());
        static::assertSame([Block::TABLE], self::types(self::sectionOf($page, 'last')->blocks));
    }

    public function testRecordingOffStillShowsWhatThePeriodHolds(): void
    {
        $notice = Block::notice(new Notice('info', 'Own'));

        $page = $this->builder(recordingEnabled: false)->create(self::composed($this->section('full', rows: 1), $this->section('quiet', rows: 0), new StubSourceSection($this->section('own', rows: 0), [$notice])), null, null, null);

        static::assertSame(['table recording_disabled', 'section full', 'section own'], self::shape($page));
        static::assertSame([Block::TABLE], self::types(self::sectionOf($page, 'full')->blocks));
        static::assertSame([$notice], self::sectionOf($page, 'own')->blocks);
    }

    public function testAnUnusableBufferDirectorySaysNothingWhenEverySectionHoldsFigures(): void
    {
        $file = $this->path();
        touch($file);

        $page = $this->builder(bufferDirectory: new BufferDirectory($file, 'test'))->create(self::composed($this->section('first', rows: 1), $this->section('last', rows: 2)), null, null, null);

        static::assertSame(['section first', 'section last'], self::shape($page));
        static::assertSame('ready', $page->state());
    }

    public function testAnUnusableBufferDirectoryStillShowsWhatThePeriodHolds(): void
    {
        $file = $this->path();
        touch($file);
        $unusable = new BufferDirectory($file, 'test');
        $notice = Block::notice(new Notice('info', 'Own'));
        $screen = self::composed($this->section('full', rows: 1), $this->section('quiet', rows: 0), new StubSourceSection($this->section('own', rows: 0), [$notice]));

        $page = $this->builder(bufferDirectory: $unusable)->create($screen, null, null, null);

        static::assertSame(['table buffer_unavailable', 'section full', 'section own'], self::shape($page));
        static::assertSame([Block::TABLE], self::types(self::sectionOf($page, 'full')->blocks));
        static::assertSame([$notice], self::sectionOf($page, 'own')->blocks);
        static::assertSame(['table recording_disabled', 'section full', 'section own'], self::shape($this->builder(recordingEnabled: false, bufferDirectory: $unusable)->create($screen, null, null, null)));
    }

    public function testTheChosenSortOnlySortsItsSection(): void
    {
        $first = $this->section('first', rows: 1);
        $second = $this->section('second', rows: 1, sorts: ['count' => 'desc', 'name' => 'asc', 'max' => 'desc']);
        $screen = self::composed($first, $second);

        $page = $this->builder()->create($screen, null, 'second.name', null);

        static::assertSame(['second.name', 'asc'], [$page->sort, $page->direction]);
        static::assertSame([[Period::OneHour, 1800000000, 'count', 'desc']], $first->builds);
        static::assertSame([[Period::OneHour, 1800000000, 'name', 'asc']], $second->builds);
        static::assertSame(['count', 'desc', ['count' => 'desc', 'name' => 'asc']], [self::sectionOf($page, 'first')->sort, self::sectionOf($page, 'first')->direction, self::sectionOf($page, 'first')->sorts]);
        static::assertSame(['name', 'asc'], [self::sectionOf($page, 'second')->sort, self::sectionOf($page, 'second')->direction]);
        static::assertSame('desc', self::sectionOf($page, 'second')->directionFor('name'));
        static::assertSame('desc', self::sectionOf($page, 'second')->directionFor('max'));
        static::assertSame('asc', self::sectionOf($page, 'first')->directionFor('count'));
        static::assertSame('asc', self::sectionOf($page, 'first')->directionFor('name'));

        $page = $this->builder()->create($screen, null, 'second.max', 'asc');
        static::assertSame(['second.max', 'asc'], [$page->sort, $page->direction]);

        $page = $this->builder()->create($screen, null, 'second.name', 'sideways');
        static::assertSame(['second.name', 'asc'], [$page->sort, $page->direction]);
        static::assertSame(['count', 'desc'], [self::sectionOf($page, 'first')->sort, self::sectionOf($page, 'first')->direction]);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function unknownSorts(): iterable
    {
        yield 'not given' => [null];
        yield 'empty' => [''];
        yield 'a section without column' => ['commands.'];
        yield 'a section alone' => ['commands'];
        yield 'a column without section' => ['.runs'];
        yield 'an unknown section' => ['x.y'];
        yield 'an unavailable section' => ['hidden.runs'];
        yield 'a column of another section' => ['commands.handled'];
        yield 'a column of a section with a suffix' => ['commands.runs.x'];
        yield 'a section in upper case' => ['Commands.runs'];
    }

    #[DataProvider('unknownSorts')]
    public function testAnUnknownSortChoosesNothing(?string $sort): void
    {
        $messages = $this->section('messages', rows: 1, sorts: ['handled' => 'desc', 'name' => 'asc']);
        $commands = $this->section('commands', rows: 1, sorts: ['runs' => 'desc', 'name' => 'asc']);
        $hidden = $this->section('hidden', rows: 1, available: false, sorts: ['runs' => 'desc']);

        $page = $this->builder()->create(self::composed($messages, $commands, $hidden), null, $sort, 'asc');

        static::assertSame(['', ''], [$page->sort, $page->direction]);
        static::assertSame([[Period::OneHour, 1800000000, 'handled', 'desc']], $messages->builds);
        static::assertSame([[Period::OneHour, 1800000000, 'runs', 'desc']], $commands->builds);
        static::assertSame(['runs', 'desc'], [self::sectionOf($page, 'commands')->sort, self::sectionOf($page, 'commands')->direction]);
    }

    public function testAnOwnBlockThatThrowsOnlyBreaksItsSection(): void
    {
        $logger = $this->logger();
        $notice = Block::notice(new Notice('info', 'Own'));
        $screen = self::composed(new StubSourceSection($this->section('broken', rows: 1), new \RuntimeException('Queues failed')), new StubSourceSection($this->section('other', rows: 1), [$notice]));

        $page = (new ScreenBuilder($this->reader(), true, new MockClock('@1800000000'), logger: $logger))->create($screen, null, null, null);

        static::assertSame(['section broken', 'section other'], self::shape($page));
        static::assertSame([Block::TABLE, Block::TABLE], self::types(self::sectionOf($page, 'broken')->blocks));
        static::assertEquals(Block::unavailable(Block::TABLE, BlockState::Error), self::sectionOf($page, 'broken')->blocks[0]);
        static::assertSame([Block::NOTICE, Block::TABLE], self::types(self::sectionOf($page, 'other')->blocks));
        static::assertSame(['error JMonitor could not display the "broken" section: Queues failed'], $logger->messages);

        $page = (new ScreenBuilder(null, true, new MockClock('@1800000000')))->create($screen, null, null, null);

        static::assertSame(['table no_connection', 'section broken', 'section other'], self::shape($page));
        static::assertEquals([Block::unavailable(Block::TABLE, BlockState::Error)], self::sectionOf($page, 'broken')->blocks);
    }

    public function testAReadingOwnBlockMarksThePage(): void
    {
        $reading = new StubSourceSection($this->section('queues', rows: 0), [Block::tally(new Tally('Queues', status: 'Counting…'))->withReading()]);
        $screen = self::composed($this->section('first', rows: 1), $reading);

        $page = $this->builder()->create($screen, null, null, null);

        static::assertTrue($page->isReading());
        static::assertSame([false, true], array_map(static fn(Block $block): bool => $block->reading, $page->blocks));
        static::assertTrue($this->builder(null)->create($screen, null, null, null)->isReading());
        static::assertFalse($this->builder()->create(self::composed($this->section('first', rows: 1), $this->section('quiet', rows: 0)), null, null, null)->isReading());
    }

    public function testTheScreensOfOneDisplayShareItsInstantAndItsReads(): void
    {
        $clock = new MockClock('@1800000000');
        $reader = new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);
        $builder = new ScreenBuilder($reader, true, $clock, checks: new ApplicationChecks([new ServerErrorsCheck()]));
        $first = $this->section('first', rows: 1);
        $second = $this->section('second', rows: 1);

        $display = $builder->display();
        $clock->sleep(5);
        $builder->create(self::composed($first), null, null, null, display: $display);
        $builder->create(self::composed($second), null, null, null, display: $display);

        static::assertSame([1800000000, 1800000000], [$first->builds[0][1], $second->builds[0][1]]);
        static::assertCount(1, $reader->totalRequests);

        $builder->create(self::composed($first), null, null, null);

        static::assertSame(1800000005, $first->builds[1][1], 'a screen built alone reads at its own instant');
        static::assertCount(2, $reader->totalRequests);
        static::assertNull((new ScreenBuilder(null, true, $clock))->display()->reader);
    }

    public function testAReadThatThrewStopsTheNextScreensOfItsDisplay(): void
    {
        $reader = new class implements ReaderInterface {
            public int $calls = 0;

            public function read(ReportQuery $query): Report
            {
                ++$this->calls;

                throw new \RuntimeException('Storage is down');
            }

            public function labels(array $keys): array
            {
                return [];
            }

            public function totals(Period $period, int $now, array $metricTypes, array $keyed = []): Totals
            {
                ++$this->calls;

                throw new \RuntimeException('Storage is down');
            }

            public function averages(Period $period, int $now, array $metricTypes, string $key, int $others = 0): array
            {
                return [];
            }

            public function timeline(Period $period, int $now, array $metricTypes): Timeline
            {
                return new Timeline([], 0, 60, 60);
            }

            public function keyTimelines(Period $period, int $now, array $metricTypes, array $hashes = []): KeyTimelines
            {
                return new KeyTimelines([], 0, 60, 60);
            }

            public function keyCounts(Period $period, int $now, string $metricType): Series
            {
                return new Series([], 0, 60);
            }

            public function before(Period $period, int $now, array $metricTypes): ?Totals
            {
                return null;
            }

            public function seenBefore(Period $period, int $now, string $metricType, array $hashes): ?array
            {
                return null;
            }
        };
        $logger = $this->logger();
        $builder = new ScreenBuilder($reader, true, new MockClock('@1800000000'), logger: $logger, checks: new ApplicationChecks([new ServerErrorsCheck()]));
        $second = $this->section('second', rows: 1);

        $display = $builder->display();
        $builder->create(self::composed($this->section('first', rows: 1)), null, null, null, display: $display);
        $page = $builder->create(self::composed($second), null, null, null, display: $display);

        static::assertSame(1, $reader->calls);
        static::assertSame([], $second->builds);
        static::assertSame(['table storage_error'], self::shape($page));
        static::assertSame(['error JMonitor could not read its data: Storage is down'], $logger->messages);
    }

    public function testTheRaisedChecksOfAViewGoToThePage(): void
    {
        $raised = (new ApplicationChecks([new ServerErrorsCheck()]))->raised(new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]), Period::OneHour, 1800000000);
        $table = $this->table(1);

        $page = $this->builder()->create(new StubScreen(view: static fn(): ScreenView => new ScreenView([$table], raised: $raised)), null, null, null);

        static::assertSame($raised, $page->raised);
        static::assertNull($this->builder()->create($this->screen(rows: 1), null, null, null)->raised);
    }

    public function testTheRaisedChecksAreReadOnceAndBeforeTheSections(): void
    {
        $reader = new class implements ReaderInterface {
            /** @var list<string> */
            public array $calls = [];

            public function read(ReportQuery $query): Report
            {
                $this->calls[] = 'read';

                return new Report();
            }

            public function labels(array $keys): array
            {
                return [];
            }

            public function totals(Period $period, int $now, array $metricTypes, array $keyed = []): Totals
            {
                $this->calls[] = 'totals ' . $period->label();

                return new Totals([self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);
            }

            public function averages(Period $period, int $now, array $metricTypes, string $key, int $others = 0): array
            {
                return [];
            }

            public function timeline(Period $period, int $now, array $metricTypes): Timeline
            {
                return new Timeline([], 0, 60, 60);
            }

            public function keyTimelines(Period $period, int $now, array $metricTypes, array $hashes = []): KeyTimelines
            {
                return new KeyTimelines([], 0, 60, 60);
            }

            public function keyCounts(Period $period, int $now, string $metricType): Series
            {
                return new Series([], 0, 60);
            }

            public function before(Period $period, int $now, array $metricTypes): ?Totals
            {
                return null;
            }

            public function seenBefore(Period $period, int $now, string $metricType, array $hashes): ?array
            {
                return null;
            }

            private const SERVER_ERRORS = Metric::REQUEST_STATUS_PREFIX . '5xx';
        };
        $first = $this->section('first', rows: 1);
        $second = $this->section('second', rows: 1);
        $builder = new ScreenBuilder($reader, true, new MockClock('@1800000000'), checks: new ApplicationChecks([new ServerErrorsCheck()]));

        $page = $builder->create(self::composed($first, $second), '6h', null, null);

        static::assertSame(['totals 6h', 'read', 'read'], $reader->calls);
        static::assertNotNull($page->raised);
        static::assertTrue($page->raised->has('requests.server_errors'));
        static::assertSame([$page->raised], $first->raised);
        static::assertSame([$page->raised], $second->raised);
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function readFailures(): iterable
    {
        yield 'exception' => [new \RuntimeException('Storage is down')];
        yield 'error' => [new \TypeError('Storage is down')];
    }

    #[DataProvider('readFailures')]
    public function testATotalsReadThatThrowsStopsTheSections(\Throwable $failure): void
    {
        $reader = new FixedReader(totals: []);
        $failing = new class ($reader, $failure) implements ReaderInterface {
            public function __construct(
                public readonly FixedReader $reader,
                private readonly \Throwable $failure,
            ) {}

            public function read(ReportQuery $query): Report
            {
                return $this->reader->read($query);
            }

            public function labels(array $keys): array
            {
                return [];
            }

            public function totals(Period $period, int $now, array $metricTypes, array $keyed = []): Totals
            {
                throw $this->failure;
            }

            public function averages(Period $period, int $now, array $metricTypes, string $key, int $others = 0): array
            {
                return [];
            }

            public function timeline(Period $period, int $now, array $metricTypes): Timeline
            {
                return new Timeline([], 0, 60, 60);
            }

            public function keyTimelines(Period $period, int $now, array $metricTypes, array $hashes = []): KeyTimelines
            {
                return new KeyTimelines([], 0, 60, 60);
            }

            public function keyCounts(Period $period, int $now, string $metricType): Series
            {
                return new Series([], 0, 60);
            }

            public function before(Period $period, int $now, array $metricTypes): ?Totals
            {
                return null;
            }

            public function seenBefore(Period $period, int $now, string $metricType, array $hashes): ?array
            {
                return null;
            }
        };
        $logger = $this->logger();
        $notice = Block::notice(new Notice('info', 'Own'));
        $first = $this->section('first', rows: 1);
        $own = new StubSourceSection($this->section('own', rows: 1), [$notice]);

        $page = (new ScreenBuilder($failing, true, new MockClock('@1800000000'), logger: $logger, checks: new ApplicationChecks([new ServerErrorsCheck()])))->create(self::composed($first, $own), null, null, null);

        static::assertSame([], $reader->queries);
        static::assertSame([], $first->builds);
        static::assertSame([], $own->section->builds);
        static::assertSame(['table storage_error', 'section own'], self::shape($page));
        static::assertSame([$notice], self::sectionOf($page, 'own')->blocks);
        static::assertNull($page->raised);
        static::assertSame(['error JMonitor could not read its data: Storage is down'], $logger->messages);
    }

    #[DataProvider('readFailures')]
    public function testASectionReadThatThrowsLeavesThePageWithoutRaisedChecks(\Throwable $failure): void
    {
        $reader = new FixedReader(static fn(): Report => throw $failure, totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);
        $logger = $this->logger();
        $second = $this->section('second', rows: 1);
        $builder = new ScreenBuilder($reader, true, new MockClock('@1800000000'), logger: $logger, checks: new ApplicationChecks([new ServerErrorsCheck()]));

        $page = $builder->create(self::composed($this->section('first', rows: 1), $second), null, null, null);

        static::assertCount(1, $reader->totalRequests);
        static::assertCount(1, $reader->queries);
        static::assertSame([], $second->builds);
        static::assertSame(['table storage_error'], self::shape($page));
        static::assertNull($page->raised);
        static::assertSame(['error JMonitor could not read its data: Storage is down'], $logger->messages);
    }

    public function testWithoutReaderOrAfterAFailedFlushTheTotalsAreNotRead(): void
    {
        $reader = new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);
        $checks = new ApplicationChecks([new ServerErrorsCheck()]);
        $screen = self::composed($this->section('first', rows: 1));

        $page = (new ScreenBuilder($reader, true, new MockClock('@1800000000'), checks: $checks))->create($screen, null, null, null, true);

        static::assertSame([], $reader->totalRequests);
        static::assertNull($page->raised);
        static::assertNull((new ScreenBuilder(null, true, new MockClock('@1800000000'), checks: $checks))->create($screen, null, null, null)->raised);
    }

    public function testTheTilesOfASectionOnlyGiveTheirChecksBeforeItsTables(): void
    {
        $page = $this->builder()->create(self::composed($this->tiled('cache', rows: 2), $this->section('plain', rows: 1)), null, null, null);

        static::assertSame(['section cache', 'section plain'], self::shape($page));
        $cache = self::sectionOf($page, 'cache');
        static::assertSame([Block::CHECKS, Block::TABLE], self::types($cache->blocks));
        static::assertEquals([new Tile('Reads', '12'), new Tile('Pools under 50 %', '0')], $cache->blocks[0]->content);
        $plain = self::sectionOf($page, 'plain');
        static::assertSame([Block::TABLE], self::types($plain->blocks));
    }

    public function testAnEmptyTiledSectionKeepsItsTilesAlone(): void
    {
        $page = $this->builder()->create(self::composed($this->tiled('cache', rows: 0), $this->tiled('http', rows: 1)), '6h', null, null);

        static::assertSame(['section cache', 'section http'], self::shape($page));
        $cache = self::sectionOf($page, 'cache');
        static::assertSame([Block::CHECKS], self::types($cache->blocks));
        static::assertSame([Block::CHECKS, Block::TABLE], self::types(self::sectionOf($page, 'http')->blocks));
        static::assertFalse($page->showsTable('cache'));
        static::assertTrue($page->showsTable('http'));
    }

    public function testAScreenWhoseSectionsAllCountedNothingSaysSoOverThem(): void
    {
        $page = $this->builder()->create(self::composed($this->tiled('cache', rows: 0), $this->section('plain', rows: 0)), null, null, null);

        static::assertSame(['table empty', 'section cache'], self::shape($page));
        static::assertSame(['Nothing recorded yet', 'Work done in the background shows up here within a few seconds.'], [$page->blocks[0]->title, $page->blocks[0]->text]);
        static::assertSame(['section cache', 'section plain'], self::shape($this->builder()->create(self::composed($this->tiled('cache', rows: 0), $this->section('plain', rows: 1)), null, null, null)));
    }

    public function testACauseOfTheWholePageLeavesOutAnEmptyTiledSection(): void
    {
        $file = $this->path();
        touch($file);
        $throwing = new FixedReader(static fn(): Report => throw new \RuntimeException('Storage is down'));
        $screen = fn(): ComposedScreen => self::composed($this->tiled('cache', rows: 0), $this->tiled('http', rows: 1));

        foreach ([
            'no connection' => [$this->builder(null)->create($screen(), null, null, null), ['table no_connection']],
            'failed flush' => [$this->builder()->create($screen(), null, null, null, true), ['table storage_error']],
            'read that throws' => [(new ScreenBuilder($throwing, true, new MockClock('@1800000000'), logger: $this->logger()))->create($screen(), null, null, null), ['table storage_error']],
            'recording off' => [$this->builder(recordingEnabled: false)->create($screen(), null, null, null), ['table recording_disabled', 'section http']],
            'unusable buffer directory' => [$this->builder(bufferDirectory: new BufferDirectory($file, 'test'))->create($screen(), null, null, null), ['table buffer_unavailable', 'section http']],
        ] as $case => [$page, $shape]) {
            static::assertSame($shape, self::shape($page), $case);
            if (\count($shape) > 1) {
                static::assertSame([Block::CHECKS, Block::TABLE], self::types(self::sectionOf($page, 'http')->blocks), $case);
            }
        }
    }

    public function testTheOwnBlocksOfAnEmptyTiledSectionComeBeforeItsTiles(): void
    {
        $notice = Block::notice(new Notice('info', 'Own'));

        $page = $this->builder()->create(self::composed(new StubSourceSection($this->tiled('cache', rows: 0), [$notice])), null, null, null);

        $cache = self::sectionOf($page, 'cache');
        static::assertSame([Block::NOTICE, Block::CHECKS], self::types($cache->blocks));
        static::assertSame($notice, $cache->blocks[0]);
    }

    public function testTheTallyOfATiledSectionEndsItsRowOfTilesAndAnotherOwnBlockKeepsItsPlace(): void
    {
        $notice = Block::notice(new Notice('info', 'Own'));
        $tally = self::tally();

        $page = $this->builder()->create(self::composed(
            new StubSourceSection($this->tiled('cache', rows: 2), [$tally, $notice]),
            new StubSourceSection($this->tiled('http', rows: 0), [$tally]),
            $this->tiled('plain', rows: 1),
        ), null, null, null);

        $cache = self::sectionOf($page, 'cache');
        static::assertSame([Block::NOTICE, Block::CHECKS, Block::TABLE], self::types($cache->blocks));
        static::assertSame($notice, $cache->blocks[0]);
        static::assertEquals([new Tile('Reads', '12'), new Tile('Pools under 50 %', '0')], $cache->blocks[1]->content);
        static::assertSame([$tally], $cache->tallies);
        $http = self::sectionOf($page, 'http');
        static::assertSame([Block::CHECKS], self::types($http->blocks));
        static::assertSame([$tally], $http->tallies);
        $plain = self::sectionOf($page, 'plain');
        static::assertSame([Block::CHECKS, Block::TABLE], self::types($plain->blocks));
        static::assertSame([], $plain->tallies);
    }

    public function testASectionWithoutTilesKeepsItsTallies(): void
    {
        $tally = self::tally();
        $screen = self::composed(
            new StubSourceSection($this->section('messages', rows: 1), [$tally]),
            $this->section('tasks', rows: 2),
        );

        $page = $this->builder()->create($screen, null, null, null);

        static::assertSame(['section messages', 'section tasks'], self::shape($page));
        $messages = self::sectionOf($page, 'messages');
        static::assertSame([Block::TABLE], self::types($messages->blocks));
        static::assertSame([$tally], $messages->tallies);
        $tasks = self::sectionOf($page, 'tasks');
        static::assertSame([Block::TABLE], self::types($tasks->blocks));
        static::assertSame([], $tasks->tallies);
    }

    public function testASectionOfAScreenOfTiledSectionsWhoseViewBringsNothingShowsItsOwnBlocksOrIsLeftOut(): void
    {
        $tally = self::tally();
        $notice = Block::notice(new Notice('info', 'Own'));
        $nothing = static fn(string $id): StubSection => new StubSection($id, static fn(): ScreenView => new ScreenView());

        $page = $this->builder()->create(self::composed(new StubSourceSection($nothing('messages'), [$notice, $tally]), $nothing('tasks'), new StubSourceSection($nothing('reports')), $this->tiled('commands', rows: 0)), null, null, null);

        static::assertSame(['section messages', 'section commands'], self::shape($page), 'a section with neither tile, table nor block of its own is left out');
        $messages = self::sectionOf($page, 'messages');
        static::assertSame([Block::NOTICE], self::types($messages->blocks));
        static::assertSame([$tally], $messages->tallies);
        $commands = self::sectionOf($page, 'commands');
        static::assertSame([Block::CHECKS], self::types($commands->blocks));
        static::assertEquals([new Tile('Reads', '12'), new Tile('Pools under 50 %', '0')], $commands->blocks[0]->content);
        static::assertSame('ready', $page->state());
    }

    public function testACauseOfTheWholePageLeavesASectionItsTallyAlone(): void
    {
        $file = $this->path();
        touch($file);
        $tally = self::tally();
        $throwing = new FixedReader(static fn(): Report => throw new \RuntimeException('Storage is down'));
        $screen = fn(): ComposedScreen => self::composed(
            new StubSourceSection($this->tiled('messages', rows: 0), [$tally]),
            $this->tiled('tasks', rows: 0),
            new StubSourceSection($this->section('commands', rows: 0)),
        );

        foreach ([
            'no connection' => [$this->builder(null)->create($screen(), null, null, null), 'no_connection'],
            'failed flush' => [$this->builder()->create($screen(), null, null, null, true), 'storage_error'],
            'read that throws' => [(new ScreenBuilder($throwing, true, new MockClock('@1800000000'), logger: $this->logger()))->create($screen(), null, null, null), 'storage_error'],
            'recording off' => [$this->builder(recordingEnabled: false)->create($screen(), null, null, null), 'recording_disabled'],
            'unusable buffer directory' => [$this->builder(bufferDirectory: new BufferDirectory($file, 'test'))->create($screen(), null, null, null), 'buffer_unavailable'],
        ] as $case => [$page, $cause]) {
            static::assertSame(['table ' . $cause, 'section messages'], self::shape($page), $case);
            $messages = self::sectionOf($page, 'messages');
            static::assertSame([], $messages->blocks, $case);
            static::assertSame([$tally], $messages->tallies, $case);
        }
    }

    public function testAReadingTallyMarksThePageFromTheRowOfItsSection(): void
    {
        $screen = self::composed(new StubSourceSection($this->section('messages', rows: 1), [self::tally()->withReading()]), $this->section('tasks', rows: 1));

        $page = $this->builder()->create($screen, null, null, null);

        static::assertSame([], array_filter(self::sectionOf($page, 'messages')->blocks, static fn(Block $block): bool => $block->reading));
        static::assertSame([true, false], array_map(static fn(Block $block): bool => $block->reading, $page->blocks));
        static::assertTrue($page->isReading());
        static::assertTrue($this->builder(null)->create($screen, null, null, null)->isReading());
        static::assertFalse($this->builder()->create(self::composed(new StubSourceSection($this->section('messages', rows: 1), [self::tally()])), null, null, null)->isReading());
    }

    public function testAScreenOfTiledSectionsWithNothingToShowIsAPageWithoutBlock(): void
    {
        $nothing = new StubSection('messages', static fn(): ScreenView => new ScreenView());

        $page = $this->builder()->create(self::composed($nothing), null, null, null);

        static::assertSame([], $page->blocks);
        static::assertSame('ready', $page->state());
        static::assertFalse($page->isReading());
        static::assertSame(['table no_connection'], self::shape($this->builder(null)->create(self::composed($nothing), null, null, null)));
    }

    public function testTheBackgroundScreenIsTheFlowOfItsMessagesOverItsThreeTiledSections(): void
    {
        $page = $this->builder($this->backgroundReader(failed: 2))->create($this->background(), '6h', null, null);

        static::assertSame(['detail_row ready', 'section messages', 'section tasks', 'section commands'], self::shape($page));
        $cards = $page->blocks[0]->content;
        static::assertInstanceOf(DetailRow::class, $cards);
        static::assertSame(['messages-flow'], array_map(static fn(object $card): string => $card instanceof DetailCard ? $card->key : '', $cards->items));
        foreach (['messages' => ['Sent', 'Handled', 'Failed'], 'tasks' => ['Runs', 'Failed', 'Late'], 'commands' => ['Runs', 'Failed']] as $id => $labels) {
            $section = self::sectionOf($page, $id);
            static::assertSame([Block::CHECKS, Block::TABLE], self::types($section->blocks), $id);
            $tiles = $section->blocks[0]->content;
            static::assertIsArray($tiles);
            static::assertSame($labels, array_map(static fn(Tile $tile): string => $tile->label, $tiles), $id);
            $failed = $tiles[(int) array_search('Failed', $labels, true)];
            static::assertSame(['2', 'Critical', $id . '.problems', $id], [$failed->value, $failed->tag?->text, $failed->sort, $failed->table], $id);
            static::assertInstanceOf(Table::class, $section->blocks[1]->content);
            static::assertFalse($section->blocks[1]->content->titled, $id);
            static::assertTrue($page->showsTable($id), $id);
        }
        static::assertEquals([self::tally()], self::sectionOf($page, 'messages')->tallies);
        static::assertSame([[], []], [self::sectionOf($page, 'tasks')->tallies, self::sectionOf($page, 'commands')->tallies]);
        static::assertSame(Period::SixHours, $page->period);
        static::assertNotNull($page->raised);
    }

    public function testTheBackgroundScreenWithoutDataOnlyShowsItsQueuesAndSaysSoWithoutThem(): void
    {
        $page = $this->builder($this->backgroundReader(failed: 0, rows: false))->create($this->background(), null, null, null);

        static::assertSame(['section messages', 'section tasks', 'section commands'], self::shape($page));
        foreach (['messages' => ['0', '0', '0'], 'tasks' => ['0', '0', '0'], 'commands' => ['0', '0']] as $id => $values) {
            $section = self::sectionOf($page, $id);
            static::assertSame([Block::CHECKS], self::types($section->blocks), $id);
            $tiles = $section->blocks[0]->content;
            static::assertIsArray($tiles);
            static::assertSame($values, array_map(static fn(Tile $tile): string => $tile->value, $tiles), $id);
            static::assertSame([], array_filter($tiles, static fn(Tile $tile): bool => $tile->tag !== null || $tile->sort !== null), $id);
        }
        static::assertCount(1, self::sectionOf($page, 'messages')->tallies);
        static::assertSame('ready', $page->state());
        static::assertSame(['table empty', 'section tasks', 'section commands'], self::shape($this->builder($this->backgroundReader(failed: 0, rows: false))->create(self::composed(new TasksSection(true, new DeclaredTasks(), new ApplicationChecks([])), new CommandsSection(true, new ApplicationChecks([]))), null, null, null)));
    }

    public function testACauseOfTheWholePageLeavesTheBackgroundScreenItsQueuesAlone(): void
    {
        $file = $this->path();
        touch($file);
        $throwing = new FixedReader(static fn(): Report => throw new \RuntimeException('Storage is down'));
        $empty = $this->backgroundReader(failed: 0, rows: false);

        foreach ([
            'no connection' => [$this->builder(null)->create($this->background(), null, null, null), 'no_connection'],
            'failed flush' => [$this->builder($empty)->create($this->background(), null, null, null, true), 'storage_error'],
            'read that throws' => [(new ScreenBuilder($throwing, true, new MockClock('@1800000000'), logger: $this->logger()))->create($this->background(), null, null, null), 'storage_error'],
            'recording off' => [$this->builder($empty, false)->create($this->background(), null, null, null), 'recording_disabled'],
            'unusable buffer directory' => [$this->builder($empty, bufferDirectory: new BufferDirectory($file, 'test'))->create($this->background(), null, null, null), 'buffer_unavailable'],
        ] as $case => [$page, $cause]) {
            static::assertSame(['table ' . $cause, 'section messages'], self::shape($page), $case);
            $messages = self::sectionOf($page, 'messages');
            static::assertSame([], $messages->blocks, $case);
            static::assertCount(1, $messages->tallies, $case);
        }
    }

    public function testMessagesThatAreNotRecordedLeaveTheirSectionItsQueuesAlone(): void
    {
        $checks = new ApplicationChecks([]);
        $counted = new MessagesSection(true, false, new StubSourceSection(new StubSection('queues'), [self::tally()]), $checks);
        $uncounted = new MessagesSection(true, false, new StubSourceSection(new StubSection('queues')), $checks);

        $page = $this->builder()->create(self::composed($counted), null, null, null);

        static::assertSame(['section messages'], self::shape($page));
        $messages = self::sectionOf($page, 'messages');
        static::assertSame([], $messages->blocks);
        static::assertCount(1, $messages->tallies);
        static::assertSame([], $this->builder()->create(self::composed($uncounted), null, null, null)->blocks);
    }

    private function background(): ComposedScreen
    {
        $checks = new ApplicationChecks([new FailedMessagesCheck(), new FailedTasksCheck(), new FailedCommandsCheck()]);

        return self::composed(
            new MessagesSection(true, true, new StubSourceSection(new StubSection('queues'), [self::tally()]), $checks),
            new TasksSection(true, new DeclaredTasks(), $checks),
            new CommandsSection(true, $checks),
        );
    }

    /**
     * @param int  $failed the failures counted in each family
     * @param bool $rows   whether each family lists one key
     */
    private function backgroundReader(int $failed, bool $rows = true): FixedReader
    {
        $metrics = [
            Family::Message->value => [Metric::MESSAGE_SENT, Metric::MESSAGE_DURATION, Metric::MESSAGE_FAILED],
            Family::Task->value => [Metric::TASK_DURATION, Metric::TASK_LAST_RUN, Metric::TASK_FAILED],
            Family::Command->value => [Metric::COMMAND_DURATION, Metric::COMMAND_LAST_RUN, Metric::COMMAND_FAILED],
        ];

        return new FixedReader(static function (ReportQuery $query) use ($metrics, $failed, $rows): Report {
            if (!$rows) {
                return new Report();
            }

            $values = [];
            foreach ($metrics[$query->family->value] as $i => $metric) {
                $values[$metric] = new MetricValue($i === 2 ? $failed : 5, 50.0, 10.0);
            }

            return new Report([new ReportRow('h1', 'app:one', 'app:one', array_filter($values, static fn(MetricValue $value): bool => $value->count > 0))], null, 1, null, $values);
        });
    }

    private static function tally(): Block
    {
        return Block::tally(new Tally('Queues', [new TallyFigure('async', '3')], tag: 'now'));
    }

    private static function composed(SectionInterface ...$sections): ComposedScreen
    {
        return new ComposedScreen('background', 'Background', 'Work done in the background', $sections);
    }

    /**
     * @return list<string> each block of the page, by its section or by its type and state
     */
    private static function shape(Page $page): array
    {
        return array_map(static fn(Block $block): string => $block->content instanceof Section ? 'section ' . $block->content->id : $block->type . ' ' . $block->state->value, $page->blocks);
    }

    private static function sectionOf(Page $page, string $id): Section
    {
        foreach ($page->blocks as $block) {
            if ($block->type === Block::SECTION && $block->content instanceof Section && $block->content->id === $id) {
                return $block->content;
            }
        }

        static::fail(sprintf('The page has no "%s" section.', $id));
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
     * @param non-empty-string                      $id
     * @param non-empty-array<string, 'asc'|'desc'> $sorts
     */
    private function section(string $id, int $rows, bool $available = true, array $sorts = ['count' => 'desc', 'name' => 'asc']): StubSection
    {
        $table = $this->table($rows);

        return new StubSection($id, static fn(): ScreenView => new ScreenView([$table]), $available, $sorts);
    }

    /** @param non-empty-string $id */
    private function tiled(string $id, int $rows): StubSection
    {
        $table = self::tiledTable($rows, $id);

        return new StubSection($id, static fn(): ScreenView => new ScreenView([$table], tiles: [new Tile('Reads', '12'), new Tile('Pools under 50 %', '0')]));
    }

    private static function tiledTable(int $rows, string $id = 'pools'): Table
    {
        return new Table($id, ucfirst($id), [new Column('name', 'Name', false, 'name')], array_map(
            static fn(int $i): Row => new Row('k' . $i, ['name' => new Cell('row ' . $i)]),
            $rows === 0 ? [] : range(1, $rows),
        ));
    }

    public function testTheStackOpensThePageBeforeItsTilesAndItsTables(): void
    {
        $tiles = [new Tile('Requests', '12')];
        $table = $this->table(rows: 1);
        $stack = new StackGlance(pills: [self::pill()], node: 'web-1');
        $view = static fn(ScreenView $view): StubScreen => new StubScreen(view: static fn(ReaderInterface $reader): ScreenView => $view);

        $page = $this->builder()->create($view(new ScreenView([$table], tiles: $tiles, stack: $stack)), null, null, null);

        static::assertSame([Block::STACK, Block::TILES, Block::TABLE], self::types($page->blocks));
        static::assertSame([$stack, $tiles], [$page->blocks[0]->content, $page->blocks[1]->content]);
        static::assertFalse($page->blocks[0]->reading);
        static::assertSame([Block::TABLE], self::types($this->builder()->create($view(new ScreenView([$table])), null, null, null)->blocks));

        $reading = $this->builder()->create($view(new ScreenView([$table], stack: new StackGlance(reading: true))), null, null, null);

        static::assertTrue($reading->blocks[0]->reading, 'a stack still read asks for the rest of the page');
    }

    public function testTheOverviewReadsItsChecksThenItsDigestsThenTheStack(): void
    {
        $journal = [];
        $reader = new FixedReader(static function (ReportQuery $query) use (&$journal): Report {
            $journal[] = 'read ' . $query->family->value;

            return new Report([self::requestRow()], null, 1);
        });
        $glance = new FixedGlance(static function () use (&$journal, $reader): StackGlance {
            $journal[] = 'stack after ' . \count($reader->totalRequests) . ' totals';

            return new StackGlance(pills: [self::pill()], node: 'web-1');
        });

        $page = $this->builder($reader)->create(self::overview($glance), '6h', 'total', 'asc');

        static::assertSame(['read request', 'stack after 1 totals'], $journal);
        static::assertSame([Block::STACK, Block::DIGESTS], self::types($page->blocks));
        static::assertSame(Period::SixHours, $page->period);
        static::assertSame('', $page->sort);
        static::assertSame([], $page->sorts);
        static::assertSame([1, [false]], [$glance->calls, $glance->refreshes]);
        static::assertSame(['requests'], self::digestIds($page));
        static::assertContains('Storage', self::settingNames($page));

        $this->builder($reader)->create(self::overview($glance), '6h', null, null, false, true);

        static::assertSame([false, true], $glance->refreshes, 'the refresh of the page is told to the stack');
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function overviewFailures(): iterable
    {
        yield 'exception' => [new \RuntimeException('Storage is down')];
        yield 'error' => [new \TypeError('Storage is down')];
    }

    #[DataProvider('overviewFailures')]
    public function testAStorageReadThatThrowsKeepsTheStackOfTheOverview(\Throwable $failure): void
    {
        $reader = new ThrowingTotals($failure);
        $logger = $this->logger();
        $glance = new FixedGlance(new StackGlance(pills: [self::pill('warn')], node: 'web-1'));

        $page = (new ScreenBuilder($reader, true, new MockClock('@1800000000'), logger: $logger))->create(self::overview($glance), null, null, null);

        static::assertSame(['stack ready', 'table storage_error'], self::shape($page));
        static::assertSame(1, $glance->calls);
        static::assertNull($page->raised);
        static::assertContains('Storage', self::settingNames($page));
        static::assertSame(['error JMonitor could not read its data: Storage is down'], $logger->messages);
    }

    public function testWithoutConnectionOrAfterAFailedFlushTheOverviewStillShowsTheStack(): void
    {
        $glance = new FixedGlance(new StackGlance(pills: [self::pill()]));

        static::assertSame(['stack ready', 'table no_connection'], self::shape($this->builder(null)->create(self::overview($glance), null, null, null)));
        static::assertSame(['stack ready', 'table storage_error'], self::shape($this->builder()->create(self::overview($glance), null, null, null, true)));
        static::assertSame(['table storage_error'], self::shape($this->builder()->create(self::overview(null), null, null, null, true)));
        static::assertContains('Storage', self::settingNames($this->builder()->create(self::overview(null), null, null, null, true)));
    }

    public function testAStackThatThrowsKeepsTheDigestsOfTheOverview(): void
    {
        $logger = $this->logger();
        $glance = new FixedGlance(static fn(): StackGlance => throw new \LogicException('No reader of the live stack.'));

        $page = (new ScreenBuilder(self::requestReader(), true, new MockClock('@1800000000'), logger: $logger))->create(self::overview($glance), null, null, null);

        static::assertSame([Block::DIGESTS], self::types($page->blocks));
        static::assertSame(['requests'], self::digestIds($page));
        static::assertContains('Storage', self::settingNames($page));
        static::assertSame(['error JMonitor could not read the stack: No reader of the live stack.'], $logger->messages);
    }

    public function testAnErrorOfTheStackKeepsTheDigestsOfTheOverview(): void
    {
        $logger = $this->logger();
        $glance = new FixedGlance(static fn(): StackGlance => throw new \Error('Call to a member function on null'));

        $page = (new ScreenBuilder(self::requestReader(), true, new MockClock('@1800000000'), logger: $logger))->create(self::overview($glance), null, null, null);

        static::assertSame([Block::DIGESTS], self::types($page->blocks));
        static::assertSame(['error JMonitor could not read the stack: Call to a member function on null'], $logger->messages);
    }

    public function testADigestThatThrowsIsAReadThatFailed(): void
    {
        $logger = $this->logger();
        $reader = new FixedReader(static fn(): Report => throw new \RuntimeException('Storage is down'));

        $page = (new ScreenBuilder($reader, true, new MockClock('@1800000000'), logger: $logger))->create(self::overview(new FixedGlance(new StackGlance(pills: [self::pill()]))), null, null, null);

        static::assertSame(['stack ready', 'table storage_error'], self::shape($page));
        static::assertNull($page->raised);
        static::assertSame(['error JMonitor could not read its data: Storage is down'], $logger->messages);
    }

    public function testAViewThatThrowsLeavesTheErrorStateOfTheOverview(): void
    {
        $logger = $this->logger();
        $requests = new class extends RequestStack {
            public function getMainRequest(): ?Request
            {
                throw new \LogicException('No request.');
            }
        };
        $reader = new FixedReader(new Report([self::requestRow()], null, 1), totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);

        $page = (new ScreenBuilder($reader, true, new MockClock('@1800000000'), logger: $logger))->create(self::overview(new FixedGlance(), requests: $requests), null, null, null);

        static::assertSame(['table error'], self::shape($page));
        static::assertSame(['error JMonitor could not display the "overview" screen: No request.'], $logger->messages);
        static::assertNotNull($page->raised);
        static::assertTrue($page->raised->has('requests.server_errors'));
    }

    public function testAViewThatThrowsAfterACauseKeepsTheCauseThenTheError(): void
    {
        $logger = $this->logger();
        $requests = new class extends RequestStack {
            public function getMainRequest(): ?Request
            {
                throw new \LogicException('No request.');
            }
        };

        $page = (new ScreenBuilder(null, true, new MockClock('@1800000000'), logger: $logger))->create(self::overview(new FixedGlance(), requests: $requests), null, null, null);

        static::assertSame(['table no_connection', 'table error'], self::shape($page));
        static::assertSame(['error JMonitor could not display the "overview" screen: No request.'], $logger->messages);
    }

    public function testTheOverviewHandsItsRaisedChecksToThePage(): void
    {
        $reader = new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);

        $page = $this->builder($reader)->create(self::overview(null), null, null, null);

        static::assertNotNull($page->raised);
        static::assertTrue($page->raised->has('requests.server_errors'));
        static::assertCount(1, $reader->totalRequests);
        static::assertCount(1, $reader->queries);
    }

    public function testWithoutConnectionTheConfigurationSaysThereIsNoStorage(): void
    {
        $storage = static function (Page $page): ?string {
            foreach ($page->drawer->settings ?? [] as $setting) {
                if ($setting->label === 'Storage') {
                    return $setting->value;
                }
            }

            return null;
        };

        static::assertSame('none', $storage($this->builder(null)->create(self::overview(null), null, null, null)));
        static::assertSame('default', $storage($this->builder()->create(self::overview(null), null, null, null)));
        static::assertSame('default', $storage($this->builder()->create(self::overview(null), null, null, null, true)), 'a failed flush has a storage');
        static::assertSame('default', $storage($this->builder(recordingEnabled: false)->create(self::overview(null), null, null, null)));
    }

    public function testOnlyARefreshOfTheOverviewMayReadTheReleases(): void
    {
        $source = new FakeReleaseSource(['jmonitor/collector' => '2.7.0']);

        $this->builder()->create(self::overview(null, source: $source), null, null, null);

        static::assertSame([], $source->asked);

        $this->builder()->create(self::overview(null, source: $source), null, null, null, fragment: true);

        static::assertSame(['jmonitor/collector'], $source->asked);
    }

    public function testWithoutConnectionTheOverviewSaysItOnceThenShowsTheStack(): void
    {
        $this->assertTheOverviewTellsItsCauseOnce($this->builder(null), false, 'no_connection');
    }

    public function testAFailedFlushIsToldOnceOnTheOverviewThenTheStack(): void
    {
        $this->assertTheOverviewTellsItsCauseOnce($this->builder(), true, 'storage_error');
    }

    public function testAReadThatThrowsIsToldOnceOnTheOverviewThenTheStack(): void
    {
        $this->assertTheOverviewTellsItsCauseOnce($this->builder(new ThrowingTotals(new \RuntimeException('Storage is down'))), false, 'storage_error');
    }

    public function testRecordingOffWithoutDataIsToldOnceOnTheOverviewThenTheStack(): void
    {
        $this->assertTheOverviewTellsItsCauseOnce($this->builder(recordingEnabled: false), false, 'recording_disabled');
    }

    public function testAnUnusableBufferDirectoryWithoutDataIsToldOnceOnTheOverviewThenTheStack(): void
    {
        $file = $this->path();
        touch($file);

        $this->assertTheOverviewTellsItsCauseOnce($this->builder(bufferDirectory: new BufferDirectory($file, 'test')), false, 'buffer_unavailable');
    }

    public function testRecordingOffWithDataInThePeriodShowsTheOverview(): void
    {
        $file = $this->path();
        touch($file);
        $glance = new FixedGlance(new StackGlance(pills: [self::pill()]));

        foreach ([
            'recording off' => $this->builder(self::requestReader(), false),
            'buffer directory unusable' => $this->builder(self::requestReader(), bufferDirectory: new BufferDirectory($file, 'test')),
        ] as $case => $builder) {
            $page = $builder->create(self::overview($glance), null, null, null);

            static::assertSame(['stack ready', 'digests ready'], self::shape($page), $case);
            static::assertSame(['requests'], self::digestIds($page), $case);
            static::assertContains('Storage', self::settingNames($page), $case);
            static::assertSame('ready', $page->state(), $case);
        }
    }

    public function testServerErrorsCountedWithoutRequestsHideNoCauseOfAnEmptyPeriod(): void
    {
        $file = $this->path();
        touch($file);
        $reader = static fn(): FixedReader => new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(2, 0.0, 0.0)]);

        foreach ([
            'recording off' => $this->builder($reader(), false),
            'buffer directory unusable' => $this->builder($reader(), bufferDirectory: new BufferDirectory($file, 'test')),
        ] as $case => $builder) {
            $page = $builder->create(self::overview(null), null, null, null);

            static::assertSame(['digests ready'], self::shape($page), $case);
            $digests = $page->blocks[0]->content;
            static::assertIsArray($digests);
            static::assertSame(['bad', true], [$digests[0]->tone, $digests[0]->empty], $case);
        }
    }

    public function testWithoutStackACauseLeavesTheStateAndTheDrawer(): void
    {
        foreach ([
            'no_connection' => $this->builder(null),
            'recording_disabled' => $this->builder(recordingEnabled: false),
            'storage_error' => $this->builder(new ThrowingTotals(new \RuntimeException('Storage is down'))),
        ] as $state => $builder) {
            $page = $builder->create(self::overview(null), null, null, null);

            static::assertSame(['table ' . $state], self::shape($page), $state);
            static::assertContains('Storage', self::settingNames($page), $state);
        }
    }

    public function testNothingInThePeriodWithoutCauseShowsTheDigestsAtZero(): void
    {
        $glance = new FixedGlance(new StackGlance(pills: [self::pill()]));

        $page = $this->builder()->create(self::overview($glance), null, null, null);

        static::assertSame(['stack ready', 'digests ready'], self::shape($page));
        static::assertNotNull($page->raised);
        $digests = $page->blocks[1]->content;
        static::assertIsArray($digests);
        static::assertSame([true, null], [$digests[0]->empty, $digests[0]->table]);
        static::assertContains('Storage', self::settingNames($page));
        static::assertSame(['digests ready'], self::shape($this->builder()->create(self::overview(null), null, null, null)));
    }

    private function assertTheOverviewTellsItsCauseOnce(ScreenBuilder $builder, bool $storageFailed, string $state): void
    {
        $stack = new StackGlance(pills: [self::pill('warn')], node: 'web-1');
        $glance = new FixedGlance($stack);

        $page = $builder->create(self::overview($glance), null, null, null, $storageFailed);

        static::assertSame(['stack ready', 'table ' . $state], self::shape($page), 'the stack stays above the cause');
        static::assertSame(1, $glance->calls);
        static::assertSame($stack, $page->blocks[0]->content);
        static::assertContains('Storage', self::settingNames($page));
    }

    /**
     * @param ?list<DigestSourceInterface> $screens
     */
    private static function overview(?FixedGlance $glance, ?array $screens = null, ?FakeReleaseSource $source = null, ?RequestStack $requests = null): OverviewScreen
    {
        $checks = new ApplicationChecks([new ServerErrorsCheck()]);

        return new OverviewScreen(
            $checks,
            $screens ?? [new RequestsScreen($checks, 1000)],
            new PackageVersions(new Releases(new ArrayAdapter(), $source ?? new FakeReleaseSource()), installed: ['jmonitor/jmonitor-bundle' => 'dev-3.x', 'jmonitor/collector' => 'v2.6.0']),
            new OverviewSettings(true, 10, 604800, 'default', 1000, 100, 10, null, null, [], $requests),
            $glance,
        );
    }

    private static function requestReader(): FixedReader
    {
        return new FixedReader(new Report([self::requestRow()], null, 1));
    }

    /** @return list<string> */
    private static function digestIds(Page $page): array
    {
        foreach ($page->blocks as $block) {
            if ($block->type === Block::DIGESTS && \is_array($block->content)) {
                return array_map(static fn(Digest $digest): string => $digest->id, $block->content);
            }
        }

        static::fail('No digests.');
    }

    /** @return list<string> the settings of the drawer */
    private static function settingNames(Page $page): array
    {
        return array_map(static fn(CardSetting $setting): string => $setting->label, $page->drawer->settings ?? static::fail('No drawer.'));
    }

    /** @param 'ok'|'warn'|'bad'|'unknown' $tone */
    private static function pill(string $tone = 'ok'): ComponentPill
    {
        return new ComponentPill('php', 'PHP', $tone, '8.4.1', path: 'stack/php');
    }

    private static function requestRow(): ReportRow
    {
        return new ReportRow(md5('GET app_a'), 'GET app_a', 'GET app_a', [Metric::REQUEST_DURATION => new MetricValue(2, 20.0, 12.0)]);
    }

    public function testAPeriodLongerThanTheRetentionFallsBackToTheLastHour(): void
    {
        $builder = new ScreenBuilder(new FixedReader(), true, new MockClock('@1800000000'), retention: 86400);

        static::assertSame([Period::OneHour, Period::SixHours, Period::OneDay], $builder->periods());
        static::assertSame(Period::OneDay, $builder->create($this->screen(1), '24h', null, null)->period);
        static::assertSame(Period::OneHour, $builder->create($this->screen(1), '7d', null, null)->period);
        static::assertSame(Period::OneDay, $builder->create(self::composed($this->section('first', rows: 1)), '24h', null, null)->period);
        static::assertSame(Period::OneHour, $builder->create(self::composed($this->section('first', rows: 1)), '7d', null, null)->period);
        static::assertSame(Period::OneDay, $builder->create(self::overview(new FixedGlance(new StackGlance())), '24h', null, null)->period);
        static::assertSame(Period::OneHour, $builder->create(self::overview(new FixedGlance(new StackGlance())), '7d', null, null)->period);
    }

    private function builder(?ReaderInterface $reader = new FixedReader(), bool $recordingEnabled = true, ?BufferDirectory $bufferDirectory = null): ScreenBuilder
    {
        return new ScreenBuilder($reader, $recordingEnabled, new MockClock('@1800000000'), $bufferDirectory);
    }

    private function screen(int $rows): StubScreen
    {
        $table = $this->table($rows);

        return new StubScreen(view: static fn(ReaderInterface $reader): ScreenView => new ScreenView([$table], emptyState: ['title' => 'Nothing yet', 'text' => 'No stub recorded yet.']));
    }

    private function table(int $rows): Table
    {
        return new Table('stubs', 'Stubs', [new Column('name', 'Name', false, 'name')], array_map(
            static fn(int $i): Row => new Row('k' . $i, ['name' => new Cell('stub ' . $i)]),
            $rows === 0 ? [] : range(1, $rows),
        ));
    }

    private function reader(): ReaderInterface
    {
        return new FixedReader();
    }

    /** @return AbstractLogger&object{messages: list<string>} */
    private function logger(): AbstractLogger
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

    private function path(): string
    {
        return $this->paths[] = sys_get_temp_dir() . '/jmonitor-builder-' . bin2hex(random_bytes(6));
    }
}
