<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\Alerts;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\BoxAge;
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckList;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTile;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTiles;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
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
        $tiles = new ComponentTiles([new ComponentTile('php', 'PHP', 'ok')]);

        yield 'subnav' => ['subnav', static fn(): Block => Block::subnav($subnav), $subnav];
        yield 'notice' => ['notice', static fn(): Block => Block::notice($notice), $notice];
        yield 'checks' => ['checks', static fn(): Block => Block::checks($checks), $checks];
        yield 'component tiles' => ['component_tiles', static fn(): Block => Block::componentTiles($tiles), $tiles];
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

    public function testTheHeadOfAComponentIsReadyWithItsContentAndNamesItsTemplate(): void
    {
        $head = new ComponentHead('mysql.main', 'MySQL · main', 'ok');
        $block = Block::componentHead($head);

        static::assertSame([Block::COMPONENT_HEAD, BlockState::Ready, $head, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('component_head', Block::COMPONENT_HEAD);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/component_head.html.twig');
        static::assertTrue($block->withReading()->reading);
        static::assertFalse(Block::componentHead(new ComponentHead('redis', 'Redis', 'unknown', reading: true))->reading, 'a head never read only asks for the rest of the page when its screen says so');
        static::assertSame(
            ['mysql.main', 'MySQL · main', 'ok', null, null, [], false, null],
            [$head->id, $head->name, $head->verdict, $head->version, $head->versionHint, $head->notes, $head->reading, $head->readAt],
        );
    }

    public function testTheChecksOfAComponentAreReadyWithTheirContentAndNameTheirTemplate(): void
    {
        $check = new ComponentCheck('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', 'Once full, OPcache caches no new script.');
        $block = Block::componentChecks([$check]);

        static::assertSame([Block::COMPONENT_CHECKS, BlockState::Ready, [$check], false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('component_checks', Block::COMPONENT_CHECKS);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/component_checks.html.twig');
        static::assertSame([], Block::componentChecks([])->content);
        static::assertSame(
            ['php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', 'Once full, OPcache caches no new script.', null, null],
            [$check->id, $check->word, $check->tone, $check->title, $check->explanation, $check->cause, $check->age],
        );
    }

    public function testTheBoxesOfFiguresAreReadyWithTheirContentAndReadingWhenOneOfThemIs(): void
    {
        $boxes = [FigureBox::ofFigures('Usage', [new Figure('Connections', '9 / 151')]), FigureBox::ofNames('Bundles', ['FrameworkBundle'])];
        $block = Block::figureBoxes($boxes);

        static::assertSame([Block::FIGURE_BOXES, BlockState::Ready, $boxes, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('figure_boxes', Block::FIGURE_BOXES);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/figure_boxes.html.twig');
        static::assertFalse(Block::figureBoxes([])->reading);
        static::assertTrue(Block::figureBoxes([...$boxes, FigureBox::beingRead('More figures')])->reading);
        static::assertTrue($block->withReading()->reading);
    }

    public function testABoxHoldsFiguresOrNamesOrIsBeingRead(): void
    {
        $figure = new Figure('Connections', '9 / 151');
        $age = new BoxAge('read 2 min ago');
        $figures = FigureBox::ofFigures('Usage', [$figure], 'As cached by MySQL', $age);
        $names = FigureBox::ofNames('Bundles', ['FrameworkBundle', 'TwigBundle'], 'In the order of the kernel', $age);
        $reading = FigureBox::beingRead('More figures');
        $parts = static fn(FigureBox $box): array => [$box->title, $box->figures, $box->names, $box->reading, $box->hint, $box->age, $box->isEmpty()];

        static::assertSame(['Usage', [$figure], [], false, 'As cached by MySQL', $age, false], $parts($figures));
        static::assertSame(['Bundles', [], ['FrameworkBundle', 'TwigBundle'], false, 'In the order of the kernel', $age, false], $parts($names));
        static::assertSame(['More figures', [], [], true, null, null, false], $parts($reading));
        static::assertSame(['Usage', [], [], false, null, null, true], $parts(FigureBox::ofFigures('Usage', [])));
        static::assertSame(['Bundles', [], [], false, null, null, true], $parts(FigureBox::ofNames('Bundles', [])));
        static::assertSame(['read 2 min ago', null, null], [$age->text, $age->tone, $age->reason]);
        static::assertSame(['read 2 min ago', 'warn', 'It did not answer.'], [($late = new BoxAge('read 2 min ago', 'warn', 'It did not answer.'))->text, $late->tone, $late->reason]);
    }

    public function testABoxTakesAnAgeWithoutLosingWhatItHolds(): void
    {
        $figure = new Figure('Flex recipes', '3 outdated');
        $age = new BoxAge('read 2 min ago');
        $parts = static fn(FigureBox $box): array => [$box->title, $box->figures, $box->names, $box->reading, $box->hint, $box->age];

        static::assertSame(['Flex', [$figure], [], false, 'A note', $age], $parts(FigureBox::ofFigures('Flex', [$figure], 'A note')->withAge($age)));
        static::assertSame(['Recipes', [], ['symfony/flex'], false, null, $age], $parts(FigureBox::ofNames('Recipes', ['symfony/flex'], age: new BoxAge('read earlier'))->withAge($age)));
        static::assertNull(FigureBox::ofFigures('Flex', [$figure])->age);
    }

    public function testATableSaysNothingOnHoverOfItsTitleUnlessGivenAHint(): void
    {
        static::assertNull((new Table('routes', 'Routes', [], []))->hint);
        static::assertSame('the slowest on average', (new Table('queries', 'Slowest queries', [], [], counted: false, hint: 'the slowest on average'))->hint);
    }

    public function testATableTakesAnAgeWithoutLosingWhatItHolds(): void
    {
        $columns = [new Column('query', 'Query', false)];
        $rows = [new Row('q1', ['query' => new Cell('SELECT 1', kind: 'sql')])];
        $table = new Table('queries', 'Slowest queries', $columns, $rows, 3, 'query', 'queries', 'a note', true, 'a footnote', false, false, 'a hint');
        $age = new BoxAge('read 2 min ago', 'warn', 'It did not answer.');
        $aged = $table->withAge($age);
        $parts = static fn(Table $shown): array => [$shown->id, $shown->title, $shown->columns, $shown->rows, $shown->remaining, $shown->noun, $shown->nounFor(2), $shown->note, $shown->partsLegend, $shown->footnote, $shown->titled, $shown->counted, $shown->hint];

        static::assertNull($table->age);
        static::assertSame($age, $aged->age);
        static::assertSame($parts($table), $parts($aged));
        static::assertSame(['queries', 'Slowest queries', $columns, $rows, 3, 'query', 'queries', 'a note', true, 'a footnote', false, false, 'a hint'], $parts($aged));
    }

    public function testABoxIsFramedByTheWorstToneOfItsFiguresMarkedCriticalOrWarning(): void
    {
        $plain = new Figure('Clients', '12');
        $info = new Figure('Hit rate', '61.2 %', mark: new Mark('info', 'Info'));
        $warning = new Figure('Memory', '92.4 %', mark: new Mark('warn', 'Warning'));
        $critical = new Figure('Connections', '151 / 151', mark: new Mark('bad', 'Critical'));
        $tone = static fn(Figure ...$figures): ?string => FigureBox::ofFigures('Usage', array_values($figures))->tone();

        $healthy = new Figure('Verdict', 'fine', mark: new Mark('ok', 'Healthy'));
        $unknown = new Figure('Verdict', 'not read', mark: new Mark('unknown', 'Unknown'));

        static::assertSame([null, null, 'warn', 'bad'], [$plain->tone(), $info->tone(), $warning->tone(), $critical->tone()]);
        static::assertSame([null, null], [$healthy->tone(), $unknown->tone()], 'only a critical or a warning mark gives a tone');
        static::assertNull($tone($plain));
        static::assertNull($tone($plain, $info), 'an Info mark frames nothing');
        static::assertNull($tone($healthy, $unknown, $info), 'neither does any other mark');
        static::assertSame('bad', $tone($plain, $info, $warning, $critical), 'a warning that comes first does not hide a critical one');
        static::assertSame('bad', $tone($critical, $warning));
        static::assertSame('warn', $tone($info, $warning, $plain, $warning));
        static::assertNull(FigureBox::ofNames('Bundles', ['TwigBundle'])->tone());
        static::assertNull(FigureBox::beingRead('More figures')->tone());
    }

    public function testAFigureOfABoxAtZeroOrWithoutValueIsMuted(): void
    {
        $states = static fn(Figure $figure): array => [$figure->isMuted(), $figure->isMissing()];
        $figure = new Figure('Queue');

        static::assertSame(['Queue', Tile::NO_VALUE, null, null, null, false], [$figure->label, $figure->value, $figure->hint, $figure->mark, $figure->share, $figure->setting]);
        static::assertSame([true, true], $states($figure));
        static::assertSame([true, false], $states(new Figure('Queue', '0')));
        static::assertSame([false, false], $states(new Figure('Queue', '0 %')));
        static::assertSame([false, false], $states(new Figure('Queue', '12')));
        static::assertSame([false, false], $states(new Figure('Queue', '')));
    }

    public function testASectionIsReadyAndReadingWhenOneOfItsBlocksIs(): void
    {
        $section = new Section('commands', 'Commands', 'Runs of bin/console.', [Block::cards([])]);
        $block = Block::section($section);

        static::assertSame([Block::SECTION, BlockState::Ready, $section, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/section.html.twig');
        static::assertTrue(Block::section(new Section('messages', 'Messages', '', [Block::cards([]), Block::unavailable(Block::TALLY, BlockState::Reading)]))->reading);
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
}
