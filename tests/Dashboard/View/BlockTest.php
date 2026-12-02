<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\Alerts;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckList;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCards;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTile;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTiles;
use Jmonitor\JmonitorBundle\Dashboard\View\Facts;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauges;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\Status;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNav;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Dashboard\View\Vital;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlockTest extends TestCase
{
    public function testCardsAndTablesAreReadyWithTheirContent(): void
    {
        $cards = Block::cards([]);
        static::assertSame([Block::CARDS, BlockState::Ready, []], [$cards->type, $cards->state, $cards->content]);

        $card = new Card('Hits', '12');
        static::assertSame([$card], Block::cards([$card])->content);

        $table = new Table('stubs', 'Stubs', [], []);
        $block = Block::table($table);
        static::assertSame([Block::TABLE, BlockState::Ready, $table], [$block->type, $block->state, $block->content]);
    }

    public function testTilesAreReadyWithTheirContentAndNameTheirTemplate(): void
    {
        $tiles = [new Tile('Requests', '1,284', series: [1, 3, 2], namesPage: true), new Tile('Server errors', '3', 'Responses with a 5xx status.', new Tag('Critical', 'bad'), sort: 'problems')];
        $block = Block::tiles($tiles);

        static::assertSame([Block::TILES, BlockState::Ready, $tiles, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('tiles', Block::TILES);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/tiles.html.twig');
        static::assertSame(['', null, [], null, false], [(new Tile('Average', '7 ms'))->definition, (new Tile('Average', '7 ms'))->tag, (new Tile('Average', '7 ms'))->series, (new Tile('Average', '7 ms'))->sort, (new Tile('Average', '7 ms'))->namesPage]);
    }

    public function testATagLeadsToNoScreenUnlessItNamesOne(): void
    {
        static::assertNull((new Tag('N+1', 'warn'))->path);
        static::assertSame('queries', (new Tag('N+1', 'warn', 'queries'))->path);
    }

    public function testATableShowsItsLineOfTitleUnlessToldNot(): void
    {
        static::assertTrue((new Table('routes', 'Routes', [], []))->titled);
        static::assertFalse((new Table('routes', 'Routes', [], [], titled: false))->titled);
    }

    public function testAnUnavailableBlockHasNoContent(): void
    {
        $block = Block::unavailable(Block::TABLE, BlockState::Empty, 'T', 'X');

        static::assertSame([Block::TABLE, BlockState::Empty, null, 'T', 'X'], [$block->type, $block->state, $block->content, $block->title, $block->text]);
        static::assertSame(['', ''], [Block::unavailable(Block::CARDS, BlockState::Error)->title, Block::unavailable(Block::CARDS, BlockState::Error)->text]);
    }

    public function testAReadingBlockSaysSo(): void
    {
        $cards = Block::cards([new Card('Hits', '12')]);
        $partial = $cards->withReading();

        static::assertFalse($cards->reading);
        static::assertFalse(Block::unavailable(Block::TABLE, BlockState::Empty)->reading);
        static::assertTrue(Block::unavailable(Block::TABLE, BlockState::Reading)->reading);
        static::assertSame([Block::CARDS, BlockState::Ready, $cards->content, true], [$partial->type, $partial->state, $partial->content, $partial->reading]);
    }

    public function testAnUnavailableBlockCannotBeReady(): void
    {
        $this->expectException(\LogicException::class);

        Block::unavailable(Block::TABLE, BlockState::Ready);
    }

    /**
     * @return iterable<string, array{string, \Closure(): Block, object}>
     */
    public static function stackBlocks(): iterable
    {
        $subnav = new SubNav('Stack', []);
        $notice = new Notice('warn', 'Title');
        $checks = new CheckList([]);
        $components = new ComponentCards([]);
        $tiles = new ComponentTiles([new ComponentTile('php', 'PHP', 'ok')]);
        $gauges = new Gauges('Memory', []);
        $facts = new Facts('Runtime', []);

        yield 'subnav' => ['subnav', static fn(): Block => Block::subnav($subnav), $subnav];
        yield 'notice' => ['notice', static fn(): Block => Block::notice($notice), $notice];
        yield 'checks' => ['checks', static fn(): Block => Block::checks($checks), $checks];
        yield 'components' => ['components', static fn(): Block => Block::components($components), $components];
        yield 'component tiles' => ['component_tiles', static fn(): Block => Block::componentTiles($tiles), $tiles];
        yield 'gauges' => ['gauges', static fn(): Block => Block::gauges($gauges), $gauges];
        yield 'facts' => ['facts', static fn(): Block => Block::facts($facts), $facts];
    }

    /**
     * @param \Closure(): Block $create
     */
    #[DataProvider('stackBlocks')]
    public function testAStackBlockIsReadyWithItsContentAndNamesItsTemplate(string $type, \Closure $create, object $content): void
    {
        $block = $create();

        static::assertSame([$type, BlockState::Ready, $content, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame($type, \constant(Block::class . '::' . strtoupper($type)));
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/' . $type . '.html.twig');
    }

    /**
     * @param \Closure(): Block $create
     */
    #[DataProvider('stackBlocks')]
    public function testAStackBlockCanBeReading(string $type, \Closure $create, object $content): void
    {
        $block = $create()->withReading();

        static::assertSame([$type, BlockState::Ready, $content, true], [$block->type, $block->state, $block->content, $block->reading]);
    }

    public function testARowOfComponentTilesHasNeitherSentenceNorAbsentComponentUnlessGiven(): void
    {
        $row = new ComponentTiles([]);
        $tile = new ComponentTile('mysql.main', 'MySQL · main', 'ok');

        static::assertSame([[], null, []], [$row->tiles, $row->more, $row->absent]);
        static::assertSame(
            ['mysql.main', 'MySQL · main', 'ok', [], [], null, null, [], null, false, null],
            [$tile->id, $tile->name, $tile->verdict, $tile->figures, $tile->lines, $tile->version, $tile->path, $tile->query, $tile->hint, $tile->reading, $tile->readAt],
        );
        static::assertNull((new ComponentLine('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full'))->cause);
    }

    public function testAComponentTileIsFramedByTheToneOfItsFirstLine(): void
    {
        $warning = new ComponentLine('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full');
        $critical = new ComponentLine('php.end_of_life', 'Critical', 'bad', 'PHP 8.1 has reached its end of life');
        $unknown = new ComponentLine('php.failed', 'Unknown', 'unknown', 'PHP could not be read');
        $tone = static fn(string $verdict, ComponentLine ...$lines): ?string => (new ComponentTile('php', 'PHP', $verdict, lines: array_values($lines)))->tone();

        static::assertNull($tone('ok'));
        static::assertNull($tone('bad'), 'the verdict alone frames nothing');
        static::assertSame('bad', $tone('bad', $critical, $warning));
        static::assertSame('warn', $tone('bad', $warning, $critical), 'the lines come sorted: the first one decides');
        static::assertSame('unknown', $tone('unknown', $unknown));
    }

    public function testAFigureAtZeroWithoutValueOrBeingReadIsMuted(): void
    {
        $states = static fn(string $value): array => [(new Vital('Queue', $value))->isMuted(), (new Vital('Queue', $value))->isMissing(), (new Vital('Queue', $value))->isReading(), (new Vital('Queue', $value))->isRead()];

        static::assertSame([false, false, false, true], $states('12 %'));
        static::assertSame([true, false, false, true], $states('0'));
        static::assertSame([true, true, false, false], $states(Tile::NO_VALUE));
        static::assertSame([true, false, true, false], $states('Reading…'));
        static::assertSame([false, false, false, true], $states('0 %'));
        static::assertSame([false, false, false, true], $states(''));
        static::assertSame('Reading…', Vital::READING);
    }

    public function testASectionIsReadyAndReadingWhenOneOfItsBlocksIs(): void
    {
        $section = new Section('commands', 'Commands', 'Runs of bin/console.', [Block::cards([])]);
        $block = Block::section($section);

        static::assertSame([Block::SECTION, BlockState::Ready, $section, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/section.html.twig');
        static::assertTrue(Block::section(new Section('messages', 'Messages', '', [Block::cards([]), Block::unavailable(Block::FACTS, BlockState::Reading)]))->reading);
        static::assertTrue(Block::section(new Section('messages', 'Messages', '', [Block::cards([])->withReading()]))->reading);
        static::assertFalse(Block::section(new Section('messages', 'Messages', '', [], empty: ['title' => 'Nothing', 'text' => '']))->reading);
    }

    public function testAStatusAndAlertsAreReadyWithTheirContentAndNameTheirTemplate(): void
    {
        $status = new Status('Overview', new Mark('ok', 'Answers normally'));
        $alerts = new Alerts([new Alert('requests.server_errors', new Mark('bad', 'Critical'), '12 server errors', 'Requests', 'requests', ['period' => '1h'])]);

        foreach ([[Block::STATUS, Block::status($status), $status], [Block::ALERTS, Block::alerts($alerts), $alerts]] as [$type, $block, $content]) {
            static::assertSame([$type, BlockState::Ready, $content, false], [$block->type, $block->state, $block->content, $block->reading]);
            static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/' . $type . '.html.twig');
        }

        static::assertSame(['status', 'alerts'], [Block::STATUS, Block::ALERTS]);
    }

    public function testAStatusMayGoWithoutMark(): void
    {
        $status = new Status('Overview');

        static::assertSame('Overview', $status->title);
        static::assertNull($status->mark);
    }

    public function testAFactListMayCarryANote(): void
    {
        static::assertNull((new Facts('Runtime', []))->note);
        static::assertSame('Messages waiting in each transport, counted just now', (new Facts('Queues', [], 'Messages waiting in each transport, counted just now'))->note);
    }
}
