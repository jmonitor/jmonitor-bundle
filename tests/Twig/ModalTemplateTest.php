<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Twig;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Modal;
use Jmonitor\JmonitorBundle\Dashboard\Page;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\Confirmation;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNav;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Pulse;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\TallyFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Dashboard\View\TrackScale;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FakeHostUrls;
use Jmonitor\JmonitorBundle\Tests\Dashboard\StubBlockScreen;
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
            new Tile('Requests', '1,204', 'Requests answered.', series: new Series([1, 4, 2], 0, 60)),
            new Tile('Average', '12 ms', series: new Series([3, 3, 3], 0, 60)),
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

    public function testAScreenOfSectionsHasNothingAsideItsChecksLeadItsMainColumnAndASectionTellsItsTalliesUnderItsTitle(): void
    {
        $failed = self::raising('messages.failed', 'bad', 'Critical', '4 failed messages', 'messages.failed');
        $counted = Block::tally(new Tally('Queues', [new TallyFigure('async', '12'), new TallyFigure('failed', hint: 'Not counted.')], tag: 'now', tone: 'warn', definition: 'Messages waiting.'));
        $reading = Block::tally(new Tally('Queues', status: 'Counting…'))->withReading();
        $told = Block::tally(new Tally('Queues', tag: 'Not counted', tone: 'unknown', definition: 'The command timed out.'));
        $section = static fn(Block ...$tallies): Block => Block::section(new Section('messages', 'Messages', [Block::checks([new Tile('Sent', '20'), $failed]), Block::table(self::table('messages'))], 'handled', 'desc', ['handled' => 'desc'], array_values($tallies)));
        $cards = Block::detailRow(new DetailRow([new DetailCard('flow', 'Flow')]));
        $modal = $this->modal([$cards, $section($counted, $reading, $told), Block::section(new Section('commands', 'Commands', [Block::checks([new Tile('Runs', '0')])]))], sort: '', path: 'background');

        static::assertCount(0, $modal->filter('.jm-modal__aside, .jm-modal__body--split, .jm-mtotals'));
        static::assertSame(['Flow', 'Checks'], $modal->filter('.jm-modal__main > .jm-modal__lead h3')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['/host/page/background?menu=3&period=6h&sort=messages.failed&dir=desc#jm-messages', '/host/fragment/background?menu=3&period=6h&sort=messages.failed&dir=desc'], [$modal->filter('a.jm-mchecks__headline')->attr('href'), $modal->filter('a.jm-mchecks__headline')->attr('data-jm-modal')]);

        $tallies = $modal->filter('#jm-messages > .jm-mtally');
        static::assertSame(['jm-mtally jm-mtally--warn', 'jm-mtally', 'jm-mtally jm-mtally--unknown'], $tallies->each(static fn(Crawler $tally): string => (string) $tally->attr('class')));
        static::assertSame([null, '', null], $tallies->each(static fn(Crawler $tally): ?string => $tally->attr('data-jm-reading')));
        static::assertSame(['Queues', 'now', 'jm-tag jm-tag--warn jm-mtally__tag'], [$tallies->eq(0)->filter('.jm-mtally__label')->text(), $tallies->eq(0)->filter('.jm-mtally__tag')->text(), $tallies->eq(0)->filter('.jm-mtally__tag')->attr('class')]);
        static::assertSame([['async', '12', null], ['failed', '', 'Not counted.']], $tallies->eq(0)->filter('dl > div')->each(static fn(Crawler $figure): array => [(string) $figure->attr('data-jm-figure'), (string) $figure->attr('data-jm-value'), $figure->attr('title')]));
        static::assertSame('— Not counted.', $tallies->eq(0)->filter('dd')->eq(1)->text());
        static::assertSame('Messages waiting.', $tallies->eq(0)->children('.jm-visually-hidden')->text());
        static::assertSame('Counting…', $tallies->eq(1)->filter('.jm-mtally__status')->text());
        static::assertSame('The command timed out.', $tallies->eq(2)->filter('.jm-mtally__reason')->text());

        $main = $modal->filter('.jm-modal__main');
        static::assertCount(1, $main->filter('#jm-messages'));
        static::assertSame(['Flow', 'Checks', 'Messages'], $main->filter('h3')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $main->filter('.jm-tile, #jm-commands'));
    }

    public function testTheChecksOfAScreenOfSectionsStandAloneInTheLeadWithoutACardBesideThem(): void
    {
        $failed = self::raising('commands.failed', 'bad', 'Critical', '1 failed command run', 'commands.failed');
        $modal = $this->modal([Block::section(new Section('commands', 'Commands', [Block::checks([$failed]), Block::table(self::table('commands'))]))], sort: '', path: 'background');

        static::assertCount(1, $modal->filter('.jm-modal__lead > *'));
        static::assertCount(1, $modal->filter('.jm-modal__lead > section.jm-mchecks'));
        static::assertCount(0, $modal->filter('.jm-modal__lead')->children('.jm-drow'));
    }

    public function testASectionTellsTheCountAndTheKeysOfItsTableBesideItsTitle(): void
    {
        $scale = new TrackScale([1800000000, 1800001800, 1800003600], ['bar' => 'Run, by duration', 'bad' => 'Failed run']);
        $pulse = new Pulse([0, 3, 1], [2 => 'bad'], [1 => '3 runs', 2 => '1 run · 1 failed'], 'Ran in 2 of 3 intervals');
        $table = new Table('tasks', 'Tasks', [new Column('task', 'Task', false, 'task'), new Column('track', 'Activity', false, scale: $scale)], [new Row('k1', ['task' => Cell::named('app:sync', 'every 5 minutes'), 'track' => Cell::pulse($pulse)])], titled: false, badge: new ValueBadge('4 runs', hint: 'Runs started by the schedule.'));
        $modal = $this->modal([Block::section(new Section('tasks', 'Scheduled tasks', [Block::table($table)], 'next', 'asc', ['next' => 'asc']))], sort: '', path: 'background');

        $head = $modal->filter('#jm-tasks > .jm-card__head');
        static::assertSame(['4 runs', 'Runs started by the schedule.'], [$head->filter('.jm-part__badge')->text(), $head->filter('.jm-part__badge')->attr('title')]);
        static::assertSame(['Run, by duration', 'Failed run'], $head->filter('.jm-track-keys__key')->each(static fn(Crawler $key): string => $key->text()));
        static::assertSame('every 5 minutes', $modal->filter('#jm-tasks tbody .jm-code-detail')->text());
        static::assertSame(['3 runs', '1 run · 1 failed'], $modal->filter('#jm-tasks svg.jm-pulse rect > title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $modal->filter('#jm-tasks svg.jm-pulse .jm-pulse__bar--bad'));
        static::assertSame('Ran in 2 of 3 intervals', $modal->filter('#jm-tasks svg.jm-pulse')->attr('aria-label'));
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

    public function testTheModalOfAComponentIsHeadedByItsHeadWithItsActionsBeforeTheCross(): void
    {
        $head = new ComponentHead('mysql.main', 'MySQL · <b>main</b>', 'warn', '8.4.0', ["read 2\u{00A0}min ago", "next try in 1\u{00A0}min"], false, 1_780_000_000, 'db1:3306', 'web-1');
        $html = $this->renderComponent([Block::componentHead($head), Block::detailRow(new DetailRow([self::card('version')]))], ['refresh' => 'Read again now'], 'tok<en');
        $modal = new Crawler($html);
        $frame = $modal->filter('.jm-modal__frame');
        $bar = $frame->filter('.jm-modal__head');

        static::assertSame(
            ['mysql', 'jm-component-mysql', '/host/fragment/stack/mysql?menu=3&period=6h&connection=main', 'JMonitor — Mysql'],
            [$frame->attr('data-jm-modal-content'), $frame->attr('data-jm-opener'), $frame->attr('data-jm-fragment-url'), $frame->attr('data-jm-title')],
        );
        static::assertStringContainsString('jm-modal__frame--wide', (string) $frame->attr('class'), 'a component always has the wide modal');
        static::assertSame(['mysql.main', 'warn', '1780000000', null], [$bar->attr('data-jm-component'), $bar->attr('data-jm-verdict'), $bar->attr('data-jm-read-at'), $bar->attr('data-jm-reading')]);
        static::assertSame(
            ['span.jm-visually-hidden', 'span.jm-card__dot jm-card__dot--warn', 'h2.jm-modal__title', 'span.jm-modal__notes', 'form.jm-modal__action', 'a.jm-modal__close'],
            $bar->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')),
        );
        static::assertSame(['Warning', 'MySQL · <b>main</b>'], [$bar->filter('.jm-visually-hidden')->text(), $bar->filter('h2#jm-modal-title')->text()]);
        static::assertSame(['8.4.0', 'db1:3306', "read 2\u{00A0}min ago", "next try in 1\u{00A0}min"], $bar->filter('.jm-modal__note')->each(static fn(Crawler $note): string => $note->text()));
        static::assertCount(0, $bar->filter('.jm-modal__period, h2 b'));

        $form = $bar->filter('form.jm-modal__action');

        static::assertSame(['post', '/host/action/stack/mysql?menu=3'], [$form->attr('method'), $form->attr('action')]);
        static::assertSame(
            ['action' => 'refresh', 'period' => '6h', 'connection' => 'main', 'token' => 'tok<en'],
            array_column($form->filter('input[type="hidden"]')->each(static fn(Crawler $input): array => [$input->attr('name'), $input->attr('value')]), 1, 0),
        );
        static::assertSame(['Read again now', 'jm-modal-action-refresh'], [$form->filter('button[type="submit"].jm-button')->text(), $form->filter('button')->attr('id')]);
        static::assertStringNotContainsString('tok<en', $html);
        static::assertSame('/host/page/?menu=3&period=6h', $bar->filter('a#jm-modal-close')->attr('href'), 'closing keeps the period of the page, not the connection');

        $node = $frame->filter('.jm-modal__body > p.jm-node');

        static::assertSame(['web-1', '', ''], [$node->attr('data-jm-node'), $node->attr('data-jm-node-changed'), $node->attr('hidden')], 'only shown when another web server answers a refresh');
        static::assertCount(0, $this->component([Block::componentHead($head)])->filter('form'), 'without an action, no form');
    }

    public function testAsAPageTheFrameOfAComponentHasItsTitleOfThePageAndNeitherCrossNorWhatTheDialogReads(): void
    {
        $head = new ComponentHead('mysql.main', 'MySQL · main', 'warn', '8.4.0', [], false, 1_780_000_000, 'db1:3306', 'web-1');
        $blocks = [Block::componentHead($head), Block::detailRow(new DetailRow([self::card('version')]))];
        $frame = (new Crawler($this->renderComponent($blocks, ['refresh' => 'Read again now'], 'token', asPage: true)))->filter('.jm-modal__frame');
        $bar = $frame->filter('.jm-modal__head');

        static::assertStringContainsString('jm-tabpage', (string) $frame->attr('class'));
        static::assertSame([null, null, null, null], [$frame->attr('data-jm-modal-content'), $frame->attr('data-jm-opener'), $frame->attr('data-jm-fragment-url'), $frame->attr('data-jm-title')]);
        static::assertSame(
            ['span.jm-visually-hidden', 'span.jm-card__dot jm-card__dot--warn', 'h1.jm-modal__title', 'span.jm-modal__notes', 'form.jm-modal__action'],
            $bar->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')),
        );
        static::assertSame(['mysql.main', 'MySQL · main'], [$bar->attr('data-jm-component'), $bar->filter('h1#jm-tab-title')->text()]);
        static::assertSame(['/host/action/dashboards/mysql?menu=3', 'jm-tab-action-refresh'], [$bar->filter('form')->attr('action'), $bar->filter('form button')->attr('id')]);
        static::assertCount(0, $frame->filter('[data-jm-modal-body], [data-jm-modal-close], [id^="jm-modal-action"], #jm-modal-title'));
        static::assertCount(1, $frame->filter('.jm-modal__body'));

        $hosted = new Crawler($this->renderComponent($blocks, asPage: true, hostHeader: true));

        static::assertSame('MySQL · main', $hosted->filter('h2#jm-tab-title')->text(), 'the host page has its own title');
        static::assertCount(0, $hosted->filter('h1'));
    }

    public function testAScreenThatHasATabIsPinnedByAButtonThatTellsWhatItWillDo(): void
    {
        $blocks = [Block::componentHead(new ComponentHead('mysql.main', 'MySQL', 'ok'))];
        $words = static fn(Crawler $button): array => $button->filter('span')->each(static fn(Crawler $word): string => $word->text() . ($word->attr('hidden') === null ? '' : ' (hidden)'));

        $modal = (new Crawler($this->renderComponent($blocks, ['refresh' => 'Read again now'], pin: false)))->filter('.jm-modal__head');

        static::assertSame(['form', 'button', 'a'], $modal->children()->slice(3)->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame(['button', 'mysql', 'jm-button jm-modal__action'], [$modal->filter('#jm-modal-action-pin')->attr('type'), $modal->filter('#jm-modal-action-pin')->attr('data-jm-pin'), $modal->filter('#jm-modal-action-pin')->attr('class')]);
        static::assertSame(['Unpin (hidden)', 'Pin as tab'], $words($modal->filter('#jm-modal-action-pin')));

        $tab = (new Crawler($this->renderComponent($blocks, asPage: true, pin: true)))->filter('.jm-modal__head');

        static::assertSame(['Unpin', 'Pin as tab (hidden)'], $words($tab->filter('button#jm-tab-action-pin[data-jm-pin="mysql"]')));
        static::assertCount(0, (new Crawler($this->renderComponent($blocks)))->filter('[data-jm-pin]'));
    }

    public function testAnActionThatAsksFirstOpensItsConfirmationWhichHoldsTheForm(): void
    {
        $html = $this->renderComponent([], ['delete' => 'Delete all data'], 'tok<en', ['delete' => new Confirmation('Delete <b>all</b>?', 'Lost <i>for good</i>.', 'Delete')]);
        $bar = (new Crawler($html))->filter('.jm-modal__head');
        $toggle = $bar->filter('button#jm-modal-action-delete');
        $confirm = $bar->filter('#jm-modal-confirm-delete');

        static::assertSame(['button', 'jm-modal-confirm-delete', 'Delete all data'], [$toggle->attr('type'), $toggle->attr('popovertarget'), $toggle->text()]);
        static::assertSame(['', 'alertdialog', ''], [$confirm->attr('popover'), $confirm->attr('role'), $confirm->attr('data-jm-confirm')]);
        static::assertSame(['Delete <b>all</b>?', 'Lost <i>for good</i>.'], [$confirm->filter('h3')->text(), $confirm->filter('.jm-confirm__text')->text()]);
        static::assertSame(['Cancel', 'hide'], [$confirm->filter('button[popovertargetaction]')->text(), $confirm->filter('button[popovertargetaction]')->attr('popovertargetaction')]);
        static::assertSame(['delete', 'Delete'], [$confirm->filter('form input[name="action"]')->attr('value'), $confirm->filter('form button[type="submit"]')->text()]);
        static::assertCount(1, $bar->filter('form'), 'the only form is the one of the confirmation');
        static::assertStringNotContainsString('<b>', $html);
    }

    public function testAComponentNeverReadSaysReadingInTheHeadOfItsModal(): void
    {
        $modal = $this->component([Block::componentHead(new ComponentHead('symfony', 'Symfony', 'unknown', reading: true))->withReading()]);
        $bar = $modal->filter('.jm-modal__head');

        static::assertSame(['unknown', '', null], [$bar->attr('data-jm-verdict'), $bar->attr('data-jm-reading'), $bar->attr('data-jm-read-at')]);
        static::assertSame(['Unknown', 'Reading…'], [$bar->filter('.jm-visually-hidden')->text(), $bar->filter('.jm-modal__note')->text()]);
        static::assertNotNull($modal->filter('.jm-modal__frame')->attr('data-jm-reading'));
        static::assertCount(1, $modal->filter('p.jm-rest a[data-jm-rest]'));
        static::assertCount(0, $modal->filter('.jm-modal__aside, .jm-modal__main, .jm-node, .jm-modal__text'), 'nothing else, not even the sentence of its screen');
    }

    public function testTheInstancesOfAComponentAreARowOfLinksThatStayInItsModal(): void
    {
        $nav = new InstanceNav([new InstanceNavRow('Connections', [
            new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], true, 'db1:3306'),
            new InstanceNavItem('a/b é', 'stack/mysql', ['connection' => 'a/b é']),
        ])]);
        $modal = $this->component([Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'ok')), Block::instances($nav), Block::detailRow(new DetailRow([self::card('version')]))]);
        $row = $modal->filter('.jm-modal__body > .jm-modal__nav');

        static::assertSame(['jm-modal__nav', 'jm-modal__main'], $modal->filter('.jm-modal__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), 'under the head, above the rest');
        static::assertSame(
            [
                ['jm-instance-connections-main', '/host/page/stack/mysql?menu=3&period=6h&connection=main', '/host/fragment/stack/mysql?menu=3&period=6h&connection=main', 'true'],
                ['jm-instance-connections-a%2Fb%20%C3%A9', '/host/page/stack/mysql?menu=3&period=6h&connection=a%2Fb%20%C3%A9', '/host/fragment/stack/mysql?menu=3&period=6h&connection=a%2Fb%20%C3%A9', null],
            ],
            $row->filter('a.jm-instances__item')->each(static fn(Crawler $link): array => [$link->attr('id'), $link->attr('href'), $link->attr('data-jm-modal'), $link->attr('aria-current')]),
        );
    }

    public function testTheChecksAndTheCardsAsideOfAComponentStandBesideItsOtherCards(): void
    {
        $checks = [
            new ComponentCheck('mysql.connections', 'Warning', 'warn', '91 % of the connections are used', 'Raise max_connections.'),
            new ComponentCheck('mysql.slow_log', 'Info', 'info', 'The slow query log is off', 'Turn it on.'),
        ];
        $row = new DetailRow([self::card('version'), self::card('flex', true), self::card('settings')]);
        $modal = $this->component([
            Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'warn')),
            Block::componentChecks($checks),
            Block::detailRow($row),
            Block::detailRow(new DetailRow([self::card('load', true)])),
            Block::table(self::table('sessions')),
        ]);
        $body = $modal->filter('.jm-modal__body');

        static::assertSame('jm-modal__body jm-modal__body--split', $body->attr('class'));
        static::assertSame(['jm-modal__aside', 'jm-modal__main'], $body->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['mysql.connections', 'mysql.slow_log'], $body->filter('.jm-modal__aside [data-jm-check]')->each(static fn(Crawler $check): ?string => $check->attr('data-jm-check')), 'every check, the Info ones included');
        static::assertSame(['Raise max_connections.', 'Turn it on.'], $body->filter('.jm-modal__aside .jm-ccheck__text')->each(static fn(Crawler $text): string => $text->text()));
        static::assertSame(['Checks', 'Flex', 'Load'], $body->filter('.jm-modal__aside h3')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['Version', 'Settings', 'Sessions'], $body->filter('.jm-modal__main h3')->each(static fn(Crawler $title): string => $title->text()), 'a row left without a card is not rendered');
        static::assertCount(1, $body->filter('.jm-modal__main .jm-drow'));
        static::assertCount(0, $modal->filter('h1, h2:not(#jm-modal-title)'));
        static::assertCount(0, $modal->filter('.jm-mchecks'), 'no card of the checks of the application');
    }

    public function testAComponentWithoutACheckKeepsItsCardOfTheChecksBesideItsOtherCards(): void
    {
        $blocks = static fn(Block $checks): array => [
            Block::componentHead(new ComponentHead('apache', 'Apache', 'ok')),
            $checks,
            Block::detailRow(new DetailRow([self::card('version'), self::card('workers')])),
        ];
        $body = $this->component($blocks(Block::componentChecks([])))->filter('.jm-modal__body');

        static::assertSame('jm-modal__body jm-modal__body--split', $body->attr('class'));
        static::assertSame(['Checks'], $body->filter('.jm-modal__aside h3')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame('No problem detected', $body->filter('.jm-modal__aside .jm-cchecks .jm-ccheck__title')->text());
        static::assertSame('JMonitor only judges what it reads, and it can be wrong.', $body->filter('.jm-modal__aside .jm-cchecks .jm-ccheck__text')->text());
        static::assertCount(0, $body->filter('[data-jm-check]'));
        static::assertSame(['Version', 'Workers'], $body->filter('.jm-modal__main h3')->each(static fn(Crawler $title): string => $title->text()));

        $waiting = $this->component($blocks(Block::componentChecks([])->withReading()))->filter('.jm-modal__aside .jm-cchecks');

        static::assertSame('Checks Some values are still being read.', $waiting->text(), 'no problem is not said before every value is read');
    }

    private static function card(string $key, bool $aside = false): DetailCard
    {
        return new DetailCard($key, ucfirst($key), [new DetailZone([new BigValue(ucfirst($key), '1')])], aside: $aside);
    }

    /**
     * @param list<Block>           $blocks
     * @param array<string, string> $actions
     */
    private function component(array $blocks, array $actions = [], ?string $token = null): Crawler
    {
        return new Crawler($this->renderComponent($blocks, $actions, $token));
    }

    /**
     * @param list<Block>           $blocks
     * @param array<string, string>       $actions
     * @param array<string, Confirmation> $confirmations
     */
    private function renderComponent(array $blocks, array $actions = [], ?string $token = null, array $confirmations = [], bool $asPage = false, bool $hostHeader = false, ?bool $pin = null): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__ . '/../../templates', 'Jmonitor');
        $twig = new Environment($loader, ['autoescape' => false, 'strict_variables' => true]);
        $twig->addExtension(new JmonitorExtension());
        $page = new Page(new StubBlockScreen('mysql'), $blocks, null, '', '', [], ['period' => '6h', 'connection' => 'main']);

        return $twig->render('@Jmonitor/dashboard/_modal.html.twig', [
            'page' => $page,
            'modal' => Modal::of($page),
            'urls' => new FakeHostUrls(),
            'path' => $asPage ? 'dashboards/mysql' : 'stack/mysql',
            'host_header' => $hostHeader,
            'screens' => ['stack'],
            'modals' => [],
            'in_modal' => true,
            'as_page' => $asPage,
            'pin' => $pin,
            'actions' => $actions,
            'token' => $token,
            'confirmations' => $confirmations,
        ]);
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
            'as_page' => false,
            'pin' => null,
            'actions' => [],
            'token' => null,
            'confirmations' => [],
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
