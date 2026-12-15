<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\BoxAge;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlockTest extends TestCase
{
    public function testATableIsReadyWithItsContent(): void
    {
        $table = new Table('stubs', 'Stubs', [], []);
        $block = Block::table($table);
        static::assertSame([Block::TABLE, BlockState::Ready, $table], [$block->type, $block->state, $block->content]);
    }

    public function testTilesAreReadyWithTheirContent(): void
    {
        $tiles = [new Tile('Requests', '1,284', series: new Series([1, 3, 2], 0, 60)), new Tile('Server errors', '3', 'Responses with a 5xx status.', new Tag('Critical', 'bad'), sort: 'problems')];
        $block = Block::tiles($tiles);

        static::assertSame([Block::TILES, BlockState::Ready, $tiles, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('tiles', Block::TILES);
        static::assertSame(['', null, null, null, null], [(new Tile('Average', '7 ms'))->definition, (new Tile('Average', '7 ms'))->tag, (new Tile('Average', '7 ms'))->series, (new Tile('Average', '7 ms'))->sort, (new Tile('Average', '7 ms'))->table]);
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
        static::assertSame(['', ''], [Block::unavailable(Block::TILES, BlockState::Error)->title, Block::unavailable(Block::TILES, BlockState::Error)->text]);
    }

    public function testAReadingBlockSaysSo(): void
    {
        $tiles = Block::tiles([new Tile('Hits', '12')]);
        $partial = $tiles->withReading();

        static::assertFalse($tiles->reading);
        static::assertFalse(Block::unavailable(Block::TABLE, BlockState::Empty)->reading);
        static::assertSame([Block::TILES, BlockState::Ready, $tiles->content, true], [$partial->type, $partial->state, $partial->content, $partial->reading]);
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
        $notice = new Notice('warn', 'Title');

        yield 'notice' => ['notice', static fn(): Block => Block::notice($notice), $notice];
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
            ['mysql.main', 'MySQL · main', 'ok', null, [], false, null],
            [$head->id, $head->name, $head->verdict, $head->version, $head->notes, $head->reading, $head->readAt],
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

    public function testTheBoxBeingReadIsAReadingBlock(): void
    {
        $boxes = [FigureBox::beingRead('More figures')];
        $block = Block::figureBoxes($boxes);

        static::assertSame([Block::FIGURE_BOXES, BlockState::Ready, $boxes, true], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('figure_boxes', Block::FIGURE_BOXES);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/figure_boxes.html.twig');
        static::assertSame('More figures', $boxes[0]->title);
    }

    public function testAnAgeCarriesAToneAndAReasonOnlyWhenGiven(): void
    {
        $age = new BoxAge('read 2 min ago');
        $late = new BoxAge('read 2 min ago', 'warn', 'It did not answer.');

        static::assertSame(['read 2 min ago', null, null], [$age->text, $age->tone, $age->reason]);
        static::assertSame(['read 2 min ago', 'warn', 'It did not answer.'], [$late->text, $late->tone, $late->reason]);
    }

    public function testATableSaysNothingOnHoverOfItsTitleUnlessGivenAHint(): void
    {
        static::assertNull((new Table('routes', 'Routes', [], []))->hint);
        static::assertSame('the slowest on average', (new Table('queries', 'Slowest queries', [], [], hint: 'the slowest on average'))->hint);
    }

    public function testATableTakesAnAgeWithoutLosingWhatItHolds(): void
    {
        $columns = [new Column('query', 'Query', false)];
        $rows = [new Row('q1', ['query' => new Cell('SELECT 1', kind: 'sql')])];
        $table = new Table('queries', 'Slowest queries', $columns, $rows, 3, 'query', 'queries', false, 'a hint');
        $age = new BoxAge('read 2 min ago', 'warn', 'It did not answer.');
        $aged = $table->withAge($age);
        $parts = static fn(Table $shown): array => [$shown->id, $shown->title, $shown->columns, $shown->rows, $shown->remaining, $shown->noun, $shown->nounFor(2), $shown->titled, $shown->hint];

        static::assertNull($table->age);
        static::assertSame($age, $aged->age);
        static::assertSame($parts($table), $parts($aged));
        static::assertSame(['queries', 'Slowest queries', $columns, $rows, 3, 'query', 'queries', false, 'a hint'], $parts($aged));
    }

    public function testAFigureAtZeroOrWithoutValueIsMuted(): void
    {
        $states = static fn(Figure $figure): array => [$figure->isMuted(), $figure->isMissing()];
        $figure = new Figure('Queue');

        static::assertSame(['Queue', Tile::NO_VALUE, null, null, false], [$figure->label, $figure->value, $figure->hint, $figure->mark, $figure->setting]);
        static::assertSame([true, true], $states($figure));
        static::assertSame([true, false], $states(new Figure('Queue', '0')));
        static::assertSame([false, false], $states(new Figure('Queue', '0 %')));
        static::assertSame([false, false], $states(new Figure('Queue', '12')));
        static::assertSame([false, false], $states(new Figure('Queue', '')));
    }

    public function testASectionIsReadyAndReadingWhenOneOfItsBlocksIs(): void
    {
        $section = new Section('commands', 'Commands', [Block::tiles([])]);
        $block = Block::section($section);

        static::assertSame([Block::SECTION, BlockState::Ready, $section, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/section.html.twig');
        static::assertTrue(Block::section(new Section('messages', 'Messages', [Block::tiles([])], tallies: [Block::tally(new Tally('Queues', status: 'Counting…'))->withReading()]))->reading);
        static::assertTrue(Block::section(new Section('messages', 'Messages', [Block::tiles([])->withReading()]))->reading);
        static::assertFalse(Block::section(new Section('messages', 'Messages', [], tallies: [Block::tally(new Tally('Queues', status: 'Counting…'))]))->reading);
    }

    public function testNoBlockIsLeftForTheMapThePlacesTheAlertsOrTheStatus(): void
    {
        foreach (['MAP', 'PLACES', 'ALERTS', 'STATUS'] as $constant) {
            static::assertFalse(\defined(Block::class . '::' . $constant), $constant);
        }
        static::assertFalse(class_exists('Jmonitor\\JmonitorBundle\\Dashboard\\View\\Status'), 'the name of a screen is its title');
        foreach (['map', 'places', 'alerts', 'status'] as $type) {
            static::assertFileDoesNotExist(__DIR__ . '/../../../templates/dashboard/block/' . $type . '.html.twig');
        }
        static::assertFileDoesNotExist(__DIR__ . '/../../../templates/dashboard/_box.html.twig');
    }

    public function testTheCardsOfTheScreensAreReadyWithTheirDigestsAndNameTheirTemplate(): void
    {
        $lines = array_map(static fn(int $rank): DigestLine => DigestLine::valued(new Cell('route ' . $rank), (string) $rank), range(1, Digest::MAX_LINES + 2));
        $digest = new Digest('requests', 'Requests', 'warn', [[new DigestFigure('Requests', '12')]], $lines);
        $block = Block::digests([$digest]);

        static::assertSame([Block::DIGESTS, BlockState::Ready, [$digest], false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('digests', Block::DIGESTS);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/digests.html.twig');
        static::assertSame(\array_slice($lines, 0, Digest::MAX_LINES), $digest->lines);
        static::assertSame([[], false], [(new Digest('cache', 'Cache', 'ok', []))->lines, $digest->empty]);
    }

    public function testTheCurvesOfTheActivityAreReadyOrAwaitedAndNameTheirTemplate(): void
    {
        $figure = new DigestFigure('Requests', '12');
        $ready = Block::activity([$figure]);
        $awaited = Block::awaitedActivity(['Requests']);

        static::assertSame(['activity', BlockState::Ready, [$figure], false], [$ready->type, $ready->state, $ready->content, $ready->reading]);
        static::assertSame(['awaited_activity', BlockState::Ready, ['Requests'], true], [$awaited->type, $awaited->state, $awaited->content, $awaited->reading]);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/activity.html.twig');
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/awaited_activity.html.twig');
    }

    public function testAFigureOfADigestIsMutedAtZeroOrWithoutValueAndTakesTheToneOfTheTagOfItsTile(): void
    {
        $tiles = [
            new Tile('Requests', '12', 'Requests answered', series: new Series([1, 2], 0, 60)),
            new Tile('Server errors', '3', tag: new Tag('Critical', 'bad')),
            new Tile('Slow requests', '0'),
            new Tile('Last one', Tile::NO_VALUE, tag: new Tag('Info', 'info')),
        ];

        $requests = DigestFigure::ofTile($tiles, 'Requests', 'Their requests');
        static::assertSame(['Their requests', '12', 'Requests answered', [1, 2], null, false], [$requests->label, $requests->value, $requests->definition, $requests->series?->values, $requests->tone, $requests->isMuted()]);
        static::assertSame(['Server errors', 'bad'], [DigestFigure::ofTile($tiles, 'Server errors')->label, DigestFigure::ofTile($tiles, 'Server errors')->tone]);
        static::assertSame([true, true, null], [DigestFigure::ofTile($tiles, 'Slow requests')->isMuted(), DigestFigure::ofTile($tiles, 'Last one')->isMuted(), DigestFigure::ofTile($tiles, 'Last one')->tone]);

        $this->expectException(\LogicException::class);
        DigestFigure::ofTile($tiles, 'Average');
    }

    public function testALineOfADigestShowsItsWorstTagOrElseItsValue(): void
    {
        $name = new Cell('GET app_hello');
        $worst = new Tag('2 × 5xx', 'bad');

        $tagged = DigestLine::of($name, [$worst, new Tag('1 slow', 'warn')], '12 ms', 'p95');
        static::assertSame([$name, $worst, null, null], [$tagged->name, $tagged->tag, $tagged->label, $tagged->value]);

        $valued = DigestLine::of($name, [], '12 ms', 'p95');
        static::assertSame([$name, null, 'p95', '12 ms'], [$valued->name, $valued->tag, $valued->label, $valued->value]);
        static::assertNull(DigestLine::valued($name, '3')->label);
    }

    public function testASettingHasNeitherHintMarkNorLinkUnlessGiven(): void
    {
        $setting = new CardSetting('Slow request', 'from 1 000 ms', 'jmonitor.recording.slow_threshold');
        static::assertSame([null, null], [$setting->mark, $setting->link]);
        $plain = new CardSetting('Storage', 'default');
        static::assertSame([null, null, null], [$plain->hint, $plain->mark, $plain->link]);
    }
}
