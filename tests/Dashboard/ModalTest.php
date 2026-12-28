<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Modal;
use Jmonitor\JmonitorBundle\Dashboard\Page;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Lane;
use Jmonitor\JmonitorBundle\Dashboard\View\Lanes;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use PHPUnit\Framework\TestCase;

final class ModalTest extends TestCase
{
    public function testTheTilesGoAsideAndTheTablesStayInTheMainColumn(): void
    {
        $critical = new CheckLine('requests.server_errors', 'bad', 'Critical', '2 server errors');
        $warning = new CheckLine('requests.slow', 'warn', 'Warning', '1 slow request');
        $tiles = [
            new Tile('Requests', '12'),
            new Tile('Server errors', '2', sort: 'problems', table: 'routes', check: $critical),
            new Tile('Slow requests', '1', sort: 'slow', check: $warning),
        ];
        $routes = Block::table(self::table('routes'));
        $others = Block::table(self::table('others'));

        $modal = Modal::of(self::page([Block::tiles($tiles), $routes, $others]));

        static::assertSame([
            ['line' => $critical, 'sort' => 'problems', 'anchor' => 'jm-routes-wrap'],
            ['line' => $warning, 'sort' => 'slow', 'anchor' => 'jm-routes-wrap'],
        ], $modal->checks);
        static::assertSame([['id' => 'totals', 'title' => 'Totals', 'tiles' => $tiles]], $modal->totals);
        static::assertSame([$routes, $others], $modal->main);
        static::assertFalse($modal->led);
        static::assertSame('bad', $modal->tone());
        static::assertSame(['bad' => 1, 'warn' => 1], $modal->counts());
        static::assertFalse($modal->wide);
    }

    public function testTheChecksOfAScreenThatDrawsItsFiguresItselfComeWithoutTotals(): void
    {
        $critical = new CheckLine('requests.server_errors', 'bad', 'Critical', '2 server errors');
        $routes = Block::table(self::table('routes'));

        $modal = Modal::of(self::page([Block::checks([new Tile('Requests', '12'), new Tile('Server errors', '2', sort: 'problems', table: 'routes', check: $critical)]), $routes]));

        static::assertSame([['line' => $critical, 'sort' => 'problems', 'anchor' => 'jm-routes-wrap']], $modal->checks);
        static::assertSame([], $modal->totals);
        static::assertSame([$routes], $modal->main);
    }

    public function testSheetsKeepTheTotalsAsideAndTakeTheChecksOfTheirTiles(): void
    {
        $line = new CheckLine('http.failures', 'bad', 'Critical', '2 calls without an answer');
        $tiles = [new Tile('Calls', '12'), new Tile('No answer', '2', sort: 'problems', table: 'hosts', check: $line)];
        $sheets = Block::sheets(new Sheets('hosts', 'Hosts', [], [], 'Average time', 'avg', 'duration', ['ok' => 'Answered', 'warn' => '4xx or 5xx', 'bad' => 'No answer'], 0, 60, 60));

        $modal = Modal::of(self::page([Block::tiles($tiles), $sheets]));

        static::assertSame([['line' => $line, 'sort' => 'problems', 'anchor' => 'jm-hosts-wrap']], $modal->checks);
        static::assertSame([['id' => 'totals', 'title' => 'Totals', 'tiles' => $tiles]], $modal->totals);
        static::assertSame([$sheets], $modal->main);
    }

    public function testACardBesideTheTilesKeepsTheTotalsAside(): void
    {
        $tiles = [new Tile('Users', '12')];
        $card = Block::detailRow(new DetailRow([new DetailCard('users-presence', 'Signed-in users')]));
        $users = Block::table(self::table('users', true));

        $modal = Modal::of(self::page([Block::tiles($tiles), $card, $users]));

        static::assertSame([['id' => 'totals', 'title' => 'Totals', 'tiles' => $tiles]], $modal->totals);
        static::assertSame([$card, $users], $modal->main);
        static::assertSame([], $modal->cards);
        static::assertTrue($modal->wide);
    }

    public function testACheckOnlyLeadsToATableThePageShows(): void
    {
        $line = new CheckLine('queries.repeated', 'warn', 'Warning', '3 repeated queries (N+1)');
        $unsorted = new CheckLine('queries.slow', 'warn', 'Warning', '1 slow query');
        $tiles = [new Tile('Repeated', '3', sort: 'calls', table: 'nplus1', check: $line), new Tile('Slow', '1', check: $unsorted)];

        $shown = Modal::of(self::page([Block::tiles($tiles), Block::table(self::table('queries')), Block::table(self::table('nplus1'))]));
        $missing = Modal::of(self::page([Block::tiles($tiles), Block::table(self::table('queries'))]));
        $alone = Modal::of(self::page([Block::tiles($tiles), Block::unavailable(Block::TABLE, BlockState::Empty, 'Nothing yet', 'No query recorded yet.')]));

        static::assertSame(['jm-nplus1-wrap', null], array_column($shown->checks, 'anchor'));
        static::assertSame([null, null], array_column($missing->checks, 'anchor'));
        static::assertSame([null, null], array_column($alone->checks, 'anchor'));
        static::assertSame('warn', $shown->tone());
        static::assertSame(['warn' => 2], $shown->counts());
        static::assertCount(1, $alone->main, 'what stands in place of the tables stays in the main column');
    }

