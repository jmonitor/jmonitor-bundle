<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Twig;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Modal;
use Jmonitor\JmonitorBundle\Dashboard\Page;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\TallyFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FakeHostUrls;
use Jmonitor\JmonitorBundle\Tests\Dashboard\StubScreen;
use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ModalTemplateTest extends TestCase
{
    public function testTheHeadTellsTheToneTheNameAndThePeriodAndClosesToThePage(): void
    {
        $modal = $this->modal([Block::tiles([self::raising('requests.server_errors', 'bad', 'Critical', '2 server errors')]), Block::table(self::table('routes'))]);
        $head = $modal->filter('.jm-modal__frame > .jm-modal__head');

        static::assertSame(['requests', 'JMonitor — Requests', 'ready'], [$modal->filter('.jm-modal__frame')->attr('data-jm-modal-content'), $modal->filter('.jm-modal__frame')->attr('data-jm-title'), $modal->filter('.jm-modal__frame')->attr('data-jm-state')]);
        static::assertSame(['span.jm-visually-hidden', 'span.jm-card__dot jm-card__dot--bad', 'h2.jm-modal__title', 'span.jm-modal__period', 'a.jm-modal__close'], $head->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['Critical', 'Requests', 'last 6 hours'], [$head->filter('.jm-visually-hidden')->text(), $head->filter('h2#jm-modal-title')->text(), $head->filter('.jm-modal__period')->text()]);
        static::assertSame(['/host/page/?menu=3&period=6h', 'Close', ''], [$head->filter('a#jm-modal-close')->attr('href'), $head->filter('a#jm-modal-close')->attr('aria-label'), $head->filter('a#jm-modal-close')->attr('data-jm-modal-close')]);
        static::assertSame('Healthy', $this->modal([Block::table(self::table('routes'))])->filter('.jm-modal__head .jm-visually-hidden')->text());
    }

    public function testEveryRaisedCheckIsALineThatSortsItsTable(): void
    {
        $tiles = [
            new Tile('Requests', '12'),
            self::raising('requests.server_errors', 'bad', 'Critical', '2 server errors', 'problems'),
            self::raising('requests.slow', 'warn', 'Warning', '1 slow request', 'slow'),
            self::raising('requests.other', 'warn', 'Warning', '3 others', 'other', 'missing'),
        ];
        $modal = $this->modal([Block::tiles($tiles), Block::table(self::table('routes'))]);
        $card = $modal->filter('.jm-modal__aside > section.jm-mchecks');

        static::assertSame(['jm-card jm-mchecks jm-mchecks--bad', 'jm-modal-checks'], [$card->attr('class'), $card->attr('aria-labelledby')]);
        static::assertSame('Checks', $card->filter('h3#jm-modal-checks')->text());
        static::assertSame([['1 critical', 'jm-tag jm-tag--bad jm-mchecks__count'], ['2 warnings', 'jm-tag jm-tag--warn jm-mchecks__count']], $card->filter('.jm-mchecks__count')->each(static fn(Crawler $count): array => [$count->text(), (string) $count->attr('class')]));
        static::assertSame([
            ['requests.server_errors', 'bad', 'Critical', '2 server errors', 'requests.server_errors'],
            ['requests.slow', 'warn', 'Warning', '1 slow request', 'requests.slow'],
            ['requests.other', 'warn', 'Warning', '3 others', 'requests.other'],
        ], $card->filter('li.jm-mchecks__line')->each(static fn(Crawler $line): array => [
            (string) $line->attr('data-jm-check'),
            (string) $line->attr('data-jm-severity'),
            $line->filter('.jm-visually-hidden')->text(),
            $line->filter('.jm-mchecks__headline')->text(),
            $line->filter('code.jm-mchecks__id')->text(),
        ]));
        static::assertSame([
            ['jm-modal-check-requests.server_errors', '/host/page/requests?menu=3&period=6h&sort=problems&dir=desc#jm-routes-wrap', '/host/fragment/requests?menu=3&period=6h&sort=problems&dir=desc'],
            ['jm-modal-check-requests.slow', '/host/page/requests?menu=3&period=6h&sort=slow&dir=desc#jm-routes-wrap', '/host/fragment/requests?menu=3&period=6h&sort=slow&dir=desc'],
        ], $card->filter('a.jm-mchecks__headline')->each(static fn(Crawler $link): array => [(string) $link->attr('id'), (string) $link->attr('href'), (string) $link->attr('data-jm-modal')]));
        static::assertSame('3 others', $card->filter('span.jm-mchecks__headline')->text(), 'a check whose table is not shown is no link');
        static::assertSame('1 warning', $this->modal([Block::tiles([self::raising('requests.slow', 'warn', 'Warning', '1 slow request')])])->filter('.jm-mchecks__count')->text());
    }

    public function testWithoutARaisedCheckThereIsNoCardOfChecks(): void
    {
        $modal = $this->modal([Block::tiles([new Tile('Requests', '12')]), Block::table(self::table('routes'))]);

        static::assertCount(0, $modal->filter('.jm-mchecks'));
        static::assertSame(['Totals'], $modal->filter('.jm-modal__aside h3')->each(static fn(Crawler $title): string => $title->text()));
    }

    public function testTheTotalsListEveryFigureUnderTheCurveOfTheFirstThatHasOne(): void
    {
        $tiles = [
            new Tile('Requests', '1,204', 'Requests answered.', series: [1, 4, 2]),
            new Tile('Average', '12 ms', series: [3, 3, 3]),
            new Tile('Server errors', '2', 'Answers with a 5xx status.', new Tag('Critical', 'bad'), sort: 'problems'),
            new Tile('Slow requests', '0'),
        ];
        $card = $this->modal([Block::tiles($tiles), Block::table(self::table('routes'))])->filter('section.jm-mtotals');

        static::assertSame('jm-modal-totals-totals', $card->attr('aria-labelledby'));
        static::assertCount(1, $card->filter('svg'));
        static::assertStringContainsString('Requests', (string) $card->filter('svg')->attr('aria-label'));
        static::assertSame([
            ['Requests', '1,204', 'Requests answered.', 'jm-dlist__figure', 'jm-dlist__value'],
            ['Average', '12 ms', null, 'jm-dlist__figure', 'jm-dlist__value'],
            ['Server errors', '2', 'Answers with a 5xx status.', 'jm-dlist__figure', 'jm-dlist__value jm-mtotals__value--bad'],
            ['Slow requests', '0', null, 'jm-dlist__figure jm-dlist__figure--zero', 'jm-dlist__value'],
        ], $card->filter('dl.jm-dlist__figures > div')->each(static fn(Crawler $figure): array => [
            (string) $figure->attr('data-jm-figure'),
            (string) $figure->attr('data-jm-value'),
            $figure->attr('title'),
            (string) $figure->attr('class'),
            (string) $figure->filter('dd')->attr('class'),
        ]));
        static::assertSame(['Requests', '1,204'], [$card->filter('dt')->eq(0)->text(), $card->filter('dd')->eq(0)->text()]);
        static::assertSame('2 Critical', $card->filter('dd')->eq(2)->text(), 'the tone of a figure is told by its word too');
    }

    public function testAShareIsDrawnAsABarWhenNoFigureHasACurve(): void
    {
        $card = $this->modal([Block::tiles([new Tile('Reads', '735'), new Tile('Hit rate', '75 %', share: 0.754)]), Block::table(self::table('pools'))])->filter('section.jm-mtotals');

        static::assertSame(['100', '75'], $card->filter('svg.jm-mtotals__bar rect')->each(static fn(Crawler $rect): string => (string) $rect->attr('width')));
        static::assertSame('true', $card->filter('svg.jm-mtotals__bar')->attr('aria-hidden'));
        static::assertCount(0, $this->modal([Block::tiles([new Tile('Reads', '0')])])->filter('.jm-mtotals svg'));
    }

    public function testASectionGivesItsTotalsItsTallyAndItsTableUnderItsOwnTitle(): void
    {
        $failed = self::raising('messages.failed', 'bad', 'Critical', '4 failed messages', 'messages.failed');
        $counted = Block::tally(new Tally('Queues', [new TallyFigure('async', '12'), new TallyFigure('failed', hint: 'Not counted.')], tag: 'now', tone: 'warn', definition: 'Messages waiting.'));
        $reading = Block::tally(new Tally('Queues', status: 'Counting…'))->withReading();
        $told = Block::tally(new Tally('Queues', tag: 'Not counted', tone: 'unknown', definition: 'The command timed out.'));
        $section = static fn(Block ...$tallies): Block => Block::section(new Section('messages', 'Messages', [Block::tiles([new Tile('Sent', '20'), $failed]), Block::table(self::table('messages'))], 'handled', 'desc', ['handled' => 'desc'], array_values($tallies)));
        $modal = $this->modal([$section($counted, $reading, $told), Block::section(new Section('commands', 'Commands', [Block::tiles([new Tile('Runs', '0')])]))], sort: '', path: 'background');

        static::assertSame(['Checks', 'Messages', 'Commands', 'Queues', 'Queues', 'Queues'], $modal->filter('.jm-modal__aside > section > .jm-card__head > h3')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['/host/page/background?menu=3&period=6h&sort=messages.failed&dir=desc#jm-messages', '/host/fragment/background?menu=3&period=6h&sort=messages.failed&dir=desc'], [$modal->filter('a.jm-mchecks__headline')->attr('href'), $modal->filter('a.jm-mchecks__headline')->attr('data-jm-modal')]);
        static::assertSame(['jm-modal-totals-messages', 'jm-modal-totals-commands'], $modal->filter('section.jm-mtotals')->each(static fn(Crawler $card): string => (string) $card->attr('aria-labelledby')));

        $tallies = $modal->filter('section.jm-mtally');
        static::assertSame(['jm-card jm-mtally jm-mtally--warn', 'jm-card jm-mtally', 'jm-card jm-mtally jm-mtally--unknown'], $tallies->each(static fn(Crawler $card): string => (string) $card->attr('class')));
        static::assertSame([null, '', null], $tallies->each(static fn(Crawler $card): ?string => $card->attr('data-jm-reading')));
        static::assertSame(['now', 'jm-tag jm-tag--warn jm-mtally__tag'], [$tallies->eq(0)->filter('.jm-mtally__tag')->text(), $tallies->eq(0)->filter('.jm-mtally__tag')->attr('class')]);
        static::assertSame([['async', '12', null], ['failed', '', 'Not counted.']], $tallies->eq(0)->filter('dl > div')->each(static fn(Crawler $figure): array => [(string) $figure->attr('data-jm-figure'), (string) $figure->attr('data-jm-value'), $figure->attr('title')]));
        static::assertSame('— Not counted.', $tallies->eq(0)->filter('dd')->eq(1)->text());
        static::assertSame('Messages waiting.', $tallies->eq(0)->filter('.jm-card__body > .jm-visually-hidden')->text());
        static::assertSame('Counting…', $tallies->eq(1)->filter('p.jm-mtally__status')->text());
        static::assertSame('The command timed out.', $tallies->eq(2)->filter('p.jm-mtally__reason')->text());

        $main = $modal->filter('.jm-modal__main');
        static::assertCount(1, $main->filter('#jm-messages'));
        static::assertSame(['Messages'], $main->filter('h3')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $main->filter('.jm-tile, #jm-commands'));
        static::assertCount(1, $modal->filter('.jm-modal__body.jm-modal__body--split[data-jm-modal-body]'));
    }

    public function testNoTitleOfTheFirstNorOfTheSecondLevelButItsOwn(): void
    {
        $blocks = [
            Block::tiles([new Tile('Requests', '12')]),
            Block::table(self::table('routes')),
            Block::unavailable(Block::TABLE, BlockState::Empty, 'Nothing yet', 'No query recorded yet.'),
            Block::section(new Section('messages', 'Messages', [Block::table(self::table('messages'))], 'handled', 'desc', ['handled' => 'desc'])),
        ];
        $modal = $this->modal($blocks);

        static::assertCount(0, $modal->filter('h1'));
        static::assertSame(['Requests'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['Totals', 'Routes', 'Nothing yet', 'Messages'], $modal->filter('h3')->each(static fn(Crawler $title): string => $title->text()));
    }

    public function testACauseTakesTheWholeModalAndAReadInProgressOffersTheRest(): void
    {
        $cause = $this->modal([Block::unavailable(Block::TABLE, BlockState::StorageError)]);

        static::assertCount(0, $cause->filter('.jm-modal__aside, .jm-modal__body--split, [data-jm-rest]'));
        static::assertCount(1, $cause->filter('.jm-modal__main .jm-state'));
        static::assertNull($cause->filter('.jm-modal__frame')->attr('data-jm-reading'));

        $reading = $this->modal([Block::section(new Section('messages', 'Messages', [Block::table(self::table('messages'))], tallies: [Block::tally(new Tally('Queues', status: 'Counting…'))->withReading()]))], sort: '', path: 'background');

        static::assertSame('', $reading->filter('.jm-modal__frame')->attr('data-jm-reading'));
        static::assertSame('/host/page/background?menu=3&period=6h&rest=1', $reading->filter('.jm-modal__body > p.jm-rest > a[data-jm-rest]')->attr('href'));
    }

    public function testWhatAScreenBringsIsEscaped(): void
    {
        $hostile = '"><script>';
        $tiles = [new Tile($hostile, $hostile, $hostile, new Tag($hostile, 'bad'), sort: $hostile, check: new CheckLine($hostile, 'bad', $hostile, $hostile))];
        $tally = Block::tally(new Tally($hostile, [new TallyFigure($hostile, $hostile, $hostile)], tag: $hostile, tone: 'warn', definition: $hostile));
        $html = $this->render([
            Block::tiles($tiles),
            Block::table(self::table('routes')),
            Block::section(new Section('messages', $hostile, [Block::tiles($tiles), Block::table(self::table('messages'))], 'handled', 'desc', ['handled' => 'desc'], [$tally])),
        ], 'count', 'requests', new FakeHostUrls($hostile));

        static::assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
        static::assertStringNotContainsString($hostile, $html);
    }

    /** @param list<Block> $blocks */
    private function modal(array $blocks, string $sort = 'count', string $path = 'requests'): Crawler
    {
        return new Crawler($this->render($blocks, $sort, $path, new FakeHostUrls()));
    }

    /** @param list<Block> $blocks */
    private function render(array $blocks, string $sort, string $path, FakeHostUrls $urls): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__ . '/../../templates', 'Jmonitor');
        $twig = new Environment($loader, ['autoescape' => false, 'strict_variables' => true]);
        $twig->addExtension(new JmonitorExtension());
        $page = new Page(new StubScreen('requests'), $blocks, Period::SixHours, $sort, $sort === '' ? '' : 'desc', $sort === '' ? [] : [$sort => 'desc', 'name' => 'asc']);

        return $twig->render('@Jmonitor/dashboard/_modal.html.twig', [
            'page' => $page,
            'modal' => Modal::of($page),
            'urls' => $urls,
            'path' => $path,
            'host_header' => false,
            'screens' => ['requests', 'background'],
            'modals' => ['requests', 'background'],
            'in_modal' => true,
        ]);
    }

    private static function raising(string $id, string $tone, string $severity, string $headline, ?string $sort = null, ?string $table = null): Tile
    {
        return new Tile($headline, '2', tag: new Tag($severity, $tone), sort: $sort, table: $table, check: new CheckLine($id, $tone, $severity, $headline));
    }

    private static function table(string $id): Table
    {
        return new Table($id, ucfirst($id), [new Column('name', 'Name', false, 'name'), new Column('count', 'Count', sort: 'count')], [new Row('k1', ['name' => new Cell('a'), 'count' => new Cell('1')])]);
    }
}
