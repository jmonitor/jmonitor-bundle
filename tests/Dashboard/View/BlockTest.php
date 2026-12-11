<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\BoxAge;
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\CardRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Cards;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTile;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTiles;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNav;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Dashboard\View\Vital;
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

    public function testTilesAreReadyWithTheirContentAndNameTheirTemplate(): void
    {
        $tiles = [new Tile('Requests', '1,284', series: [1, 3, 2]), new Tile('Server errors', '3', 'Responses with a 5xx status.', new Tag('Critical', 'bad'), sort: 'problems')];
        $block = Block::tiles($tiles);

        static::assertSame([Block::TILES, BlockState::Ready, $tiles, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('tiles', Block::TILES);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/tiles.html.twig');
        static::assertSame(['', null, [], null, null], [(new Tile('Average', '7 ms'))->definition, (new Tile('Average', '7 ms'))->tag, (new Tile('Average', '7 ms'))->series, (new Tile('Average', '7 ms'))->sort, (new Tile('Average', '7 ms'))->table]);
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
        $subnav = new SubNav('Stack', []);
        $notice = new Notice('warn', 'Title');
        $tiles = new ComponentTiles([new ComponentTile('php', 'PHP', 'ok')]);

        yield 'subnav' => ['subnav', static fn(): Block => Block::subnav($subnav), $subnav];
        yield 'notice' => ['notice', static fn(): Block => Block::notice($notice), $notice];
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

    public function testTheDotOfAComponentTileTakesTheToneOfItsFirstLineElseOfItsVerdict(): void
    {
        $warning = new ComponentLine('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full');
        $critical = new ComponentLine('php.end_of_life', 'Critical', 'bad', 'PHP 8.1 has reached its end of life');
        $unknown = new ComponentLine('php.failed', 'Unknown', 'unknown', 'PHP could not be read');
        $tone = static fn(string $verdict, ComponentLine ...$lines): string => (new ComponentTile('php', 'PHP', $verdict, lines: array_values($lines)))->tone();

        static::assertSame('ok', $tone('ok'));
        static::assertSame('bad', $tone('bad'), 'without a line, the verdict colours the dot');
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

    public function testCardsAreReadyWithTheirColumnsAndNameTheirTemplate(): void
    {
        $components = Card::ofRows('components', 'Components', [new CardRow('component-php', 'PHP', 'ok', value: '8.4.1', path: 'stack/php')], 'read now');
        $versions = Card::ofVersions('versions', 'Versions', [new CardSetting('jmonitor/collector', 'v2.6.0', mark: new Mark('ok', 'Up to date'))]);
        $cards = new Cards([$components], [$versions]);
        $block = Block::cards($cards);

        static::assertSame([Block::CARDS, BlockState::Ready, $cards, false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('cards', Block::CARDS);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/cards.html.twig');
        static::assertSame([[$components], [$versions]], [$cards->main, $cards->side]);
        static::assertSame([], (new Cards([$components]))->side);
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

    public function testAFigureOfADigestIsMutedAtZeroOrWithoutValueAndTakesTheToneOfTheTagOfItsTile(): void
    {
        $tiles = [
            new Tile('Requests', '12', 'Requests answered', series: [1, 2]),
            new Tile('Server errors', '3', tag: new Tag('Critical', 'bad')),
            new Tile('Slow requests', '0'),
            new Tile('Last one', Tile::NO_VALUE, tag: new Tag('Info', 'info')),
        ];

        $requests = DigestFigure::ofTile($tiles, 'Requests', 'Their requests');
        static::assertSame(['Their requests', '12', 'Requests answered', [1, 2], null, null, false], [$requests->label, $requests->value, $requests->definition, $requests->series, $requests->share, $requests->tone, $requests->isMuted()]);
        static::assertSame(['Server errors', 'bad'], [DigestFigure::ofTile($tiles, 'Server errors')->label, DigestFigure::ofTile($tiles, 'Server errors')->tone]);
        static::assertSame([true, true, null], [DigestFigure::ofTile($tiles, 'Slow requests')->isMuted(), DigestFigure::ofTile($tiles, 'Last one')->isMuted(), DigestFigure::ofTile($tiles, 'Last one')->tone]);
        static::assertSame([null, 0, 76, 100, null], [
            $requests->percent(),
            DigestFigure::ofTile($tiles, 'Requests', share: -1.0)->percent(),
            DigestFigure::ofTile($tiles, 'Requests', share: 0.756)->percent(),
            DigestFigure::ofTile($tiles, 'Requests', share: 3.0)->percent(),
            DigestFigure::ofTile($tiles, 'Requests', share: \NAN)->percent(),
        ]);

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

    public function testTheWebServerThatAnsweredIsReadyWithItsNameAndNamesItsTemplate(): void
    {
        $block = Block::server('web-1');

        static::assertSame([Block::SERVER, BlockState::Ready, 'web-1', false], [$block->type, $block->state, $block->content, $block->reading]);
        static::assertSame('server', Block::SERVER);
        static::assertFileExists(__DIR__ . '/../../../templates/dashboard/block/server.html.twig');
    }

    public function testACardOfRowsCarriesItsMentionItsNoticeAndWhatWasLeftOut(): void
    {
        $notice = new Notice('warn', 'The live stack needs a working cache');
        $row = new CardRow('component-mysql.main', 'MySQL', 'bad', 'main', '8.4.3', true, 'stack/mysql', ['instance' => 'main']);
        $card = Card::ofRows('components', 'Components', [$row], 'read now', $notice, '2 more connections');

        static::assertSame(['components', 'Components', Card::LIST, [$row], 'read now', false, $notice, '2 more connections'], [$card->id, $card->title, $card->shape, $card->rows, $card->mention, $card->code, $card->notice, $card->more]);
        $bare = Card::ofRows('application', 'Application', []);
        static::assertSame([Card::LIST, [], null, false, null, null], [$bare->shape, $bare->rows, $bare->mention, $bare->code, $bare->notice, $bare->more]);
        static::assertSame('list', Card::LIST);
    }

    public function testARowOfACardHasNeitherDetailValueReadingNorLinkUnlessGiven(): void
    {
        $row = new CardRow('component-memcached', 'Memcached', 'unknown');

        static::assertSame(['component-memcached', 'Memcached', 'unknown', null, null, false, null, []], [$row->id, $row->name, $row->tone, $row->detail, $row->value, $row->reading, $row->path, $row->query]);
    }

    public function testACardOfSettingsOrOfVersionsHasNeitherNoticeNorLineLeftOut(): void
    {
        $setting = new CardSetting('Slow request', 'from 1 000 ms', 'jmonitor.recording.slow_threshold');
        $settings = Card::ofSettings('configuration', 'Configuration', [$setting], 'config/packages/jmonitor.yaml', true);
        $versions = Card::ofVersions('versions', 'Versions', [$setting]);

        static::assertSame([Card::SETTINGS, [$setting], 'config/packages/jmonitor.yaml', true, null, null], [$settings->shape, $settings->rows, $settings->mention, $settings->code, $settings->notice, $settings->more]);
        static::assertSame([Card::VERSIONS, null, false, null, null], [$versions->shape, $versions->mention, $versions->code, $versions->notice, $versions->more]);
        static::assertFalse(Card::ofSettings('configuration', 'Configuration', [])->code);
        static::assertSame(['settings', 'versions'], [Card::SETTINGS, Card::VERSIONS]);
        static::assertSame([null, null], [$setting->mark, $setting->link]);
        $plain = new CardSetting('Storage', 'default');
        static::assertSame([null, null, null], [$plain->hint, $plain->mark, $plain->link]);
    }
}