    public function testAWideTableWidensTheModal(): void
    {
        static::assertTrue(Modal::of(self::page([Block::table(self::table('routes', wide: true))]))->wide);
        static::assertTrue(Modal::of(self::page([Block::lanes(new Lanes('exceptions', 'Exceptions by class', [new Column('name', 'Name', false)], new Lane('', [], []), [], 'Per minute', 0, 60, 60))]))->wide);
        static::assertTrue(Modal::of(self::page([Block::sheets(new Sheets('hosts', 'Hosts', [], [], 'Average time', 'avg', 'duration', ['ok' => 'Answered', 'warn' => '4xx or 5xx', 'bad' => 'No answer'], 0, 60, 60))]))->wide);
        static::assertTrue(Modal::of(self::page([Block::section(new Section('messages', 'Messages', [Block::table(self::table('messages', wide: true))]))]))->wide);
        static::assertFalse(Modal::of(self::page([Block::section(new Section('messages', 'Messages', [Block::table(self::table('messages'))]))]))->wide);
    }

    public function testASectionGivesItsChecksWithoutTotalsAndKeepsItsTalliesAndItsOtherBlocks(): void
    {
        $failed = new CheckLine('messages.failed', 'bad', 'Critical', '4 failed messages');
        $tiles = [new Tile('Sent', '20'), new Tile('Failed', '4', sort: 'messages.failed', check: $failed)];
        $notice = Block::notice(new Notice('info', 'Own'));
        $table = Block::table(self::table('messages'));
        $tally = Block::tally(new Tally('Queues', status: 'Counting…'));
        $quiet = [new Tile('Runs', '0'), new Tile('Failed', '0')];

        $modal = Modal::of(self::page([
            Block::section(new Section('messages', 'Messages', [$notice, Block::checks($tiles), $table], 'handled', 'desc', ['handled' => 'desc'], [$tally])),
            Block::section(new Section('commands', 'Commands', [Block::checks($quiet)])),
        ], sort: ''));

        static::assertSame([['line' => $failed, 'sort' => 'messages.failed', 'anchor' => 'jm-messages']], $modal->checks);
        static::assertSame([], $modal->totals);
        static::assertCount(1, $modal->main, 'a section left without a block of its own is not in the main column');

        $kept = $modal->main[0]->content;
        static::assertInstanceOf(Section::class, $kept);
        static::assertSame(['messages', 'Messages', [$notice, $table], 'handled', 'desc', ['handled' => 'desc'], [$tally]], [$kept->id, $kept->title, $kept->blocks, $kept->sort, $kept->direction, $kept->sorts, $kept->tallies]);
    }

    public function testTheChecksOfAScreenOfSectionsLeadItsMainColumnBesideTheCardsSetOverThem(): void
    {
        $failed = new CheckLine('messages.failed', 'bad', 'Critical', '4 failed messages');
        $cards = Block::detailRow(new DetailRow([new DetailCard('flow', 'Flow')]));
        $messages = Block::section(new Section('messages', 'Messages', [Block::checks([new Tile('Failed', '4', check: $failed)]), Block::table(self::table('messages'))]));

        $led = Modal::of(self::page([$cards, $messages], sort: ''));

        static::assertTrue($led->led);
        static::assertSame($cards, $led->beside);
        static::assertFalse($led->hasAside());
        static::assertCount(1, $led->main);

        $quiet = Modal::of(self::page([$cards, Block::section(new Section('messages', 'Messages', [Block::table(self::table('messages'))]))], sort: ''));

        static::assertFalse($quiet->led);
        static::assertNull($quiet->beside);
        static::assertSame($cards, $quiet->main[0]);
    }

    public function testASectionThatOnlyHasATallyStaysInTheMainColumn(): void
    {
        $tally = Block::tally(new Tally('Queues', status: 'Counting…'));

        $modal = Modal::of(self::page([Block::section(new Section('messages', 'Messages', tallies: [$tally]))], sort: ''));

        static::assertCount(1, $modal->main);
        static::assertFalse($modal->hasAside());
    }

    public function testACheckOfASectionWithoutATableIsNoLink(): void
    {
        $failed = new CheckLine('commands.failed', 'bad', 'Critical', '1 failed command run');

        $modal = Modal::of(self::page([Block::section(new Section('commands', 'Commands', [Block::tiles([new Tile('Failed', '1', sort: 'commands.failed', check: $failed)])]))]));

        static::assertSame([['line' => $failed, 'sort' => 'commands.failed', 'anchor' => null]], $modal->checks);
        static::assertSame([], $modal->main);
    }

    public function testAPageWithACauseOnlyHasItsMainColumn(): void
    {
        $cause = Block::unavailable(Block::TABLE, BlockState::StorageError);

        $modal = Modal::of(self::page([$cause]));

        static::assertSame([[], [], [$cause]], [$modal->checks, $modal->totals, $modal->main]);
        static::assertSame('ok', $modal->tone());
        static::assertSame([], $modal->counts());
    }

    /** @param list<Block> $blocks */
    private static function page(array $blocks, string $sort = 'count'): Page
    {
        return new Page(new StubScreen('requests'), $blocks, Period::OneHour, $sort, $sort === '' ? '' : 'desc', []);
    }

    private static function table(string $id, bool $wide = false): Table
    {
        return new Table($id, ucfirst($id), [new Column('name', 'Name', false, 'name')], [new Row('k1', ['name' => new Cell('a')])], wide: $wide);
    }
}
