<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Twig;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Dashboard\NavBadge;
use Jmonitor\JmonitorBundle\Dashboard\Page;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Section\CommandsSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\MessagesSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\Section\TasksSection;
use Jmonitor\JmonitorBundle\Dashboard\Space;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentComponent;
use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\Alerts;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\BoxAge;
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckList;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCard;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTile;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTiles;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Guide;
use Jmonitor\JmonitorBundle\Dashboard\View\GuideItem;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNav;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Lead;
use Jmonitor\JmonitorBundle\Dashboard\View\Map;
use Jmonitor\JmonitorBundle\Dashboard\View\MapBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Place;
use Jmonitor\JmonitorBundle\Dashboard\View\Places;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\Status;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNav;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\TallyFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Dashboard\View\Vital;
use Jmonitor\JmonitorBundle\Embed\PageContent;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FakeHostUrls;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedSchedules;
use Jmonitor\JmonitorBundle\Tests\Dashboard\StubBlockScreen;
use Jmonitor\JmonitorBundle\Tests\Dashboard\StubScreen;
use Jmonitor\JmonitorBundle\Tests\Dashboard\StubSection;
use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class TemplatesTest extends TestCase
{
    private const HOSTILE_SQL = '<script>alert(1)</script>';
    private const HOSTILE = '<b>&"x';

    private const APPLICATION_CHECKS = <<<'HTML'
            <section class="jm-panel jm-checks jm-checks--bad" aria-label="Worth a look">
                <div class="jm-panel__header">
                    <h2 class="jm-panel__title">Worth a look</h2>
                </div>
                <ul class="jm-checks__list">
                                    <li class="jm-check jm-check--guided" data-jm-check="queries.slow" data-jm-severity="warn">
                            <div class="jm-check__mark"><span class="jm-mark jm-mark--warn">Warning</span></div>
                            <div class="jm-check__body">
                                <p class="jm-check__sentence"><strong>Slow queries</strong> · One query ran slower than 100 ms</p>
                                                            <pre class="jm-check__code"><code>SELECT * FROM orders WHERE id = ?</code></pre>
                                                        <div class="jm-check__advice">
                                                                    <p class="jm-check__why"><strong>Why it matters</strong> A slow query holds &lt;its&gt; request.</p>
                                                                <p class="jm-check__todo"><strong>What to do</strong> Add an index.</p>
                                </div>
                            </div>
                            <p class="jm-check__where"><a href="/host/page/stack?menu=3&amp;period=1h">Queries</a> <span class="jm-check__age">3 min ago</span></p>
                        </li>
                                    <li class="jm-check jm-check--guided" data-jm-check="requests.server_errors" data-jm-severity="bad">
                            <div class="jm-check__mark"><span class="jm-mark jm-mark--bad">Critical</span></div>
                            <div class="jm-check__body">
                                <p class="jm-check__sentence">3 requests ended in a server error</p>
                                                        <div class="jm-check__advice">
                                                                <p class="jm-check__todo"><strong>What to do</strong> Open Exceptions.</p>
                                </div>
                            </div>
                        </li>
                            </ul>
            </section>
        HTML;

    private const LEGACY_EMPTY_CHECKS = <<<'HTML'
            <section class="jm-checks jm-checks--empty" aria-label="To check">
                <h2 class="jm-checks__empty-title">Nothing to check on PHP</h2>
                            <p class="jm-checks__empty-text">No check was raised.</p>
                    </section>
        HTML;

    public function testEveryTemplateEscapesWithoutRelyingOnTheHost(): void
    {
        $table = $this->table([
            new Row('k1', [
                'name' => new Cell('<b>', kind: 'route', data: ['method' => '<b>']),
                'query' => new Cell(self::HOSTILE_SQL, kind: 'sql'),
                'count' => new Cell('<b>'),
            ], ['data-jm-route' => '"><i>']),
            new Row('"><i>', [
                'query' => new Cell(str_repeat(self::HOSTILE_SQL, 10), kind: 'sql'),
            ], ['data-jm-route' => '"><i>']),
        ]);
        $view = new ScreenView([new Card('<b>', '<b>', self::HOSTILE_SQL, series: [1, 2])], [$table]);

        $outputs = [
            $this->render('block/table.html.twig', ['page' => $this->page($view), 'block' => Block::table($table)]),
            $this->render('page.html.twig', ['page' => $this->page($view), 'spaces' => [['id' => '<b>', 'label' => '<b>', 'path' => '<b>', 'current' => true]], 'periods' => Period::cases()]),
            $this->render('page.html.twig', ['page' => $this->page($view), 'spaces' => [['id' => '<b>', 'label' => '<b>', 'path' => '<b>', 'current' => true]], 'periods' => Period::cases(), 'standalone' => true]),
        ];

        foreach ($outputs as $html) {
            static::assertStringContainsString('&lt;script&gt;', $html);
            static::assertStringContainsString('&lt;b&gt;', $html);
            static::assertStringNotContainsString('<script>', $html);
            static::assertStringNotContainsString('<b>', $html);
            static::assertStringNotContainsString('"><i>', $html);
        }
    }

    public function testTheStandaloneLayoutEscapesTheTitleAndTheAssetsAndKeepsTheContent(): void
    {
        $html = $this->render('layout.html.twig', ['content' => new PageContent(
            '<div class="jm-header"></div>',
            'JMonitor — <b>',
            ['/bundles/jmonitor/jmonitor.css?v="><i>'],
            ['/bundles/jmonitor/jmonitor.js?v=0123abcd'],
            [],
        )]);

        static::assertStringContainsString('<title>JMonitor — &lt;b&gt;</title>', $html);
        static::assertStringContainsString('<link rel="stylesheet" href="/bundles/jmonitor/jmonitor.css?v=&quot;&gt;&lt;i&gt;">', $html);
        static::assertStringContainsString('<script src="/bundles/jmonitor/jmonitor.js?v=0123abcd" defer></script>', $html);
        static::assertStringContainsString('<body class="jm">', $html);
        static::assertStringContainsString('<a class="jm-skip" href="#jm-main">', $html);
        static::assertStringContainsString('<div class="jm-header"></div>', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('"><i>', $html);
    }

    public function testTheCommandsAndMessagesSectionsEscapeTheirKeys(): void
    {
        $hostile = new ReportRow('"><i>', self::HOSTILE_SQL, self::HOSTILE_SQL, [
            Metric::COMMAND_DURATION => new MetricValue(1, 10.0, 10.0),
            Metric::MESSAGE_DURATION => new MetricValue(1, 10.0, 10.0),
            Metric::MESSAGE_SENT => new MetricValue(1, 0.0, 0.0),
        ]);
        $reader = new FixedReader(new Report([$hostile], keyCount: 1));

        foreach ([new CommandsSection(true, new ApplicationChecks([])), new MessagesSection(true, true, null, new ApplicationChecks([]))] as $section) {
            $view = $section->build($reader, Period::OneHour, 1800000000, (string) array_key_first($section->sorts()), 'desc', new RaisedChecks([], [], Period::OneHour));
            $page = $this->sectionPage($section, $view, (string) array_key_first($section->sorts()), 'desc');

            foreach ([
                $this->render('_screen.html.twig', ['page' => $page, 'path' => 'background', 'badges' => []]),
                $this->render('page.html.twig', ['page' => $page, 'spaces' => [], 'periods' => Period::cases()]),
            ] as $html) {
                static::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html, $section->id());
                static::assertStringNotContainsString(self::HOSTILE_SQL, $html, $section->id());
                static::assertStringNotContainsString('"><i>', $html, $section->id());
            }
        }
    }

    public function testTheTasksSectionEscapesTaskLabels(): void
    {
        $label = 'app:work --note="<script>alert(1)</script>"';
        $declared = new DeclaredTasks(FixedSchedules::locator([
            'default' => static fn(): Schedule => (new Schedule())->add(RecurringMessage::every('1 hour', new RunCommandMessage($label), '@1799999000')),
        ]));
        $stored = new ReportRow('"><i>', (new TaskKey('"><i>', 'gone', $label, '"><i>'))->toString(), null, [
            Metric::TASK_DURATION => new MetricValue(1, 10.0, 10.0),
            Metric::TASK_LAST_RUN => new MetricValue(1, 0.0, 1799999990.0),
        ]);
        $section = new TasksSection(true, $declared, new ApplicationChecks([]));
        $view = $section->build(new FixedReader(new Report([$stored], keyCount: 1)), Period::OneHour, 1800000000, 'next', 'asc', new RaisedChecks([], [], Period::OneHour));
        $page = $this->sectionPage($section, $view, 'next', 'asc');

        static::assertCount(2, $view->tables[0]->rows);
        foreach ([
            $this->render('_screen.html.twig', ['page' => $page, 'path' => 'background', 'badges' => []]),
            $this->render('page.html.twig', ['page' => $page, 'spaces' => [], 'periods' => Period::cases()]),
        ] as $html) {
            static::assertStringContainsString('app:work --note=&quot;&lt;script&gt;alert(1)&lt;/script&gt;&quot;', $html);
            static::assertStringNotContainsString(self::HOSTILE_SQL, $html);
            static::assertStringNotContainsString('"><i>', $html);
        }
    }

    public function testALongQueryIsFoldedAndAShortOneIsNot(): void
    {
        $long = 'SELECT ' . implode(', ', array_map(static fn(int $i): string => 'column_' . $i, range(1, 30))) . ' FROM t WHERE id = ?';
        $table = $this->table([
            new Row('hash-long', ['query' => new Cell($long, kind: 'sql')]),
            new Row('hash-short', ['query' => new Cell('SELECT 1', kind: 'sql')]),
        ]);

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]);

        static::assertGreaterThan(120, \strlen($long));
        static::assertStringContainsString(
            '<details class="jm-sql" data-jm-key="hash-long"><summary><code>' . substr($long, 0, 120) . '</code></summary><pre><code>' . $long . '</code></pre></details>',
            $html,
        );
        static::assertStringContainsString('<code class="jm-sql">SELECT 1</code>', $html);
        static::assertSame(1, substr_count($html, '<details'));
    }

    public function testOnlySortableColumnsLinkAndHiddenRowsAreCounted(): void
    {
        $table = new Table('stubs', 'Stubs', [new Column('name', 'Name', false, 'name'), new Column('query', 'Query', false)], [
            new Row('k1', ['name' => new Cell('a')]),
            new Row('k2', ['name' => new Cell('b')]),
        ], 7, 'stub');

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]);

        static::assertSame(1, substr_count($html, 'class="jm-sort"'));
        static::assertStringContainsString('9 stubs', $html);
        static::assertStringContainsString('7 more stubs not shown', $html);
    }

    public function testCountsUseThePluralOfTheNoun(): void
    {
        $one = new Table('stubs', 'Stubs', [new Column('name', 'Name', false)], [new Row('k1', ['name' => new Cell('a')])], 1, 'query', 'queries');
        $many = new Table('stubs', 'Stubs', [new Column('name', 'Name', false)], [new Row('k1', ['name' => new Cell('a')])], 2, 'query', 'queries');

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$one])), 'block' => Block::table($one)]);
        static::assertStringContainsString('2 queries', $html);
        static::assertStringContainsString('1 more query not shown', $html);

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$many])), 'block' => Block::table($many)]);
        static::assertStringContainsString('3 queries', $html);
        static::assertStringContainsString('2 more queries not shown', $html);
    }

    public function testTheHeadingNamesThePeriod(): void
    {
        $page = new Page(new StubScreen(), [], Period::SevenDays, 'name', 'asc', (new StubScreen())->sorts());

        $html = $this->render('page.html.twig', ['page' => $page, 'spaces' => [], 'periods' => Period::cases()]);

        static::assertStringContainsString('Stub heading, last 7 days.', $html);
    }

    public function testABlockThatIsNotReadyShowsItsPanelNextToTheOthers(): void
    {
        $page = new Page(new StubBlockScreen(), [
            Block::cards([new Card('Hits', '12')]),
            Block::unavailable(Block::TABLE, BlockState::Empty, '<b>', '<b>'),
        ], null, '', '', []);

        $html = $this->render('_screen.html.twig', ['page' => $page]);

        static::assertStringContainsString('<div class="jm-screen" data-jm-state="mixed">', $html);
        static::assertStringContainsString('<p class="jm-card__value">12</p>', $html);
        static::assertStringContainsString('<h2 class="jm-state__title">&lt;b&gt;</h2>', $html);
        static::assertStringContainsString('<p class="jm-state__text">&lt;b&gt;</p>', $html);
        static::assertStringNotContainsString('<b>', $html);
    }

    public function testAScrollableTableRegionHasAStableId(): void
    {
        $table = $this->table([new Row('k1', ['name' => new Cell('a')])]);
        $hostile = new Table('"><i>', 'Stubs', [new Column('name', 'Name', false)], [new Row('k1', ['name' => new Cell('a')])]);

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]);
        $escaped = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$hostile])), 'block' => Block::table($hostile)]);

        static::assertStringContainsString('<section class="jm-panel" id="jm-stubs-wrap" ', $html);
        static::assertStringContainsString('<div class="jm-table-wrap" id="jm-stubs-scroll" role="region"', $html);
        static::assertStringContainsString('id="jm-&quot;&gt;&lt;i&gt;-wrap"', $escaped);
        static::assertStringContainsString('id="jm-&quot;&gt;&lt;i&gt;-scroll"', $escaped);
        static::assertStringNotContainsString('"><i>', $escaped);
    }

    public function testTheErrorStateHasItsOwnText(): void
    {
        $page = new Page(new StubBlockScreen(), [Block::unavailable(Block::TABLE, BlockState::Error)], null, '', '', []);

        $html = $this->render('_screen.html.twig', ['page' => $page]);

        static::assertStringContainsString('<div class="jm-screen" data-jm-state="error">', $html);
        static::assertStringContainsString('<div class="jm-state jm-state--bad">', $html);
        static::assertStringContainsString('<h2 class="jm-state__title">Section unavailable</h2>', $html);
        static::assertStringContainsString('<p class="jm-state__text">JMonitor could not display this section. Check the application logs.</p>', $html);
    }

    public function testTheReadingStateHasItsOwnText(): void
    {
        $page = new Page(new StubBlockScreen(), [Block::unavailable(Block::TABLE, BlockState::Reading)], null, '', '', []);

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'probe', 'badges' => []]);

        static::assertStringContainsString('<div class="jm-screen" data-jm-state="reading" data-jm-reading>', $html);
        static::assertStringContainsString('<div class="jm-state jm-state--info" data-jm-reading>', $html);
        static::assertStringContainsString('<h2 class="jm-state__title">Reading…</h2>', $html);
        static::assertStringContainsString('<p class="jm-state__text">JMonitor is reading this section.</p>', $html);
        static::assertStringContainsString('<p class="jm-rest"><a data-jm-rest href="/host/page/probe?menu=3&amp;rest=1">Load the rest</a></p>', $html);
    }

    public function testAReadingStateCanNameWhatItReads(): void
    {
        $page = new Page(new StubBlockScreen(), [Block::unavailable(Block::FIGURE_BOXES, BlockState::Reading, '<b>Counting', '<b>Text')], null, '', '', []);

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'probe', 'badges' => []]);

        static::assertStringContainsString('<div class="jm-state jm-state--info" data-jm-reading>', $html);
        static::assertStringContainsString('<h2 class="jm-state__title">&lt;b&gt;Counting</h2>', $html);
        static::assertStringContainsString('<p class="jm-state__text">&lt;b&gt;Text</p>', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('Reading…', $html);
    }

    public function testTheLinkToTheRestKeepsThePeriodAndTheSort(): void
    {
        $screen = new StubScreen('messages');
        $page = new Page($screen, [Block::unavailable(Block::FIGURE_BOXES, BlockState::Reading)], Period::SixHours, 'count', 'asc', $screen->sorts());

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'messages', 'badges' => []]);

        static::assertStringContainsString('<p class="jm-rest"><a data-jm-rest href="/host/page/messages?menu=3&amp;period=6h&amp;sort=count&amp;dir=asc&amp;rest=1">Load the rest</a></p>', $html);
    }

    public function testTheLinkToTheRestOfAScreenWithoutPeriodOnlyAsksForTheRest(): void
    {
        $page = new Page(new StubBlockScreen('stack'), [Block::unavailable(Block::FIGURE_BOXES, BlockState::Reading)], null, '', '', []);

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'stack', 'badges' => []]);

        static::assertStringContainsString('<p class="jm-rest"><a data-jm-rest href="/host/page/stack?menu=3&amp;rest=1">Load the rest</a></p>', $html);
    }

    public function testABadgeIsEscaped(): void
    {
        $page = new Page(new StubBlockScreen(), [], null, '', '', []);
        $badges = ['stack' => NavBadge::of(0, 2, '"><script>')];
        $context = ['page' => $page, 'path' => 'probe', 'badges' => $badges, 'spaces' => [['id' => 'stack', 'label' => 'Stack', 'path' => 'stack', 'current' => false]], 'periods' => Period::cases()];

        foreach (['page.html.twig', '_screen.html.twig'] as $template) {
            $html = $this->render($template, $context);

            static::assertStringContainsString('<span class="jm-nav__badges"><span class="jm-nav__badge jm-nav__badge--warn" title="2 warnings &quot;&gt;&lt;script&gt;">2<span class="jm-visually-hidden"> warnings &quot;&gt;&lt;script&gt;</span></span></span>', $html, $template);
            static::assertStringNotContainsString('<script>', $html, $template);
        }
    }

    public function testABadgeShowsOnePillPerCountTheCriticalFirstEachWithItsWordAndMoment(): void
    {
        $page = new Page(new StubBlockScreen(), [], null, '', '', []);
        $context = [
            'page' => $page,
            'path' => 'probe',
            'badges' => ['application' => NavBadge::of(2, 5, 'in the last 6 hours'), 'stack' => NavBadge::of(0, 1, 'at the last read of the stack, 12 s ago')],
            'spaces' => [['id' => 'application', 'label' => 'Application', 'path' => 'probe', 'current' => true], ['id' => 'stack', 'label' => 'Stack', 'path' => 'stack', 'current' => false]],
            'periods' => Period::cases(),
        ];
        $application = '<span class="jm-nav__badges">'
            . '<span class="jm-nav__badge jm-nav__badge--bad" title="2 critical in the last 6 hours">2<span class="jm-visually-hidden"> critical in the last 6 hours</span></span>'
            . ' <span class="jm-nav__badge jm-nav__badge--warn" title="5 warnings in the last 6 hours">5<span class="jm-visually-hidden"> warnings in the last 6 hours</span></span>'
            . '</span>';
        $stack = '<span class="jm-nav__badges"><span class="jm-nav__badge jm-nav__badge--warn" title="1 warning at the last read of the stack, 12 s ago">1<span class="jm-visually-hidden"> warning at the last read of the stack, 12 s ago</span></span></span>';

        foreach (['page.html.twig' => '<span data-jm-slot="nav-%s">%s</span>', '_screen.html.twig' => '<template data-jm-slot-content="nav-%s">%s</template>'] as $template => $slot) {
            $html = $this->render($template, $context);

            static::assertStringContainsString(sprintf($slot, 'application', $application), $html, $template);
            static::assertStringContainsString(sprintf($slot, 'stack', $stack), $html, $template);

            foreach (['a string', new \ArrayObject(['pills' => [], 'tone' => 'bad', 'count' => 9, 'words' => 'x', 'mention' => 'x']), new \stdClass(), true, null] as $global) {
                static::assertSame($html, $this->render($template, $context, array_fill_keys(['badge', 'pill', 'pills'], $global)), $template);
            }
        }

        $nav = (new Crawler($this->render('page.html.twig', $context)))->filter('.jm-nav__item');

        static::assertSame(['2', '5'], $nav->eq(0)->filter('.jm-nav__badge')->each(static fn(Crawler $badge): string => (string) $badge->getNode(0)?->firstChild?->textContent));
        static::assertSame('Application 2 critical in the last 6 hours 5 warnings in the last 6 hours', $nav->eq(0)->text());
        static::assertSame('Stack 1 warning at the last read of the stack, 12 s ago', $nav->eq(1)->text());
    }

    public function testTheToolbarOfAScreenWithoutPeriodHoldsNoParagraph(): void
    {
        $page = new Page(new StubBlockScreen('stack'), [], null, '', '', []);
        $context = ['page' => $page, 'path' => 'stack', 'spaces' => [['id' => 'stack', 'label' => 'Stack', 'path' => 'stack', 'current' => true]], 'periods' => Period::cases(), 'actions' => ['refresh' => 'Refresh']];
        $toolbar = (new Crawler($this->render('page.html.twig', $context)))->filter('.jm-toolbar');

        static::assertSame('Read right now, no period', $toolbar->filter('.jm-toolbar__note')->text());
        static::assertCount(1, $toolbar->filter('form button'));
        static::assertCount(0, $toolbar->filter('p'));
    }

    public function testTheLiveIndicatorIsAHiddenButtonWithAStateAndAnAge(): void
    {
        $page = new Page(new StubBlockScreen(), [], Period::OneHour, '', '', []);
        $context = ['page' => $page, 'path' => 'probe', 'spaces' => [['id' => 'application', 'label' => 'Application', 'path' => 'probe', 'current' => true]], 'periods' => Period::cases()];

        foreach ([false, true] as $standalone) {
            $crawler = new Crawler($this->render('page.html.twig', $context + ['standalone' => $standalone]));
            $live = $crawler->filter('[data-jm-live-toggle]');

            static::assertCount(1, $live);
            static::assertSame('button', $live->nodeName());
            static::assertSame('button', $live->attr('type'));
            static::assertSame('jm-live', $live->attr('class'));
            static::assertNotNull($live->attr('hidden'));
            static::assertNull($live->attr('aria-pressed'));
            static::assertSame('live', $live->attr('data-jm-live-state'));
            static::assertSame('Live', $live->filter('[data-jm-live-word]')->text());
            static::assertNull($live->filter('[data-jm-live-word]')->attr('aria-hidden'));
            static::assertSame('updated just now', $live->filter('[data-jm-live-age][aria-hidden="true"]')->text());
            static::assertCount(1, $live->filter('[data-jm-live-progress][aria-hidden="true"]'));
            static::assertCount(1, $live->filter('.jm-live__mark[aria-hidden="true"]'));
            $name = '';
            foreach ($live->getNode(0)?->childNodes ?? [] as $child) {
                $name .= $child instanceof \DOMElement && $child->getAttribute('aria-hidden') === 'true' ? ' ' : $child->textContent;
            }
            static::assertSame('Live', trim((string) preg_replace('/\s+/', ' ', $name)));
            static::assertCount(0, $live->filter('input, [aria-live], [role]'));
            static::assertNull($live->attr('aria-live'));
            static::assertNull($live->attr('role'));
        }
    }

    public function testATabLabelAndItsBadgeAreEscaped(): void
    {
        $h = self::HOSTILE;
        $tabs = new SubNav($h, [new SubNavItem($h, 'probe', true, null, ['period' => $h], NavBadge::of(1, 0, $h)), new SubNavItem('Other', 'other')]);
        $page = (new Page(new StubBlockScreen(), [], null, '', '', []))->withTabs($tabs);

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'probe', 'badges' => []]);
        $tab = (new Crawler($html))->filter('.jm-subnav__item')->eq(0);

        static::assertSame($h, (new Crawler($html))->filter('nav.jm-subnav')->attr('aria-label'));
        static::assertSame($h, $tab->filter('span')->eq(0)->text());
        static::assertSame('/host/page/probe?menu=3&period=%3Cb%3E%26%22x', $tab->attr('href'));
        static::assertStringContainsString('<span class="jm-nav__badge jm-nav__badge--bad" title="1 critical &lt;b&gt;&amp;&quot;x">1<span class="jm-visually-hidden"> critical &lt;b&gt;&amp;&quot;x</span></span>', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
    }

    public function testEveryIconIsADecorativeDrawingInTheColourOfItsText(): void
    {
        $line = ['line', '0 0 24 24', '1.8', false];
        $expected = [
            'requests' => $line,
            'queries' => $line,
            'cache-http' => $line,
            'exceptions' => $line,
            'users' => $line,
            'background' => $line,
            'stack' => $line,
            'system' => $line,
            'php' => ['logo', '0 0 128 128', null, false],
            'symfony' => ['logo', '0 0 24 24', null, false],
            'frankenphp' => ['logo', '0 0 128 128', null, false],
            'apache' => ['logo', '0 0 128 128', null, true],
            'nginx' => ['logo', '0 0 24 24', null, false],
            'mysql' => ['logo', '0 0 24 24', '2', false],
            'postgresql' => ['logo', '0 0 128 128', null, true],
            'redis' => ['logo', '0 0 128 128', null, false],
        ];
        $names = array_map(static fn(string $file): string => basename($file, '.html.twig'), glob(__DIR__ . '/../../templates/dashboard/icon/*.html.twig') ?: []);
        $known = array_keys($expected);
        sort($names);
        sort($known);

        static::assertSame($known, $names);
        static::assertSame([], array_diff(array_map(static fn(Component $component): string => $component->value, Component::cases()), $known));

        foreach ($expected as $name => [$size, $box, $strokeWidth, $evenOdd]) {
            $html = $this->render('_icon.html.twig', ['name' => $name]);
            $svg = (new Crawler($html))->filter('svg');
            $path = $svg->filter('path');

            static::assertCount(1, $svg, $name);
            static::assertSame('jm-icon jm-icon--' . $size, $svg->attr('class'), $name);
            static::assertSame('true', $svg->attr('aria-hidden'), $name);
            static::assertSame('false', $svg->attr('focusable'), $name);
            static::assertStringContainsString(' viewBox="' . $box . '"', $html, $name);
            static::assertSame($strokeWidth === null ? 'currentColor' : 'none', $svg->attr('fill'), $name);
            static::assertSame($strokeWidth === null ? null : 'currentColor', $svg->attr('stroke'), $name);
            static::assertSame($strokeWidth, $svg->attr('stroke-width'), $name);
            static::assertSame($strokeWidth === null ? null : 'round', $svg->attr('stroke-linecap'), $name);
            static::assertSame($strokeWidth === null ? null : 'round', $svg->attr('stroke-linejoin'), $name);
            static::assertCount(1, $path, $name);
            static::assertSame($evenOdd ? 'evenodd' : null, $path->attr('fill-rule'), $name);
            static::assertSame($evenOdd ? 'evenodd' : null, $path->attr('clip-rule'), $name);
            static::assertSame(0, substr_count($html, 'evenodd') - ($evenOdd ? 2 : 0), $name);
            static::assertNotSame('', (string) $path->attr('d'), $name);
            static::assertSame('', $svg->text(), $name);
            static::assertSame(1, substr_count($html, '<svg'), $name);
        }
    }

    public function testAnIconThatIsNotKnownDrawsNothing(): void
    {
        foreach ([null, '', 'memcached', 'Requests', '../page', "requests\n", 'icon/requests'] as $name) {
            static::assertSame('', $this->render('_icon.html.twig', ['name' => $name]), var_export($name, true));
        }
    }

    public function testACardShowsItsIconItsNameThenItsMarkOrItsBadges(): void
    {
        $html = $this->screen(Block::subnav(new SubNav('Stack', [
            new SubNavItem('All components', 'stack', true, icon: 'stack'),
            new SubNavItem('PHP', 'stack/php', false, new Mark('warn', 'Warning'), icon: 'php'),
            new SubNavItem('Memcached', 'stack/memcached', false, icon: 'memcached'),
            new SubNavItem('Requests', 'requests', false, badge: NavBadge::of(2, 5, 'in the last 6 hours'), icon: 'requests'),
            new SubNavItem('Plain', 'plain'),
        ], 'web-1')));
        $crawler = new Crawler($html);
        $items = $crawler->filter('.jm-subbar > nav.jm-subnav > a.jm-subnav__item');

        static::assertSame(
            [['svg', 'span'], ['svg', 'span', 'span'], ['span'], ['svg', 'span', 'span'], ['span']],
            $items->each(static fn(Crawler $item): array => $item->children()->each(static fn(Crawler $child): string => $child->nodeName())),
        );
        static::assertSame(['All components', 'PHP Warning', 'Memcached', 'Requests 2 critical in the last 6 hours 5 warnings in the last 6 hours', 'Plain'], $items->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame(['page', null, null, null, null], $items->each(static fn(Crawler $item): ?string => $item->attr('aria-current')));
        static::assertSame('jm-mark jm-mark--warn', $items->eq(1)->children()->eq(2)->attr('class'));
        static::assertSame('jm-nav__badges', $items->eq(3)->children()->eq(2)->attr('class'));
        static::assertCount(2, $items->eq(3)->filter('.jm-nav__badge'));
        static::assertSame(['jm-icon jm-icon--line', 'jm-icon jm-icon--logo', 'jm-icon jm-icon--line'], $crawler->filter('.jm-subnav svg')->each(static fn(Crawler $svg): string => (string) $svg->attr('class')));
        static::assertSame(['nav', 'p'], $crawler->filter('.jm-subbar')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame('web-1', $crawler->filter('.jm-subbar > p.jm-node strong')->text());
    }

    public function testGlobalsOfTheHostNamedLikeTheVariablesOfACardChangeNothing(): void
    {
        $stack = Block::subnav(new SubNav('Stack', [
            new SubNavItem('All components', 'stack', icon: 'stack'),
            new SubNavItem('PHP', 'stack/php', true, new Mark('warn', 'Warning'), icon: 'php'),
            new SubNavItem('Memcached', 'stack/memcached'),
        ], 'web-1'));
        $tabs = new SubNav('Application', [new SubNavItem('Requests', 'requests', true, badge: NavBadge::of(1, 2, 'in the last hour'), icon: 'requests'), new SubNavItem('Other', 'other')]);
        $context = ['page' => (new Page(new StubBlockScreen('stack'), [$stack], null, '', '', []))->withTabs($tabs), 'path' => 'stack', 'badges' => []];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertSame(3, substr_count($expected, '<svg class="jm-icon'));
        foreach (['a string', 'requests', 'redis', new \ArrayObject(['icon' => 'redis', 'label' => 'x', 'path' => 'x', 'current' => true, 'mark' => null, 'query' => [], 'badge' => null]), new \stdClass(), true, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['icon', 'name', 'item', 'badge'], $global)), get_debug_type($global));
        }
    }

    /**
     * @return iterable<string, array{Block}>
     */
    public static function hostileStackBlocks(): iterable
    {
        $h = self::HOSTILE;
        $mark = new Mark('warn', $h);

        yield 'subnav' => [Block::subnav(new SubNav($h, [new SubNavItem($h, $h, true, $mark), new SubNavItem($h, $h)], $h))];
        yield 'notice' => [Block::notice(new Notice('bad', $h, $h))];
        yield 'checks' => [Block::checks(new CheckList([new CheckLine($h, $mark, $h, $h, $h, $h, $h), new CheckLine($h, $mark, $h, $h, $h)]))];
        yield 'empty checks' => [Block::checks(new CheckList([], $h, $h))];
        yield 'component tiles' => [Block::componentTiles(new ComponentTiles([
            new ComponentTile($h, $h, 'bad', [new Vital($h, $h, $h), new Vital($h, Tile::NO_VALUE, $h)], [new ComponentLine($h, $h, 'bad', $h, $h)], $h, $h, [$h => $h], $h, false, 1800000000),
            new ComponentTile($h, $h, 'unknown', lines: [new ComponentLine($h, $h, 'unknown', $h)], reading: true),
        ], $h, [new AbsentComponent($h, $h)]))];
        yield 'absent components alone' => [Block::componentTiles(new ComponentTiles([], absent: [new AbsentComponent($h, $h)]))];
        yield 'component head' => [Block::componentHead(new ComponentHead($h, $h, 'bad', $h, $h, [$h], true, 1800000000))];
        yield 'component checks' => [Block::componentChecks([new ComponentCheck($h, $h, 'bad', $h, $h, $h, $h), new ComponentCheck($h, $h, 'info', $h, $h)])];
        yield 'figure boxes' => [Block::figureBoxes([FigureBox::ofFigures($h, [new Figure($h, $h, $h, $mark, 42.0, true), new Figure($h, hint: $h)], $h, new BoxAge($h, 'warn', $h)), FigureBox::ofNames($h, [$h]), FigureBox::beingRead($h)])];
    }

    #[DataProvider('hostileStackBlocks')]
    public function testEachStackBlockEscapesWhatItShows(Block $block): void
    {
        $html = $this->screen($block);

        static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
    }

    public function testAMarkAlwaysCarriesItsWord(): void
    {
        foreach (['bad', 'warn', 'ok', 'unknown', 'info'] as $tone) {
            $mark = new Mark($tone, 'Word ' . $tone);
            $expected = '<span class="jm-mark jm-mark--' . $tone . '">Word ' . $tone . '</span>';

            foreach ([
                Block::subnav(new SubNav('Stack', [new SubNavItem('PHP', 'stack/php', false, $mark)])),
                Block::checks(new CheckList([new CheckLine('php.x', $mark, 'Sentence', 'Explanation', 'PHP')])),
                Block::instances(new InstanceNav([new InstanceNavRow('Connections', [new InstanceNavItem('main', 'stack/mysql', [], mark: $mark)])])),
            ] as $block) {
                static::assertStringContainsString($expected, $this->screen($block), $block->type . ' ' . $tone);
            }
        }
    }

    public function testAnEmptyCheckListSaysNothingToCheck(): void
    {
        $default = new Crawler($this->screen(Block::checks(new CheckList([]))));
        $custom = new Crawler($this->screen(Block::checks(new CheckList([], 'All good', 'No check was raised.'))));

        static::assertCount(0, $default->filter('[data-jm-check]'));
        static::assertStringContainsString('Nothing to check', $default->filter('.jm-checks')->text());
        static::assertStringContainsString('All good', $custom->filter('.jm-checks')->text());
        static::assertStringContainsString('No check was raised.', $custom->filter('.jm-checks')->text());
    }

    public function testAStackLineShowsItsExplanationAndItsIdWithoutUnfolding(): void
    {
        $line = new CheckLine('php.opcache_memory', new Mark('bad', 'Critical'), 'OPcache memory is full', 'Raise opcache.memory_consumption.', 'PHP', 'stack/php', '3 min ago');
        $bare = new CheckLine('mysql.connections', new Mark('warn', 'Warning'), 'Connections <near> the limit', '', 'MySQL · main');

        $crawler = new Crawler($this->screen(Block::checks(new CheckList([$line, $bare]))));
        $check = $crawler->filter('li.jm-check[data-jm-check="php.opcache_memory"][data-jm-severity="bad"]');

        static::assertCount(1, $check);
        static::assertSame('jm-check', $check->attr('class'));
        static::assertSame('OPcache memory is full php.opcache_memory', $check->filter('.jm-check__body > p.jm-check__sentence')->text());
        static::assertSame('php.opcache_memory', $check->filter('.jm-check__sentence > code.jm-check__id')->text());
        static::assertSame('Raise opcache.memory_consumption.', $check->filter('.jm-check__body > p.jm-check__explanation')->text());
        static::assertSame('PHP 3 min ago', $check->filter('.jm-check__where')->text());
        static::assertCount(0, $crawler->filter('details, summary, [data-jm-key]'));
        static::assertStringNotContainsString('Why and what to do', $crawler->text());

        $bareCheck = $crawler->filter('li[data-jm-check="mysql.connections"]');
        static::assertSame('Connections <near> the limit mysql.connections', $bareCheck->filter('.jm-check__sentence')->text());
        static::assertCount(0, $bareCheck->filter('.jm-check__explanation'));
    }

    public function testTheFrameOfTheChecksFollowsEveryLine(): void
    {
        $frame = fn(CheckLine ...$lines): ?string => (new Crawler($this->screen(Block::checks(new CheckList($lines)))))->filter('section.jm-checks')->attr('class');
        $stack = static fn(string $tone): CheckLine => new CheckLine('php.x', new Mark($tone, ucfirst($tone)), 'Sentence', 'Why.', 'PHP');
        $application = static fn(string $tone): CheckLine => new CheckLine('queries.slow', new Mark($tone, ucfirst($tone)), 'Sentence', 'Why.', 'Queries', action: 'What.');

        static::assertSame('jm-panel jm-checks jm-checks--bad', $frame($stack('bad')));
        static::assertSame('jm-panel jm-checks jm-checks--warn', $frame($stack('info'), $stack('warn')));
        static::assertSame('jm-panel jm-checks', $frame($stack('info')));
        static::assertSame('jm-panel jm-checks jm-checks--bad', $frame($application('warn'), $stack('bad')));
        static::assertSame('jm-panel jm-checks jm-checks--bad', $frame($stack('warn'), $application('bad')));
        static::assertSame('jm-panel jm-checks jm-checks--warn', $frame($application('warn'), $stack('info')));
        static::assertSame('jm-panel jm-checks jm-checks--warn', $frame($application('warn')));
    }

    public function testNeighbouringWordsAreSeparatedInTheText(): void
    {
        $warning = new Mark('warn', 'Warning');
        $crawler = new Crawler($this->screen(
            Block::subnav(new SubNav('Stack', [new SubNavItem('PHP', 'stack/php', false, $warning)])),
            Block::notice(new Notice('bad', 'The stack could not be read')),
            Block::checks(new CheckList([new CheckLine('php.x', $warning, 'Sentence', 'Explanation', 'PHP', 'stack/php', '12 s ago')])),
            Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'warn', 'MySQL 8.4.3', null, ['db.internal:3306', 'read 2 min ago'])),
            Block::componentChecks([new ComponentCheck('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', 'Raise it.', null, 'read 2 min ago')]),
            Block::figureBoxes([FigureBox::ofFigures('OPcache', [new Figure('Memory', '92.4 %', mark: $warning, share: 92.4)], age: new BoxAge('read 2 min ago', 'warn', 'It did not answer.'))]),
        ));

        static::assertSame('PHP Warning', $crawler->filter('.jm-subnav__item')->text());
        static::assertSame('Error The stack could not be read', $crawler->filter('.jm-notice__title')->text());
        static::assertSame('PHP 12 s ago', $crawler->filter('.jm-check__where')->text());
        static::assertSame('MySQL · main MySQL 8.4.3 db.internal:3306 read 2 min ago', $crawler->filter('.jm-chead__line')->text());
        static::assertSame('Warning OPcache memory is 92.4 % full php.opcache_memory read 2 min ago Raise it.', $crawler->filter('.jm-ccheck')->text());
        static::assertSame('OPcache read 2 min ago It did not answer.', $crawler->filter('.jm-fbox__head')->text());
        static::assertSame('Memory 92.4 % Warning', $crawler->filter('.jm-fbox__figure')->text());
    }

    public function testEveryDashboardTemplateEscapesExplicitlyAndOnlyTheLayoutPrintsRawHtml(): void
    {
        $root = __DIR__ . '/../../templates/dashboard/';
        $raw = [];
        $templates = 0;

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!str_ends_with($file->getFilename(), '.html.twig')) {
                continue;
            }

            ++$templates;
            $name = substr($file->getPathname(), \strlen($root));
            $source = (string) file_get_contents($file->getPathname());

            static::assertStringStartsWith("{% autoescape 'html' %}", $source, $name);
            if (preg_match_all('/\|\s*raw\b/', $source, $matches) > 0) {
                $raw[$name] = \count($matches[0]);
            }
        }

        static::assertGreaterThan(10, $templates);
        static::assertSame(['layout.html.twig' => 1], $raw);
    }

    public function testTheLineOfTheNodeIsRenderedOnceAndStartsHidden(): void
    {
        $html = $this->screen(Block::subnav(new SubNav('Stack', [new SubNavItem('Overview', 'stack', true)], 'web-1')));
        $without = $this->screen(Block::subnav(new SubNav('Stack', [new SubNavItem('Overview', 'stack', true)])));
        $line = (new Crawler($html))->filter('.jm-subbar > p.jm-node');

        static::assertStringContainsString('<nav class="jm-subnav" aria-label="Stack">', $html);
        static::assertStringContainsString('<p class="jm-node" data-jm-node="web-1" data-jm-node-changed hidden>Answered by <strong>web-1</strong><span class="jm-node__changed"> — another web server answered this refresh</span></p>', $html);
        static::assertCount(1, $line);
        static::assertSame(['web-1', '', ''], [$line->attr('data-jm-node'), $line->attr('data-jm-node-changed'), $line->attr('hidden')]);
        static::assertSame('Answered by web-1 — another web server answered this refresh', $line->text());
        static::assertSame(1, substr_count($html, 'data-jm-node='));
        static::assertSame(1, substr_count($html, 'data-jm-node-changed'));
        static::assertSame(1, substr_count($html, ' hidden'));
        static::assertSame(1, substr_count($html, 'web-1</strong>'));
        static::assertStringNotContainsString('data-jm-node', $without);
        static::assertStringNotContainsString('Answered by', $without);
        static::assertStringNotContainsString(' hidden', $without);
    }

    public function testTheLineOfTheNodeIsHiddenOnADetailToo(): void
    {
        $html = $this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('php'), [
            Block::subnav(new SubNav('Stack', [new SubNavItem('All components', 'stack'), new SubNavItem('PHP', 'stack/php', true)], '<b>&"x')),
            Block::componentHead(new ComponentHead('php', 'PHP', 'ok')),
        ], null, '', '', []), 'path' => 'stack/php', 'badges' => []]);
        $lines = (new Crawler($html))->filter('[data-jm-node]');

        static::assertCount(1, $lines);
        static::assertSame(['p', '<b>&"x', '', ''], [$lines->nodeName(), $lines->attr('data-jm-node'), $lines->attr('data-jm-node-changed'), $lines->attr('hidden')]);
        static::assertStringNotContainsString('<b>&', $html);
        static::assertCount(1, (new Crawler($html))->filter('[data-jm-node-changed]'));
    }

    public function testLinksOfABlockGoThroughTheHostUrls(): void
    {
        $crawler = new Crawler($this->screen(
            Block::subnav(new SubNav('Stack', [new SubNavItem('Overview', 'stack', true), new SubNavItem('PHP', 'stack/php')])),
            Block::checks(new CheckList([new CheckLine('php.x', new Mark('warn', 'Warning'), 'Sentence', 'Explanation', 'PHP', 'stack/php')])),
            Block::componentTiles(new ComponentTiles([new ComponentTile('php', 'PHP', 'ok', path: 'stack/php')])),
        ));

        static::assertSame(
            ['/host/page/stack?menu=3', '/host/page/stack/php?menu=3', '/host/page/stack/php?menu=3', '/host/page/stack/php?menu=3'],
            $crawler->filter('a[href]')->each(static fn(Crawler $a): string => (string) $a->attr('href')),
        );
        static::assertSame('page', $crawler->filter('.jm-subnav a')->eq(0)->attr('aria-current'));
        static::assertNull($crawler->filter('.jm-subnav a')->eq(1)->attr('aria-current'));
    }

    public function testTheInstancesBlockEscapesItsLabels(): void
    {
        $html = $this->screen(Block::instances(new InstanceNav([
            new InstanceNavRow('Servers', [new InstanceNavItem('<b>x</b>', 'stack/mysql', ['connection' => '<b>x</b>'], true, '"><script>', new Mark('warn', '<b>x</b>'))]),
            new InstanceNavRow('Databases', [new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], false, '"><script>')]),
        ])));

        static::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        static::assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('<script>', $html);
        static::assertStringNotContainsString('"><script', $html);

        $crawler = new Crawler($html);
        static::assertSame(['Servers', 'Databases'], $crawler->filter('[data-jm-instances] nav')->each(static fn(Crawler $row): string => (string) $row->attr('aria-label')));
        static::assertSame('/host/page/stack/mysql?menu=3&connection=%3Cb%3Ex%3C%2Fb%3E', $crawler->filter('[data-jm-instances] a')->eq(0)->attr('href'));
        static::assertSame('true', $crawler->filter('[data-jm-instances] a')->eq(0)->attr('aria-current'));
        static::assertNull($crawler->filter('[data-jm-instances] a')->eq(1)->attr('aria-current'));
        static::assertSame('<b>x</b>', $crawler->filter('[data-jm-instances] a .jm-mark')->text());
    }

    public function testAConnectionNameWithADotASlashOrASpaceMakesAUsableLink(): void
    {
        $names = ['a.b', 'a/b', 'é è'];
        $item = static fn(string $name): InstanceNavItem => new InstanceNavItem($name, 'stack/mysql', ['connection' => $name]);
        $crawler = new Crawler($this->screen(
            Block::instances(new InstanceNav([new InstanceNavRow('Databases', array_map($item, $names))])),
            Block::componentTiles(new ComponentTiles(array_map(static fn(string $name): ComponentTile => new ComponentTile('mysql.' . $name, 'MySQL · ' . $name, 'ok', path: 'stack/mysql', query: ['connection' => $name]), $names))),
            Block::checks(new CheckList(array_map(static fn(string $name): CheckLine => new CheckLine('mysql.connections', new Mark('warn', 'Warning'), 'Sentence', '', 'MySQL · ' . $name, 'stack/mysql', query: ['connection' => $name]), $names))),
        ));

        $links = $crawler->filter('a[href]')->each(static fn(Crawler $a): string => (string) $a->attr('href'));

        static::assertCount(9, $links);
        foreach ($links as $i => $link) {
            $url = parse_url($link);
            static::assertSame('/host/page/stack/mysql', $url['path'] ?? null);
            parse_str($url['query'] ?? '', $query);
            static::assertSame($names[$i % 3], $query['connection'] ?? null, $link);
        }
    }

    public function testASectionIsNamedByItsTitleAndItsTableHasNoTitleOfItsOwn(): void
    {
        $table = $this->table([new Row('k1', ['name' => new Cell('a'), 'count' => new Cell('3')])]);
        $section = new Section('commands', 'Commands', 'Runs of bin/console, by cron, a deploy or by hand.', [Block::notice(new Notice('info', 'No transport to count')), Block::table($table)], 'count', 'desc', ['count' => 'desc', 'name' => 'asc']);

        $html = $this->composed(Block::section($section));
        $crawler = new Crawler($html);
        $element = $crawler->filter('.jm-screen > section.jm-section');

        static::assertCount(1, $element);
        static::assertSame('jm-commands', $element->attr('id'));
        static::assertSame('jm-section-commands-title', $element->attr('aria-labelledby'));
        static::assertSame('Commands', $element->filter('h2#jm-section-commands-title')->text());
        static::assertSame('Runs of bin/console, by cron, a deploy or by hand.', $element->filter('.jm-section__summary')->text());
        static::assertStringContainsString('No transport to count', $element->filter('.jm-notice')->text());
        static::assertCount(0, $element->filter('.jm-panel h2'));
        static::assertSame('div', $element->filter('.jm-panel')->nodeName());
        static::assertNull($element->filter('.jm-panel')->attr('aria-labelledby'));
        static::assertSame('jm-section-commands-title', $element->filter('.jm-table-wrap')->attr('aria-labelledby'));
        static::assertSame('1 row', $element->filter('.jm-panel__meta')->text());
        static::assertStringNotContainsString('Stubs', $html);
        static::assertLessThan((int) strpos($html, 'jm-notice'), (int) strpos($html, 'jm-section__title'));
        static::assertLessThan((int) strpos($html, 'jm-panel'), (int) strpos($html, 'jm-notice'));

        $alone = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]));

        static::assertSame('Stubs', $alone->filter('.jm-panel h2#jm-stubs-title')->text());
        static::assertSame('jm-stubs-title', $alone->filter('.jm-panel')->attr('aria-labelledby'));
    }

    public function testAnEmptySectionShowsNoTable(): void
    {
        $own = Block::notice(new Notice('info', 'No transport to count'));
        $empty = ['title' => 'No scheduled task is declared.', 'text' => 'Tasks show up here once a schedule declares them.'];

        $crawler = new Crawler($this->composed(Block::section(new Section('tasks', 'Scheduled tasks', 'What Symfony Scheduler starts by the clock.', [$own], 'count', 'desc', ['count' => 'desc'], $empty))));
        $element = $crawler->filter('section#jm-tasks');

        foreach (['table', '.jm-panel', '.jm-cards', '.jm-state'] as $selector) {
            static::assertCount(0, $element->filter($selector), $selector);
        }
        static::assertCount(1, $element->filter('.jm-notice'));
        static::assertCount(1, $element->filter('p.jm-section__empty'));
        static::assertSame('No scheduled task is declared. Tasks show up here once a schedule declares them.', $element->filter('p.jm-section__empty')->text());
        static::assertSame('No scheduled task is declared.', $element->filter('p.jm-section__empty > strong')->text());
        static::assertLessThan((int) strpos($element->html(), 'jm-section__empty'), (int) strpos($element->html(), 'jm-notice'));

        $html = $this->composed(Block::section(new Section('tasks', 'Scheduled tasks', '', [], empty: ['title' => 'No scheduled task is declared.', 'text' => ''])));

        static::assertStringContainsString('<p class="jm-section__empty"><strong>No scheduled task is declared.</strong></p>', $html);
        static::assertStringNotContainsString('jm-section__empty', $this->composed(Block::section(new Section('tasks', 'Scheduled tasks', '', [$own]))));
    }

    public function testTheTextsOfASectionAreEscaped(): void
    {
        $table = $this->table([new Row('k1', ['name' => new Cell(self::HOSTILE)])]);

        foreach ([
            $this->composed(Block::section(new Section('commands', self::HOSTILE, self::HOSTILE, [Block::table($table)], 'count', 'desc', ['count' => 'desc']))),
            $this->composed(Block::section(new Section('tasks', self::HOSTILE, self::HOSTILE, [], empty: ['title' => self::HOSTILE, 'text' => self::HOSTILE_SQL]))),
        ] as $html) {
            static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
            static::assertStringNotContainsString('<b>', $html);
            static::assertStringNotContainsString('<script>', $html);
        }
    }

    public function testGlobalsOfTheHostNamedLikeTheVariablesOfABlockChangeNothing(): void
    {
        $table = $this->table([new Row('k1', ['name' => new Cell('a'), 'count' => new Cell('3')])]);
        $stack = Block::subnav(new SubNav('Stack', [new SubNavItem('All components', 'stack'), new SubNavItem('PHP', 'stack/php', true)]));
        $tabs = new SubNav('Application', [new SubNavItem('Stub', 'stub', true), new SubNavItem('Other', 'other')]);
        $screen = new Page(new StubScreen(), [Block::cards([]), Block::table($table), $stack], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
        $section = new Section('commands', 'Commands', 'Runs of bin/console.', [Block::table($table)], 'count', 'desc', ['count' => 'desc', 'name' => 'asc']);
        $composed = new Page(new ComposedScreen('background', 'Background', 'Work done in the background', Space::Application, [new StubSection('commands')]), [Block::section($section)], Period::OneHour, '', '', []);

        foreach (['screen' => [$screen->withTabs($tabs), 'stub'], 'composed' => [$composed, 'background']] as $kind => [$page, $path]) {
            $context = ['page' => $page, 'path' => $path, 'badges' => []];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('aria-sort=', $expected, $kind);
            foreach (['a string', new \ArrayObject(['id' => 'x', 'sort' => 'name', 'items' => []]), new \stdClass()] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, ['section' => $global, 'subnav' => $global]), $kind);
            }
        }
    }

    public function testAnEmptyCheckListIsRenderedAsBefore(): void
    {
        static::assertSame(self::LEGACY_EMPTY_CHECKS . "\n", $this->render('block/checks.html.twig', ['block' => Block::checks(new CheckList([], 'Nothing to check on PHP', 'No check was raised.'))]));
    }

    public function testAnApplicationLineIsRenderedAsBefore(): void
    {
        $list = new CheckList([
            new CheckLine('queries.slow', new Mark('warn', 'Warning'), 'One query ran slower than 100 ms', 'A slow query holds <its> request.', 'Queries', 'stack', '3 min ago', ['period' => '1h'], 'Slow queries', 'Add an index.', 'SELECT * FROM orders WHERE id = ?'),
            new CheckLine('requests.server_errors', new Mark('bad', 'Critical'), '3 requests ended in a server error', '', '', action: 'Open Exceptions.'),
        ], title: 'Worth a look');

        static::assertSame(self::APPLICATION_CHECKS . "\n", $this->render('block/checks.html.twig', ['block' => Block::checks($list)]));
    }

    public function testACheckWithAnActionShowsWhyAndWhatToDoSideBySide(): void
    {
        $crawler = new Crawler($this->screen(Block::checks(new CheckList([
            new CheckLine('queries.slow', new Mark('warn', 'Warning'), 'One query ran slower than 100 ms', 'A slow query holds the request.', 'Queries', 'stack', title: 'Slow queries', action: 'Add an index.', code: 'SELECT * FROM orders WHERE customer_id = ?'),
            new CheckLine('requests.server_errors', new Mark('bad', 'Critical'), '3 requests ended in a server error', 'Each one showed an error page.', '', action: 'Open Exceptions.'),
        ], title: 'Worth a look'))));
        $slow = $crawler->filter('li.jm-check[data-jm-check="queries.slow"][data-jm-severity="warn"]');
        $errors = $crawler->filter('li.jm-check[data-jm-check="requests.server_errors"][data-jm-severity="bad"]');

        static::assertSame('jm-panel jm-checks jm-checks--bad', $crawler->filter('section.jm-checks')->attr('class'));
        static::assertSame('Slow queries · One query ran slower than 100 ms', $slow->filter('.jm-check__sentence')->text());
        static::assertSame('Slow queries', $slow->filter('.jm-check__sentence > strong')->text());
        static::assertSame('SELECT * FROM orders WHERE customer_id = ?', $slow->filter('.jm-check__body > pre.jm-check__code > code')->text());
        static::assertSame(['Why it matters A slow query holds the request.', 'What to do Add an index.'], $slow->filter('.jm-check__advice > p')->each(static fn(Crawler $p): string => $p->text()));
        static::assertSame(['Why it matters', 'What to do'], $slow->filter('.jm-check__advice > p > strong:first-child')->each(static fn(Crawler $strong): string => $strong->text()));
        static::assertSame('/host/page/stack?menu=3', $slow->filter('.jm-check__where a')->attr('href'));
        static::assertCount(0, $crawler->filter('details'));

        static::assertSame('3 requests ended in a server error', $errors->filter('.jm-check__sentence')->text());
        static::assertCount(0, $errors->filter('.jm-check__sentence strong, pre, .jm-check__where'));
        static::assertSame(['Why it matters Each one showed an error page.', 'What to do Open Exceptions.'], $errors->filter('.jm-check__advice > p')->each(static fn(Crawler $p): string => $p->text()));

        $warning = new Crawler($this->screen(Block::checks(new CheckList([
            new CheckLine('queries.slow', new Mark('warn', 'Warning'), 'Sentence', 'Why.', 'Queries', action: 'What.'),
            new CheckLine('php.x', new Mark('bad', 'Critical'), 'Sentence', 'Why.', 'PHP'),
        ]))));

        static::assertSame('jm-panel jm-checks jm-checks--bad', $warning->filter('section.jm-checks')->attr('class'));
        static::assertSame('jm-panel jm-checks jm-checks--warn', (new Crawler($this->screen(Block::checks(new CheckList([
            new CheckLine('queries.slow', new Mark('warn', 'Warning'), 'Sentence', 'Why.', 'Queries', action: 'What.'),
        ])))))->filter('section.jm-checks')->attr('class'));
    }

    public function testTheTitleOfTheChecksComesFromTheList(): void
    {
        $line = new CheckLine('php.x', new Mark('warn', 'Warning'), 'Sentence', 'Explanation', 'PHP');
        $titled = new Crawler($this->screen(Block::checks(new CheckList([$line], title: 'Worth a look'))));
        $empty = new Crawler($this->screen(Block::checks(new CheckList([], 'Nothing to flag', '', 'Worth a look'))));
        $default = new Crawler($this->screen(Block::checks(new CheckList([$line]))));

        static::assertSame(['Worth a look', 'Worth a look'], [$titled->filter('section.jm-checks')->attr('aria-label'), $titled->filter('.jm-checks h2')->text()]);
        static::assertSame(['Worth a look', 'Nothing to flag'], [$empty->filter('section.jm-checks')->attr('aria-label'), $empty->filter('.jm-checks h2')->text()]);
        static::assertSame(['To check', 'To check'], [$default->filter('section.jm-checks')->attr('aria-label'), $default->filter('.jm-checks h2')->text()]);
    }

    public function testASplitReadsItsThreePartsAndTitlesItsShortText(): void
    {
        $cell = (new Crawler($this->cells(new Column('split', 'Time split', false), Cell::split(['php' => 1.0, 'sql' => 1.0, 'http' => 0.0], 'SQL 1 ms'))))->filter('td.jm-col-split');

        static::assertSame('PHP 1 ms, SQL 1 ms, HTTP out 0 ms', $cell->filter('.jm-visually-hidden')->text());
        static::assertSame('SQL 1 ms', $cell->filter('.jm-split__text[aria-hidden="true"]')->attr('title'));
    }

    public function testATitledRouteRepeatsItsName(): void
    {
        $crawler = new Crawler($this->cells(new Column('route', 'Route', false), Cell::route('GET app_report_export', true), Cell::route('GET app_home')));

        static::assertSame(['app_report_export', null], $crawler->filter('td.jm-col-route code.jm-route')->each(static fn(Crawler $code): ?string => $code->attr('title')));
    }

    public function testASplitCellSaysItsThreePartsInWords(): void
    {
        $cell = (new Crawler($this->cells(new Column('split', 'Time split', false), Cell::split(['php' => 77.0, 'sql' => 10.0, 'http' => 57.0], '77 · 10 · 57'))))->filter('td.jm-col-split');

        static::assertSame('PHP 77 ms, SQL 10 ms, HTTP out 57 ms', $cell->filter('.jm-visually-hidden')->text());
        static::assertSame('77 · 10 · 57', $cell->filter('.jm-split__text[aria-hidden="true"]')->text());
        static::assertSame('true', $cell->filter('svg')->attr('aria-hidden'));
        static::assertSame(['jm-split__part jm-split__part--php', 'jm-split__part jm-split__part--sql', 'jm-split__part jm-split__part--http'], $cell->filter('svg rect')->each(static fn(Crawler $rect): string => (string) $rect->attr('class')));
        static::assertSame(['0', '51.19', '59.58'], $cell->filter('svg rect')->each(static fn(Crawler $rect): string => (string) $rect->attr('x')));
        static::assertSame(['49.19', '6.39', '36.42'], $cell->filter('svg rect')->each(static fn(Crawler $rect): string => (string) $rect->attr('width')));

        $odd = (new Crawler($this->cells(new Column('split', 'Time split', false), Cell::split(['php' => -3.0, 'sql' => \NAN, 'http' => \INF], 'odd'))))->filter('td.jm-col-split');

        static::assertSame('PHP 0 ms, SQL 0 ms, HTTP out 0 ms', $odd->filter('.jm-visually-hidden')->text());
        static::assertCount(0, $odd->filter('svg'));
        static::assertSame('odd', $odd->filter('.jm-split__text')->text());
    }

    public function testASplitWithoutSqlNorHttpDrawsOnePart(): void
    {
        $cell = (new Crawler($this->cells(new Column('split', 'Time split', false), Cell::split(['php' => 120.0, 'sql' => 0.0, 'http' => 0.0], 'PHP only'))))->filter('td.jm-col-split');
        $rect = $cell->filter('svg rect');

        static::assertCount(1, $rect);
        static::assertSame(['jm-split__part jm-split__part--php', '0', '96'], [$rect->attr('class'), $rect->attr('x'), $rect->attr('width')]);
        static::assertSame('PHP only', $cell->filter('.jm-split__text')->text());
        static::assertSame('PHP 120 ms, SQL 0 ms, HTTP out 0 ms', $cell->filter('.jm-visually-hidden')->text());
        static::assertSame('PHP 120 ms, SQL <1 ms, HTTP out 0 ms', (new Crawler($this->cells(new Column('split', 'Time split', false), Cell::split(['php' => 120.0, 'sql' => 0.4, 'http' => 0.0], 'PHP only'))))->filter('td.jm-col-split .jm-visually-hidden')->text());
    }

    public function testABarIsBoundedAndHiddenFromAssistiveTechnology(): void
    {
        foreach ([[0.424, '42'], [1.7, '100'], [-0.2, '0'], [\NAN, '0'], [\INF, '0'], [0.0, '0'], [1.0, '100']] as [$share, $width]) {
            $cell = (new Crawler($this->cells(new Column('total', 'Total time'), Cell::bar('1.2 s', $share))))->filter('td.jm-num');
            $svg = $cell->filter('.jm-bar > svg');

            static::assertSame('true', $svg->attr('aria-hidden'), (string) $share);
            static::assertSame('100', $svg->filter('rect.jm-bar__rail')->attr('width'), (string) $share);
            static::assertSame($width, $svg->filter('rect.jm-bar__fill')->attr('width'), (string) $share);
            static::assertSame('1.2 s', $cell->filter('.jm-bar__value')->text(), (string) $share);
            static::assertSame('1.2 s', trim($cell->text()), (string) $share);
        }
    }

    public function testTagsCarryTheirTextAndTone(): void
    {
        $crawler = new Crawler($this->cells(new Column('problems', 'Problems', false), Cell::tags([new Tag('N+1', 'warn'), new Tag('5xx', 'bad')]), Cell::tags([])));
        $cells = $crawler->filter('td.jm-col-problems');

        static::assertSame([['jm-tag jm-tag--warn', 'N+1'], ['jm-tag jm-tag--bad', '5xx']], $cells->eq(0)->filter('span')->each(static fn(Crawler $tag): array => [(string) $tag->attr('class'), $tag->text()]));
        static::assertSame('N+1 5xx', $cells->eq(0)->text());
        static::assertSame('', $cells->eq(1)->html());
    }

    public function testTheLegendNamesTheThreeParts(): void
    {
        $columns = [new Column('name', 'Name', false), new Column('split', 'Time split', false)];
        $rows = [new Row('k1', ['name' => new Cell('a'), 'split' => Cell::split(['php' => 1.0, 'sql' => 1.0, 'http' => 1.0], '1 · 1 · 1')])];
        $with = new Table('routes', 'Routes', $columns, $rows, 3, 'route', partsLegend: true, footnote: 'Averages per request.');
        $without = new Table('routes', 'Routes', $columns, $rows);

        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$with])), 'block' => Block::table($with)]));
        $legend = $crawler->filter('.jm-panel__header > .jm-legend');

        static::assertSame(['your PHP code', 'SQL', 'HTTP out'], $legend->filter('.jm-legend__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame(['jm-legend__swatch jm-legend__swatch--php', 'jm-legend__swatch jm-legend__swatch--sql', 'jm-legend__swatch jm-legend__swatch--http'], $legend->filter('.jm-legend__item > span[aria-hidden="true"]')->each(static fn(Crawler $swatch): string => (string) $swatch->attr('class')));
        static::assertSame('4 routes', $crawler->filter('.jm-panel__header > .jm-panel__meta')->text());
        static::assertSame(['3 more routes not shown', 'Averages per request.'], $crawler->filter('.jm-panel > p')->each(static fn(Crawler $p): string => $p->text()));
        static::assertSame('jm-panel__footnote', $crawler->filter('.jm-panel > p')->eq(1)->attr('class'));

        $plain = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$without])), 'block' => Block::table($without)]));

        static::assertCount(0, $plain->filter('.jm-legend, .jm-panel__footnote'));
    }

    public function testTheTextsOfTheNewBlocksAreEscaped(): void
    {
        $h = self::HOSTILE;
        $table = new Table('routes', $h, [new Column('name', $h, false), new Column('total', $h), new Column('split', $h, false), new Column('problems', $h, false)], [
            new Row('k1', ['name' => new Cell($h), 'total' => Cell::bar($h, 0.5), 'split' => Cell::split(['php' => 1.0, 'sql' => 2.0, 'http' => 3.0], $h), 'problems' => Cell::tags([new Tag($h, 'warn')])]),
        ], partsLegend: true, footnote: $h);
        $page = new Page(new StubScreen('stub'), [
            Block::lead(new Lead($h, $h, [1, 2, 3], $h, $h)),
            Block::checks(new CheckList([new CheckLine($h, new Mark('bad', $h), $h, $h, $h, 'stub', $h, [], $h, $h, $h)], $h, $h, $h)),
            Block::table($table),
            Block::guide(new Guide([new GuideItem($h, $h, [$h => 'stub'])])),
            Block::lead(new Lead($h)),
        ], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'badges' => [], 'screens' => ['stub']]);

        static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        $crawler = new Crawler($html);
        static::assertSame([1, 2, 1, 1], [$crawler->filter('h1')->count(), $crawler->filter('.jm-lead')->count(), $crawler->filter('.jm-guide')->count(), $crawler->filter('.jm-legend')->count()]);
        static::assertCount(1, $crawler->filter('.jm-lead')->eq(0)->filter('h1 + p.jm-lead__detail'));
        static::assertSame(['h2'], $crawler->filter('.jm-lead')->eq(1)->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame('How to read this screen', $crawler->filter('section.jm-guide')->attr('aria-label'));
        static::assertSame('How to read this screen', $crawler->filter('section.jm-guide > h2')->text());
    }

    public function testTheLinksOfAGuideItemAreSeparatedByADot(): void
    {
        $guide = Block::guide(new Guide([
            new GuideItem('Where', 'the time goes.', ['Queries' => 'queries', 'Gone' => 'gone', 'Cache & HTTP' => 'cache-http', 'Stack' => 'stack/php']),
            new GuideItem('Alone', 'one link.', ['Gone' => 'gone', 'Queries' => 'queries']),
            new GuideItem('None', 'no link.', ['Gone' => 'gone']),
        ]));

        $items = (new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('stack'), [$guide], null, '', '', []), 'path' => 'stack', 'badges' => [], 'screens' => ['stack', 'queries', 'cache-http']])))->filter('.jm-guide li');

        static::assertSame('Where the time goes. Queries · Cache & HTTP · Stack', $items->eq(0)->text());
        static::assertSame(['Queries', 'Cache & HTTP', 'Stack'], $items->eq(0)->filter('a')->each(static fn(Crawler $a): string => $a->text()));
        static::assertSame([' · ', ' · '], $items->eq(0)->filter('span.jm-guide__separator[aria-hidden="true"]')->each(static fn(Crawler $span): string => $span->text(null, false)));
        static::assertSame('Alone one link. Queries', $items->eq(1)->text());
        static::assertCount(0, $items->eq(1)->filter('.jm-guide__separator'));
        static::assertSame('None no link.', $items->eq(2)->text());
        static::assertCount(0, $items->eq(2)->filter('a, .jm-guide__separator'));
    }

    public function testALeadInASectionIsASecondLevelHeading(): void
    {
        $lead = Block::lead(new Lead('Sentence of the section', 'Detail.', [1, 3, 2], 'runs per minute', '1 hour ago'));
        $section = new Section('commands', 'Commands', 'Runs of bin/console.', [$lead, Block::table($this->table([new Row('k1', ['name' => new Cell('a')])]))]);
        $crawler = new Crawler($this->composed(Block::section($section)));

        static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('Background', $crawler->filter('.jm-screen > .jm-heading > h1')->text());
        static::assertSame('Sentence of the section', $crawler->filter('section#jm-commands > section.jm-lead > h2.jm-lead__title')->text());
    }

    public function testAHostGlobalDoesNotStandInForABlockVariable(): void
    {
        $table = new Table('routes', 'Routes', [new Column('name', 'Name', false, 'name'), new Column('split', 'Time split', false), new Column('total', 'Total', sort: 'total')], [
            new Row('k1', ['name' => new Cell('a'), 'split' => Cell::split(['php' => 3.0, 'sql' => 1.0, 'http' => 0.0], '3 · 1'), 'total' => Cell::bar('4 ms', 0.4)]),
        ], partsLegend: true, footnote: 'Averages per request.');
        $checks = new CheckList([
            new CheckLine('queries.repeated', new Mark('warn', 'Warning'), 'One query ran 12 times', 'Why.', 'Queries', 'queries', null, ['period' => '1h'], 'Repeated queries', 'What.', 'SELECT 1'),
            new CheckLine('php.x', new Mark('bad', 'Critical'), 'Sentence', 'Explanation', 'PHP', 'stack/php'),
        ], title: 'Worth a look');
        $guide = new Guide([new GuideItem('Total', 'is the time.', ['Queries' => 'queries', 'Stack' => 'stack'])]);
        $blocks = [Block::lead(new Lead('Sentence', 'Detail', [1, 4, 2], 'requests per minute', '1 hour ago')), Block::checks($checks), Block::cards([new Card('Hits', '3')]), Block::table($table), Block::guide($guide)];
        $tabs = new SubNav('Application', [new SubNavItem('Stub', 'stub', true), new SubNavItem('Other', 'other')]);
        $screen = (new Page(new StubScreen(), $blocks, Period::OneHour, 'name', 'asc', (new StubScreen())->sorts()))->withTabs($tabs);
        $section = new Section('commands', 'Commands', 'Runs of bin/console.', array_values(array_filter($blocks, static fn(Block $block): bool => $block->type !== Block::CARDS)), 'total', 'desc', ['total' => 'desc', 'name' => 'asc']);
        $composed = new Page(new ComposedScreen('background', 'Background', 'Work done in the background', Space::Application, [new StubSection('commands')]), [Block::section($section)], Period::OneHour, '', '', []);

        foreach (['screen' => [$screen, 'stub'], 'composed' => [$composed, 'background']] as $kind => [$page, $path]) {
            $context = ['page' => $page, 'path' => $path, 'badges' => [], 'screens' => ['stub', 'stack']];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('jm-guide', $expected, $kind);
            static::assertStringContainsString('/host/page/stack/php?menu=3', $expected, $kind);
            static::assertStringNotContainsString('/host/page/queries', $expected, $kind);
            foreach (['a string', ['stub', 'stack', 'queries'], new \ArrayObject(['id' => 'x', 'sort' => 'name', 'items' => [], 'lines' => []]), new \stdClass(), true] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['screens', 'lead', 'guide', 'checks', 'legend', 'section', 'subnav', 'list', 'table', 'cell', 'page_title'], $global)), $kind);
            }
        }
    }

    public function testAnAnchorCardLinksToItsSection(): void
    {
        $html = $this->render('block/cards.html.twig', ['block' => Block::cards([
            new Card('Messages', '42', 'handled, 45 sent, 3 failed', 'bad', anchor: 'messages'),
            new Card('Runs', '3', 'in the last hour'),
        ])]);
        $cards = (new Crawler($html))->filter('.jm-card');

        static::assertSame('jm-card jm-card--bad', $cards->eq(0)->attr('class'));
        static::assertSame('<h2 class="jm-card__label"><a class="jm-card__link" href="#jm-messages">Messages</a></h2>', $cards->eq(0)->filter('h2')->outerHtml());
        static::assertSame(['42', 'handled, 45 sent, 3 failed'], $cards->eq(0)->filter('p')->each(static fn(Crawler $p): string => $p->text()));
        static::assertStringContainsString("<article class=\"jm-card\">\n            <h2 class=\"jm-card__label\">Runs</h2>\n                            <p class=\"jm-card__value\">3</p>\n", $html);
        static::assertCount(1, (new Crawler($html))->filter('a'));
    }

    public function testANestedRowIsMarkedAndNotCounted(): void
    {
        $table = new Table('exceptions', 'Exceptions', [new Column('name', 'Name', false), new Column('count', 'Count')], [
            new Row('k1', ['name' => new Cell('RuntimeException'), 'count' => new Cell('3')]),
            new Row('k1-a', ['name' => new Cell('GET app_home'), 'count' => new Cell('2')], ['data-jm-place' => 'a'], nested: true),
            new Row('k1-b', ['name' => new Cell('app:import'), 'count' => new Cell('1')], nested: true),
            new Row('k2', ['name' => new Cell('LogicException'), 'count' => new Cell('1')]),
            new Row('other', ['name' => new Cell('Other places'), 'count' => new Cell('4')], muted: true, nested: true),
            new Row('rest', ['name' => new Cell('Other exceptions'), 'count' => new Cell('5')], muted: true),
        ], 1, 'exception');

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]);
        $rows = (new Crawler($html))->filter('tbody tr');

        static::assertSame('3 exceptions', (new Crawler($html))->filter('.jm-panel__meta')->text());
        static::assertSame([null, 'jm-row--nested', 'jm-row--nested', null, 'jm-row--muted jm-row--nested', 'jm-row--muted'], $rows->each(static fn(Crawler $row): ?string => $row->attr('class')));
        static::assertStringContainsString('<tr class="jm-row--nested" data-jm-place="a">', $html);
        static::assertSame(3, substr_count($html, '<tr>'), 'The row of the header and the two rows that are neither nested nor muted.');
        static::assertSame(1, substr_count($html, '<tr class="jm-row--muted">'));
    }

    public function testAHostGlobalDoesNotStandInForTheVariablesOfTheTopOfAComposedPage(): void
    {
        $table = new Table('exceptions', 'Exceptions', [new Column('name', 'Name', false, 'name'), new Column('count', 'Count', sort: 'count')], [
            new Row('k1', ['name' => new Cell('RuntimeException'), 'count' => new Cell('3')]),
            new Row('k1-a', ['name' => new Cell('GET app_home'), 'count' => new Cell('3')], nested: true),
        ]);
        $checks = new CheckList([], 'Nothing to flag', 'No failed message in the last hour.', 'Worth a look');
        $section = new Section('messages', 'Messages', 'Work handed to Messenger.', [Block::notice(new Notice('info', 'No transport to count')), Block::table($table)], 'count', 'desc', ['count' => 'desc', 'name' => 'asc']);
        $blocks = [
            Block::lead(new Lead('4 messages handled in the last hour.', '1 message failed.')),
            Block::checks($checks),
            Block::cards([new Card('Messages', '4', 'handled, 4 sent, 1 failed', 'bad', anchor: 'messages'), new Card('Tasks', '2', anchor: 'tasks')]),
            Block::section($section),
            Block::guide(new Guide([new GuideItem('Sent and handled.', 'Text.')])),
        ];
        $page = new Page(new ComposedScreen('background', 'Background', 'Work done in the background', Space::Application, [new StubSection('messages')], true), $blocks, Period::OneHour, '', '', []);
        $context = ['page' => $page, 'path' => 'background', 'badges' => [], 'screens' => ['background']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('href="#jm-messages"', $expected);
        static::assertStringContainsString('class="jm-row--nested"', $expected);
        static::assertStringContainsString('1 row', $expected);
        foreach (['a string', new \ArrayObject(['id' => 'x', 'anchor' => 'x', 'nested' => true, 'muted' => true]), new \stdClass(), true, false, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['brief', 'anchor', 'outline', 'nested', 'card', 'row', 'block', 'section', 'page_title'], $global)));
        }
    }

    public function testABoxLinksToItsScreenAndItsSection(): void
    {
        $map = new Map([
            new MapBox('Requests', '1,284', path: 'requests', series: [1, 4, 2]),
            new MapBox('Messages', '42', [new Tag('3 failed', 'bad')], 'background', 'messages', 'bad'),
        ]);

        $html = $this->mapScreen(['requests', 'background'], Block::map($map));
        $boxes = (new Crawler($html))->filter('.jm-map .jm-box');

        static::assertSame(['a', 'a'], $boxes->each(static fn(Crawler $box): string => $box->nodeName()));
        static::assertSame(
            ['/host/page/requests?menu=3&period=1h', '/host/page/background?menu=3&period=1h#jm-messages'],
            $boxes->each(static fn(Crawler $box): string => (string) $box->attr('href')),
        );
        static::assertSame('Requests 1,284', $boxes->eq(0)->text());
        static::assertSame('Messages 3 failed 42', $boxes->eq(1)->text());
        static::assertSame(['jm-box__name', 'jm-box__value'], $boxes->eq(1)->filter('.jm-box__line')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-box__label', 'jm-box__tags'], $boxes->eq(1)->filter('.jm-box__name')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-box__label'], $boxes->eq(0)->filter('.jm-box__name')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['span', 'svg'], $boxes->eq(0)->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame(['span'], $boxes->eq(1)->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertCount(2, (new Crawler($html))->filter('.jm-map a'));
        static::assertCount(0, (new Crawler($html))->filter('.jm-box a, .jm-box p, .jm-box div, .jm-box ul, .jm-box li, .jm-box h2, .jm-box h3'));
        static::assertSame([], (new Crawler($html))->filter('.jm-box *')->reduce(static fn(Crawler $node): bool => !\in_array($node->nodeName(), ['span', 'svg', 'polyline'], true))->each(static fn(Crawler $node): string => $node->nodeName()));
    }

    public function testABoxWithoutAnAvailableScreenIsNotALink(): void
    {
        $map = new Map([
            new MapBox('Messages', '42', path: 'background', anchor: 'messages'),
            new MapBox('Requests', '1,284'),
        ]);

        $crawler = new Crawler($this->mapScreen(['requests'], Block::map($map)));
        $boxes = $crawler->filter('.jm-map .jm-box');

        static::assertSame(['div', 'div'], $boxes->each(static fn(Crawler $box): string => $box->nodeName()));
        static::assertCount(0, $crawler->filter('.jm-map a'));
        static::assertSame('Messages 42', $boxes->eq(0)->text());
    }

    public function testABoxAtZeroShowsItsZeroMuted(): void
    {
        $map = new Map([
            new MapBox('Messages', '0', path: 'background', anchor: 'messages'),
            new MapBox('Commands', '0'),
            new MapBox('Requests', '10'),
            new MapBox('Cache', '1,000'),
        ]);

        $boxes = (new Crawler($this->mapScreen(['background'], Block::map($map))))->filter('.jm-map .jm-box');

        static::assertSame(['jm-box jm-box--zero', 'jm-box jm-box--zero', 'jm-box', 'jm-box'], $boxes->each(static fn(Crawler $box): string => (string) $box->attr('class')));
        static::assertSame('Messages 0', $boxes->eq(0)->text());
        static::assertSame('0', $boxes->eq(0)->filter('.jm-box__value')->text());
        static::assertSame('/host/page/background?menu=3&period=1h#jm-messages', $boxes->eq(0)->attr('href'));
        static::assertCount(0, $boxes->filter('.jm-tag, svg'));
    }

    public function testAToneAlwaysComesWithATag(): void
    {
        $map = new Map([], outgoing: [
            new MapBox('SQL queries', '3,402', [new Tag('12 slow', 'warn'), new Tag('N+1', 'warn')], tone: 'warn'),
            new MapBox('Other sites and APIs', '84', [new Tag('2 no answer', 'bad'), new Tag('3 × 4xx', 'warn')], tone: 'bad'),
            new MapBox('Cache', '1,200', tone: 'warn'),
            new MapBox('Exceptions', '7', [new Tag('slow', 'warn')], tone: 'bad'),
        ]);

        $boxes = (new Crawler($this->mapScreen([], Block::map($map))))->filter('.jm-map .jm-box');

        static::assertSame(['jm-box jm-box--warn', 'jm-box jm-box--bad', 'jm-box', 'jm-box'], $boxes->each(static fn(Crawler $box): string => (string) $box->attr('class')));
        static::assertSame([['12 slow', 'N+1'], ['2 no answer', '3 × 4xx'], [], ['slow']], $boxes->each(static fn(Crawler $box): array => $box->filter('.jm-tag')->each(static fn(Crawler $tag): string => $tag->text())));
        static::assertSame(['jm-tag jm-tag--bad', 'jm-tag jm-tag--warn'], $boxes->eq(1)->filter('.jm-tag')->each(static fn(Crawler $tag): string => (string) $tag->attr('class')));
    }

    public function testAColumnWithoutContentIsNotRendered(): void
    {
        $box = new MapBox('SQL queries', '3,402');
        $titles = fn(Map $map): array => (new Crawler($this->mapScreen([], Block::map($map))))->filter('.jm-map > .jm-map__columns > .jm-map__column > h2')->each(static fn(Crawler $h2): string => $h2->text());
        $arrows = fn(Map $map): int => (new Crawler($this->mapScreen([], Block::map($map))))->filter('.jm-map > .jm-map__columns > svg.jm-map__arrow[aria-hidden="true"]')->count();

        $full = new Map([$box], [$box], new StackGlance(), [$box]);
        $sides = new Map([$box], outgoing: [$box]);
        $runsOn = new Map(runsOn: new StackGlance());
        $inside = new Map(inside: [$box]);

        static::assertSame(['What comes in', 'Your application', 'What it calls'], $titles($full));
        static::assertSame(2, $arrows($full));
        static::assertSame(['What comes in', 'What it calls'], $titles($sides));
        static::assertSame(1, $arrows($sides));
        static::assertSame([], $titles($runsOn));
        static::assertSame(0, $arrows($runsOn));
        static::assertSame([], $titles($inside));
        static::assertSame(['jm-runs'], (new Crawler($this->mapScreen([], Block::map($runsOn))))->filter('.jm-map__column--app')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame([], (new Crawler($this->mapScreen([], Block::map(new Map(outgoing: [$box])))))->filter('.jm-map h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertSame(['h2', 'ul'], (new Crawler($this->mapScreen([], Block::map($full))))->filter('.jm-map__column--incoming')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertCount(0, (new Crawler($this->mapScreen([], Block::map($full))))->filter('.jm-map__column > p, .jm-map .jm-split, .jm-map .jm-legend'));
        static::assertSame(['jm-map__column jm-map__column--incoming', 'svg', 'jm-map__column jm-map__column--app', 'svg', 'jm-map__column jm-map__column--outgoing'], (new Crawler($this->mapScreen([], Block::map($full))))->filter('.jm-map > .jm-map__columns')->children()->each(static fn(Crawler $child): string => $child->nodeName() === 'svg' ? 'svg' : (string) $child->attr('class')));
        static::assertCount(0, (new Crawler($this->mapScreen([], Block::map($runsOn))))->filter('.jm-map__boxes'));
    }

    public function testTheMiddleColumnReadsTheInsideBoxesThenRunsOn(): void
    {
        $map = new Map(
            inside: [new MapBox('Exceptions', '7', path: 'exceptions'), new MapBox('User requests', '140')],
            runsOn: new StackGlance([new ComponentCard('php', 'PHP', new Mark('ok', 'Healthy'), [new Vital('OPcache memory', '42 %')], '8.4.1')]),
        );

        $app = (new Crawler($this->mapScreen(['exceptions'], Block::map($map))))->filter('.jm-map__column--app');

        static::assertSame(['jm-map__boxes jm-map__boxes--inside', 'jm-runs'], $app->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-box', 'jm-box'], $app->filter('.jm-map__boxes--inside .jm-box')->each(static fn(Crawler $box): string => (string) $box->attr('class')));
        static::assertSame(['Exceptions 7', 'User requests 140'], $app->filter('.jm-map__boxes--inside .jm-box')->each(static fn(Crawler $box): string => $box->text()));
        static::assertSame('/host/page/exceptions?menu=3&period=1h', $app->filter('.jm-map__boxes--inside a.jm-box')->attr('href'));
    }

    public function testRunsOnShowsTheVersionAndTheVerdictOfEachCard(): void
    {
        $glance = new StackGlance([
            new ComponentCard('server', 'Server', new Mark('ok', 'Healthy'), [new Vital('Load', '0.42'), new Vital('Memory', '41 %'), new Vital('Disk', '48 %')], 'Ubuntu 24.04 LTS', 'stack/server'),
            new ComponentCard('php', 'PHP', new Mark('warn', 'Warning'), [new Vital('OPcache memory', '92 %')], '8.4.1', 'stack/php'),
            new ComponentCard('mysql.default', 'MySQL · default', new Mark('bad', 'Critical'), [new Vital('Connections', '98 %'), new Vital('Slow queries', '12')], path: 'stack/mysql', query: ['connection' => 'default']),
            new ComponentCard('redis', 'Redis', new Mark('ok', 'Healthy'), [new Vital('Memory', '12 %')]),
        ], more: '2 more connections');

        $crawler = new Crawler($this->mapScreen(['stack'], Block::map(new Map(runsOn: $glance))));
        $runs = $crawler->filter('.jm-runs');
        $lines = $runs->filter('.jm-runs__list > li > .jm-runs__line');

        static::assertSame('Runs on now', $runs->filter('.jm-runs__title')->text());
        static::assertSame(['strong', 'span'], $runs->filter('.jm-runs__title')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame('now', $runs->filter('.jm-runs__title > .jm-runs__now')->text());
        static::assertSame(
            ['Server Ubuntu 24.04 LTS Healthy', 'PHP 8.4.1 Warning', 'MySQL · default Critical', 'Redis Healthy'],
            $lines->each(static fn(Crawler $line): string => $line->text()),
        );
        static::assertSame(['a', 'a', 'a', 'span'], $lines->each(static fn(Crawler $line): string => $line->nodeName()));
        static::assertSame(['/host/page/stack/server?menu=3', '/host/page/stack/php?menu=3', '/host/page/stack/mysql?menu=3&connection=default'], $runs->filter('a.jm-runs__line')->each(static fn(Crawler $a): string => (string) $a->attr('href')));
        static::assertSame(['jm-mark jm-mark--ok', 'jm-mark jm-mark--warn', 'jm-mark jm-mark--bad', 'jm-mark jm-mark--ok'], $lines->filter('.jm-mark')->each(static fn(Crawler $mark): string => (string) $mark->attr('class')));
        static::assertSame(['MySQL · default', ''], [$lines->eq(2)->filter('.jm-runs__name')->text(), $lines->eq(2)->filter('.jm-runs__version')->text()]);
        static::assertSame(['jm-runs__name', 'jm-runs__version', 'jm-mark jm-mark--ok'], $lines->eq(0)->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertStringNotContainsString('98', $runs->html());
        static::assertSame('2 more connections', $runs->filter('.jm-runs__more')->text());
        static::assertCount(0, $crawler->filter('.jm-runs__line p, .jm-runs__line div, .jm-runs__line a'));

        $gone = new Crawler($this->mapScreen([], Block::map(new Map(runsOn: $glance))));

        static::assertCount(0, $gone->filter('.jm-runs a'));
        static::assertCount(4, $gone->filter('.jm-runs__line'));
    }

    public function testRunsOnShowsTheReasonOfACardThatCouldNotBeRead(): void
    {
        $glance = new StackGlance([
            new ComponentCard('mysql', 'MySQL', new Mark('unknown', 'Unknown'), [new Vital('Connections', '98 %')], '8.0.36', 'stack/mysql', reason: 'Connection refused'),
            new ComponentCard('symfony', 'Symfony', new Mark('unknown', 'Unknown'), [new Vital('Environment', 'prod'), new Vital('Debug', 'off')], '7.4.0', 'stack/symfony', reading: true),
            new ComponentCard('redis', 'Redis', new Mark('unknown', 'Unknown'), reading: true),
            new ComponentCard('frankenphp', 'FrankenPHP', new Mark('ok', 'Healthy'), version: '1.2'),
        ]);

        $lines = (new Crawler($this->mapScreen(['stack'], Block::map(new Map(runsOn: $glance)))))->filter('.jm-runs__line');

        static::assertSame(['8.0.36', '7.4.0', '', '1.2'], $lines->filter('.jm-runs__version')->each(static fn(Crawler $version): string => $version->text()));
        static::assertSame(['Connection refused', 'Reading…', 'Reading…', null], $lines->each(static fn(Crawler $line): ?string => $line->filter('.jm-runs__reason')->count() > 0 ? $line->filter('.jm-runs__reason')->text() : null));
        static::assertSame(['jm-runs__name', 'jm-runs__version', 'jm-mark jm-mark--unknown', 'jm-runs__reason'], $lines->eq(0)->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
    }

    public function testANoticeWithoutACardTakesThePlaceOfTheRunsOnLines(): void
    {
        $notice = new Notice('bad', 'The stack could not be read', 'Cannot reach redis://cache:6379: Connection refused');

        $runs = (new Crawler($this->mapScreen(['stack'], Block::map(new Map(runsOn: new StackGlance(notice: $notice))))))->filter('.jm-runs');

        static::assertSame(['p', 'div'], $runs->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame('Error The stack could not be read', $runs->filter('.jm-notice__title')->text());
        static::assertSame('Cannot reach redis://cache:6379: Connection refused', $runs->filter('.jm-notice__text')->text());
        static::assertCount(0, $runs->filter('.jm-runs__list, .jm-runs__more, .jm-runs__empty'));
    }

    public function testANoticeThatComesWithCardsShowsAboveTheirLines(): void
    {
        $card = new ComponentCard('php', 'PHP', new Mark('ok', 'Healthy'), [new Vital('OPcache memory', '42 %')], '8.4.1', 'stack/php');
        $notice = new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown.');

        $runs = (new Crawler($this->mapScreen(['stack'], Block::map(new Map(runsOn: new StackGlance([$card], notice: $notice, more: '1 more connection'))))))->filter('.jm-runs');

        static::assertSame(['p', 'div', 'ul', 'p'], $runs->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame('Warning The live stack needs a working cache', $runs->filter('.jm-notice__title')->text());
        static::assertCount(1, $runs->filter('.jm-notice + .jm-runs__list'));
        static::assertSame(['PHP'], $runs->filter('.jm-runs__list .jm-runs__name')->each(static fn(Crawler $name): string => $name->text()));
        static::assertSame('1 more connection', $runs->filter('.jm-runs__list + .jm-runs__more')->text());
        static::assertCount(0, $runs->filter('.jm-runs__empty'));
    }

    public function testCardsWithoutANoticeShowOnlyTheirLines(): void
    {
        $card = new ComponentCard('php', 'PHP', new Mark('ok', 'Healthy'), [new Vital('OPcache memory', '42 %')], '8.4.1', 'stack/php');

        $runs = (new Crawler($this->mapScreen(['stack'], Block::map(new Map(runsOn: new StackGlance([$card]))))))->filter('.jm-runs');

        static::assertSame(['p', 'ul'], $runs->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame(['PHP'], $runs->filter('.jm-runs__name')->each(static fn(Crawler $name): string => $name->text()));
        static::assertCount(0, $runs->filter('.jm-notice, .jm-runs__more, .jm-runs__empty'));

        $empty = (new Crawler($this->mapScreen(['stack'], Block::map(new Map(runsOn: new StackGlance())))))->filter('.jm-runs');

        static::assertSame('No component of the stack is read.', $empty->filter('.jm-runs__empty')->text());
        static::assertCount(0, $empty->filter('.jm-runs__list, .jm-notice'));
    }

    public function testAPlaceWithoutItsScreenIsLeftOut(): void
    {
        $places = new Places([
            new Place('Overview', '', 'This page. What needs a look comes first.', 'Is everything fine?'),
            new Place('Application', 'requests', 'Requests, SQL queries, cache, outgoing HTTP, exceptions, users, background work.', 'What is slow, and why?'),
            new Place('Stack', 'stack', 'The server, PHP, Symfony, the web server, the databases and Redis.', 'Are the servers healthy right now?'),
        ]);

        $crawler = new Crawler($this->mapScreen(['overview', 'requests'], Block::places($places)));
        $panel = $crawler->filter('section.jm-panel.jm-places[aria-label="What you will find here"]');
        $rows = $panel->filter('.jm-places__list > li.jm-place');

        static::assertSame('What you will find here', $panel->filter('.jm-panel__header > h2.jm-panel__title')->text());
        static::assertSame(['Overview This page. What needs a look comes first. Is everything fine?', 'Application Requests, SQL queries, cache, outgoing HTTP, exceptions, users, background work. What is slow, and why?'], $rows->each(static fn(Crawler $row): string => $row->text()));
        static::assertSame(['/host/page/?menu=3&period=1h', '/host/page/requests?menu=3&period=1h'], $rows->filter('a.jm-place__label')->each(static fn(Crawler $a): string => (string) $a->attr('href')));
        static::assertSame(['Is everything fine?', 'What is slow, and why?'], $rows->filter('.jm-place__question')->each(static fn(Crawler $span): string => $span->text()));
        static::assertCount(0, $rows->filter('p, div'));
        static::assertStringNotContainsString('Are the servers healthy', $crawler->html());
    }

    public function testTheChecksEndWithTheirList(): void
    {
        $line = new CheckLine('requests.server_errors', new Mark('bad', 'Critical'), '3 requests ended in a server error', 'Each one showed an error page.', 'Requests', 'requests', action: 'Open Exceptions.');

        $checks = (new Crawler($this->screen(Block::checks(new CheckList([$line], title: 'Worth a look')))))->filter('section.jm-checks');

        static::assertSame(['div', 'ul'], $checks->children()->each(static fn(Crawler $child): string => $child->nodeName()));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfTheMapOrThePlaces(): void
    {
        $glance = new StackGlance([
            new ComponentCard('php', 'PHP', new Mark('warn', 'Warning'), [new Vital('OPcache memory', '92 %')], '8.4.1', 'stack/php'),
            new ComponentCard('redis', 'Redis', new Mark('ok', 'Healthy'), [new Vital('Memory', '12 %')], reason: 'Connection refused'),
        ], more: '1 more connection');
        $map = new Map(
            [new MapBox('Requests', '1,284', [new Tag('3 × 5xx', 'bad')], 'requests', null, 'bad', [1, 4, 2]), new MapBox('Messages', '0', path: 'background', anchor: 'messages')],
            [new MapBox('Exceptions', '7', path: 'exceptions')],
            $glance,
            [new MapBox('SQL queries', '3,402', [new Tag('N+1', 'warn')], 'queries', null, 'warn')],
        );
        $places = new Places([new Place('Overview', '', 'This page.', 'Is everything fine?'), new Place('Application', 'requests', 'Requests.', 'What is slow?')]);
        $checks = new CheckList([new CheckLine('requests.server_errors', new Mark('bad', 'Critical'), 'Sentence', 'Why.', 'Requests', 'requests', action: 'What.')], title: 'Worth a look');
        $notice = Block::map(new Map(runsOn: new StackGlance([], notice: new Notice('bad', 'The stack could not be read', 'Refused.'))));
        $page = new Page(new StubBlockScreen('overview'), [Block::checks($checks), Block::map($map), $notice, Block::places($places)], Period::OneHour, '', '', []);
        $context = ['page' => $page, 'path' => 'overview', 'badges' => [], 'screens' => ['overview', 'requests', 'background', 'stack']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('/host/page/background?menu=3&amp;period=1h#jm-messages', $expected);
        static::assertStringContainsString('/host/page/stack/php?menu=3', $expected);
        static::assertStringContainsString('jm-box--zero', $expected);
        static::assertStringContainsString('jm-sparkline', $expected);
        static::assertStringNotContainsString('/host/page/exceptions', $expected);
        foreach (['a string', ['overview', 'requests', 'exceptions', 'queries'], new \ArrayObject(['id' => 'x', 'path' => 'exceptions', 'label' => 'x', 'value' => null, 'tags' => [], 'cards' => [], 'notice' => null]), new \stdClass(), true, false, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['map', 'map_view', 'ms', 'vitals', 'vital', 'box', 'boxes', 'places', 'place', 'card', 'line', 'notice', 'glance', 'runs', 'column', 'columns', 'heads', 'split', 'cell', 'words', 'average', 'small', 'href', 'link', 'query', 'period_query', 'shown', 'list', 'section', 'page_title', 'screens', 'segments', 'tone', 'mark'], $global)));
        }
    }

    public function testTheMapAndThePlacesAreEscapedAndWriteNoStyleAttribute(): void
    {
        $h = self::HOSTILE;
        $map = new Map(
            [new MapBox($h, $h, [new Tag($h, 'bad')], 'requests', $h, 'bad', [1, 2]), new MapBox($h, '0', path: 'requests')],
            [new MapBox($h, $h)],
            new StackGlance([new ComponentCard($h, $h, new Mark('warn', $h), [new Vital($h, $h), new Vital($h, $h)], $h, 'stack/php', query: [$h => $h]), new ComponentCard($h, $h, new Mark('bad', $h), reason: $h)], more: $h),
            [new MapBox($h, $h)],
        );

        foreach ([
            $this->mapScreen(['requests', 'stack'], Block::map($map), Block::places(new Places([new Place($h, 'requests', $h, $h)])), Block::checks(new CheckList([new CheckLine($h, new Mark('bad', $h), $h, $h, $h)]))),
            $this->mapScreen(['stack'], Block::map(new Map(runsOn: new StackGlance(notice: new Notice('warn', $h, $h))))),
        ] as $html) {
            static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
            static::assertStringNotContainsString('<b>', $html);
            static::assertStringNotContainsString('&"x', $html);
            static::assertDoesNotMatchRegularExpression('/\sstyle=/', $html);
        }
    }

    public function testAStatusThatOpensThePageIsItsOnlyTitle(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview'], Block::status(new Status('Overview', new Mark('ok', 'Answers normally'))), Block::unavailable(Block::TABLE, BlockState::NoConnection)));

        static::assertSame(['Overview'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(0, $crawler->filter('.jm-heading'));
        static::assertSame('Overview', $crawler->filter('.jm-screen > .jm-status > h1.jm-heading__title')->text());
        static::assertSame('Answers normally', $crawler->filter('.jm-status__pill.jm-status__pill--ok')->text());
        static::assertSame('true', $crawler->filter('.jm-status__pill > .jm-status__dot')->attr('aria-hidden'));
        static::assertSame('', $crawler->filter('.jm-status__dot')->text());
    }

    public function testAStatusWithoutMarkShowsItsTitleAlone(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview'], Block::status(new Status('Overview'))));

        static::assertSame('Overview', $crawler->filter('h1')->text());
        static::assertCount(0, $crawler->filter('.jm-status__pill'));
    }

    public function testEachToneOfTheStatusCarriesItsWord(): void
    {
        foreach (['ok' => 'Answers normally', 'bad' => '12 server errors', 'warn' => 'Slow', 'unknown' => 'No data yet'] as $tone => $word) {
            $crawler = new Crawler($this->mapScreen(['overview'], Block::status(new Status('Overview', new Mark($tone, $word)))));

            static::assertSame($word, $crawler->filter('.jm-status__pill--' . $tone)->text(), $tone);
        }
    }

    public function testAStatusThatDoesNotOpenThePageIsASecondLevelHeading(): void
    {
        $status = Block::status(new Status('Overview', new Mark('ok', 'Answers normally')));
        $crawler = new Crawler($this->mapScreen(['overview'], Block::notice(new Notice('info', 'Note')), $status));

        static::assertSame(['Overview'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('Overview', $crawler->filter('.jm-heading > h1')->text());
        static::assertSame('Overview', $crawler->filter('.jm-status > h2.jm-heading__title')->text());

        $section = new Crawler($this->composed(Block::section(new Section('commands', 'Commands', 'Runs of bin/console.', [$status]))));

        static::assertSame(['Background'], $section->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('Overview', $section->filter('section#jm-commands .jm-status > h2')->text());
    }

    public function testAnAlertLinksToItsScreenWhenItIsAvailable(): void
    {
        $alerts = Block::alerts(new Alerts([
            new Alert('requests.server_errors', new Mark('bad', 'Critical'), '12 server errors', 'Requests', 'requests', ['period' => '6h']),
            new Alert('stack.redis.memory', new Mark('warn', 'Warning'), 'Memory is nearly full', 'Redis', 'stack/redis', ['instance' => 'cache']),
        ]));
        $crawler = new Crawler($this->mapScreen(['requests', 'stack'], $alerts));
        $cards = $crawler->filter('.jm-alerts .jm-alert');

        static::assertSame('Worth a look', $crawler->filter('section.jm-alerts')->attr('aria-label'));
        static::assertSame('Worth a look', $crawler->filter('section.jm-alerts > h2.jm-alerts__title')->text());
        static::assertSame(['a', 'a'], $cards->each(static fn(Crawler $card): string => $card->nodeName()));
        static::assertSame(['/host/page/requests?menu=3&period=6h', '/host/page/stack/redis?menu=3&instance=cache'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('href')));
        static::assertSame(['requests.server_errors', 'stack.redis.memory'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('data-jm-check')));
        static::assertSame(['bad', 'warn'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('data-jm-severity')));
        static::assertSame(['jm-alert jm-alert--bad', 'jm-alert jm-alert--warn'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('class')));
        static::assertSame('Critical Requests → 12 server errors', $cards->eq(0)->text());
        static::assertSame('Critical', $cards->eq(0)->filter('.jm-alert__top > .jm-mark.jm-mark--bad')->text());
        static::assertSame('12 server errors', $cards->eq(0)->filter('.jm-alert__title')->text());
        static::assertSame(['true', 'true'], $crawler->filter('.jm-alert__where > span')->each(static fn(Crawler $arrow): string => (string) $arrow->attr('aria-hidden')));
        static::assertSame([], $crawler->filter('.jm-alert *')->reduce(static fn(Crawler $node): bool => $node->nodeName() !== 'span')->each(static fn(Crawler $node): string => $node->nodeName()));
    }

    public function testAnAlertWhoseScreenIsMissingKeepsItsTextWithoutLink(): void
    {
        $alerts = Block::alerts(new Alerts([
            new Alert('messages.failed', new Mark('bad', 'Critical'), '3 messages failed', 'Background', 'background', ['period' => '1h']),
            new Alert('stack.php.opcache', new Mark('warn', 'Warning'), 'OPcache is nearly full', 'PHP'),
        ]));
        $crawler = new Crawler($this->mapScreen(['requests'], $alerts));
        $cards = $crawler->filter('.jm-alerts .jm-alert');

        static::assertSame(['div', 'div'], $cards->each(static fn(Crawler $card): string => $card->nodeName()));
        static::assertCount(0, $crawler->filter('.jm-alerts a'));
        static::assertCount(0, $crawler->filter('.jm-alert__where > span'));
        static::assertSame('Critical Background 3 messages failed', $cards->eq(0)->text());
        static::assertSame(['messages.failed', 'stack.php.opcache'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('data-jm-check')));
    }

    public function testAnEmptyListOfAlertsRendersNothing(): void
    {
        $html = $this->mapScreen(['requests'], Block::alerts(new Alerts([])));

        static::assertStringNotContainsString('jm-alert', $html);
        static::assertStringNotContainsString('Worth a look', $html);
    }

    public function testTheStatusAndTheAlertsAreEscapedAndWriteNoStyleAttribute(): void
    {
        $h = self::HOSTILE;
        $html = $this->mapScreen(
            ['requests'],
            Block::status(new Status($h, new Mark('bad', $h))),
            Block::alerts(new Alerts([new Alert($h, new Mark('warn', $h), $h, $h, 'requests', [$h => $h]), new Alert($h, new Mark('bad', $h), $h, $h)])),
        );

        static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        static::assertDoesNotMatchRegularExpression('/\sstyle=/', $html);
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfTheStatusOrTheAlerts(): void
    {
        $blocks = [
            Block::status(new Status('Overview', new Mark('bad', '12 server errors'))),
            Block::alerts(new Alerts([
                new Alert('requests.server_errors', new Mark('bad', 'Critical'), '12 server errors', 'Requests', 'requests', ['period' => '1h']),
                new Alert('cache.low_hit_rate', new Mark('warn', 'Warning'), 'Low cache hit rate', 'Cache & HTTP', 'cache-http', ['period' => '1h']),
            ])),
        ];
        $page = new Page(new StubBlockScreen('overview'), $blocks, Period::OneHour, '', '', []);
        $context = ['page' => $page, 'path' => 'overview', 'badges' => [], 'screens' => ['overview', 'requests']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('/host/page/requests?menu=3&amp;period=1h', $expected);
        static::assertStringNotContainsString('/host/page/cache-http', $expected);
        foreach (['a string', ['overview', 'requests', 'cache-http'], new \ArrayObject(['title' => 'x', 'mark' => null, 'alerts' => [], 'path' => 'cache-http', 'query' => []]), new \stdClass(), true, false, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['status', 'status_view', 'alerts', 'alert', 'alert_list', 'linked', 'heading', 'map', 'box', 'mark', 'section', 'page_title', 'screens'], $global)));
        }
    }

    public function testTilesThatOpenThePageNameItWithTheLabelOfOneTile(): void
    {
        $crawler = new Crawler($this->tilesPage([Block::tiles(self::requestTiles()), Block::table(self::slimTable())]));

        static::assertSame(['Requests'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(0, $crawler->filter('.jm-heading'));
        static::assertSame('Requests', $crawler->filter('.jm-screen > section.jm-tiles[aria-label="Summary"] > .jm-tile--series h1.jm-tile__label')->text());
        static::assertCount(0, $crawler->filter('.jm-tiles h2'));
        static::assertSame(['Average', 'Server errors', 'Slow requests', 'Failed'], $crawler->filter('.jm-tiles span.jm-tile__label')->each(static fn(Crawler $label): string => $label->text()));
    }

    public function testTilesThatDoNotOpenThePageLeaveItsTitleAndNameNothing(): void
    {
        $notice = Block::notice(new Notice('info', 'Note'));
        $crawler = new Crawler($this->tilesPage([$notice, Block::tiles(self::requestTiles()), Block::table(self::slimTable())]));

        static::assertSame(['Stub'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('Stub heading, last hour.', $crawler->filter('.jm-heading > .jm-heading__text')->text());
        static::assertSame('Requests', $crawler->filter('.jm-tiles h2.jm-tile__label')->text());

        $unnamed = new Crawler($this->tilesPage([Block::tiles([new Tile('Average', '7 ms'), new Tile('p95', '12 ms')]), Block::table(self::slimTable())]));

        static::assertSame(['Stub'], $unnamed->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(0, $unnamed->filter('.jm-tiles h1, .jm-tiles h2'));

        $twice = new Crawler($this->tilesPage([Block::tiles([new Tile('Requests', '12', namesPage: true), new Tile('Runs', '3', namesPage: true)])]));

        static::assertSame(['Requests'], $twice->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('Runs', $twice->filter('.jm-tiles h2.jm-tile__label')->text());
    }

    public function testATileShowsItsLabelItsValueItsTagAndItsCurve(): void
    {
        $tiles = (new Crawler($this->tilesPage([Block::tiles(self::requestTiles()), Block::table(self::slimTable())])))->filter('.jm-tiles > .jm-tile');

        static::assertSame(
            ['jm-tile jm-tile--series', 'jm-tile', 'jm-tile jm-tile--bad', 'jm-tile jm-tile--zero', 'jm-tile jm-tile--warn'],
            $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')),
        );
        static::assertSame(['Requests 1,284', 'Average 7 ms', 'Server errors 12 Critical', 'Slow requests 0', 'Failed 3 Warning'], $tiles->each(static fn(Crawler $tile): string => $tile->text()));
        static::assertSame([null, 'The mean response time.', 'Responses with a 5xx status.', '1 s or more.', null], $tiles->each(static fn(Crawler $tile): ?string => $tile->attr('title')));
        static::assertSame(['div', 'svg'], $tiles->eq(0)->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame('img', $tiles->eq(0)->filter('svg.jm-sparkline')->attr('role'));
        static::assertCount(1, $tiles->filter('svg'));
        static::assertSame(['jm-tile__value', 'jm-tag jm-tag--bad'], $tiles->eq(2)->filter('.jm-tile__line')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame('Warning', $tiles->eq(4)->filter('.jm-tag.jm-tag--warn')->text());
        static::assertCount(2, $tiles->filter('.jm-tag'));
    }

    public function testATileWithATagAndASortLeadsToTheTableSortedThatWay(): void
    {
        $crawler = new Crawler($this->tilesPage([Block::tiles(self::requestTiles()), Block::table(self::slimTable())]));
        $tiles = $crawler->filter('.jm-tiles > .jm-tile');

        static::assertSame(['div', 'div', 'a', 'div', 'div'], $tiles->each(static fn(Crawler $tile): string => $tile->nodeName()));
        static::assertSame('/host/page/stub?menu=3&period=1h&sort=problems&dir=desc#jm-routes-wrap', $tiles->eq(2)->attr('href'));
        static::assertCount(1, $crawler->filter('#jm-routes-wrap'));
        static::assertCount(0, $crawler->filter('.jm-tile a, .jm-tile h1 a'));
    }

    public function testWithoutPeriodATileLeadsToThePageLikeTheSortLinksOfTheTable(): void
    {
        $crawler = new Crawler($this->tilesPage([Block::tiles([new Tile('Server errors', '12', tag: new Tag('Critical', 'bad'), sort: 'problems')]), Block::table(self::slimTable())], null));

        static::assertSame('/host/page/stub?menu=3', $crawler->filter('#jm-routes-wrap a.jm-sort')->attr('href'));
        static::assertSame('/host/page/stub?menu=3#jm-routes-wrap', $crawler->filter('a.jm-tile')->attr('href'));
    }

    public function testATileLeadsToTheFirstTableThatIsReady(): void
    {
        $linked = new Tile('Server errors', '12', tag: new Tag('Critical', 'bad'), sort: 'problems');
        $crawler = new Crawler($this->tilesPage([Block::tiles([$linked]), Block::unavailable(Block::TABLE, BlockState::Error), Block::table(self::slimTable())]));

        static::assertSame('/host/page/stub?menu=3&period=1h&sort=problems&dir=desc#jm-routes-wrap', $crawler->filter('a.jm-tile')->attr('href'));

        $none = new Crawler($this->tilesPage([Block::tiles([$linked]), Block::unavailable(Block::TABLE, BlockState::Empty, 'Nothing yet')]));

        static::assertSame('/host/page/stub?menu=3&period=1h&sort=problems&dir=desc', $none->filter('a.jm-tile')->attr('href'));
    }

    public function testATileLeadsToThePathOfThePageRatherThanToTheIdOfItsScreen(): void
    {
        $page = new Page(new StubScreen(), [Block::tiles([new Tile('Server errors', '12', tag: new Tag('Critical', 'bad'), sort: 'problems')])], Period::OneHour, 'count', 'desc', (new StubScreen())->sorts());
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub/mirror', 'badges' => [], 'screens' => ['stub']]));

        static::assertSame('/host/page/stub/mirror?menu=3&period=1h&sort=problems&dir=desc', $crawler->filter('a.jm-tile')->attr('href'));
    }

    public function testOnlyAValueOfZeroIsMuted(): void
    {
        $tiles = (new Crawler($this->tilesPage([Block::tiles([new Tile('Errors', '0'), new Tile('Average', '0 ms'), new Tile('p95', '0.4 s'), new Tile('Slow', '00')])])))->filter('.jm-tile');

        static::assertSame(['jm-tile jm-tile--zero', 'jm-tile', 'jm-tile', 'jm-tile'], $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));
    }

    public function testATileWithASortButNoTagIsNotALink(): void
    {
        foreach ([null, Period::OneHour] as $period) {
            $crawler = new Crawler($this->tilesPage([Block::tiles([new Tile('Slow requests', '0', sort: 'problems')]), Block::table(self::slimTable())], $period));

            static::assertSame('div', $crawler->filter('.jm-tile')->nodeName());
            static::assertNull($crawler->filter('.jm-tile')->attr('href'));
        }
    }

    public function testATileWithATagButNoSortIsNotALink(): void
    {
        foreach ([null, Period::OneHour] as $period) {
            $crawler = new Crawler($this->tilesPage([Block::tiles([new Tile('Failed', '3', tag: new Tag('Warning', 'warn'))]), Block::table(self::slimTable())], $period));

            static::assertSame('div', $crawler->filter('.jm-tile')->nodeName());
            static::assertNull($crawler->filter('.jm-tile')->attr('href'));
        }
    }

    public function testATileThatNamesATableLeadsToItsAnchorKeepingTheSortOfThePageOrItsOwn(): void
    {
        $blocks = [Block::tiles([
            new Tile('Repeated queries', '2', tag: new Tag('Warning', 'warn'), table: 'nplus1'),
            new Tile('Slow queries', '3', tag: new Tag('Warning', 'warn'), sort: 'problems', table: 'nplus1'),
        ]), Block::table(self::slimTable()), Block::table(self::repeatedTable())];

        $tiles = (new Crawler($this->tilesPage($blocks)))->filter('.jm-tiles > .jm-tile');

        static::assertSame(['a', 'a'], $tiles->each(static fn(Crawler $tile): string => $tile->nodeName()));
        static::assertSame(
            ['/host/page/stub?menu=3&period=1h&sort=count&dir=desc#jm-nplus1-wrap', '/host/page/stub?menu=3&period=1h&sort=problems&dir=desc#jm-nplus1-wrap'],
            $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('href')),
        );
        static::assertSame(['jm-tile jm-tile--warn', 'jm-tile jm-tile--warn'], $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));

        $ascending = new Page(new StubScreen(), $blocks, Period::SixHours, 'avg', 'asc', (new StubScreen())->sorts());
        $tile = (new Crawler($this->render('_screen.html.twig', ['page' => $ascending, 'path' => 'stub/mirror', 'badges' => [], 'screens' => ['stub']])))->filter('.jm-tile')->first();

        static::assertSame('/host/page/stub/mirror?menu=3&period=6h&sort=avg&dir=asc#jm-nplus1-wrap', $tile->attr('href'));

        $withoutPeriod = (new Crawler($this->tilesPage($blocks, null)))->filter('.jm-tiles > .jm-tile');

        static::assertSame(['/host/page/stub?menu=3#jm-nplus1-wrap', '/host/page/stub?menu=3#jm-nplus1-wrap'], $withoutPeriod->each(static fn(Crawler $tile): string => (string) $tile->attr('href')));
    }

    public function testALinkToATableOfThePageKeepsTheChosenConnection(): void
    {
        $blocks = [
            Block::tiles([new Tile('Repeated queries', '2', tag: new Tag('Warning', 'warn'), table: 'nplus1')]),
            Block::table(self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1')])),
            Block::table(self::repeatedTable()),
        ];
        $page = new Page(new StubScreen(), $blocks, Period::OneHour, 'count', 'desc', (new StubScreen())->sorts(), ['connection' => 'cache']);
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'badges' => [], 'screens' => ['stub']]));

        static::assertSame('/host/page/stub?menu=3&period=1h&sort=count&dir=desc&connection=cache#jm-nplus1-wrap', $crawler->filter('a.jm-tile')->attr('href'));
        static::assertSame('/host/page/stub?menu=3&period=1h&sort=count&dir=desc&connection=cache#jm-nplus1-wrap', $crawler->filter('#jm-stubs-wrap a.jm-tag')->attr('href'));
    }

    public function testALinkToATableOfAPageWithoutSortKeepsOnlyThePeriod(): void
    {
        $blocks = [
            Block::tiles([new Tile('Repeated queries', '2', tag: new Tag('Warning', 'warn'), table: 'nplus1')]),
            Block::table(self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1')])),
            Block::table(self::repeatedTable()),
        ];
        $page = new Page(new StubScreen(), $blocks, Period::SixHours, '', '', []);
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'badges' => [], 'screens' => ['stub']]));

        static::assertSame('/host/page/stub?menu=3&period=6h#jm-nplus1-wrap', $crawler->filter('a.jm-tile')->attr('href'));
        static::assertSame('/host/page/stub?menu=3&period=6h#jm-nplus1-wrap', $crawler->filter('#jm-stubs-wrap a.jm-tag')->attr('href'));
    }

    public function testALinkToATitledTableArrivesOnItsPanelSoThatItsTitleShows(): void
    {
        $titled = self::repeatedTable();
        $page = new Page(new StubScreen(), [Block::table(self::slimTable()), Block::table($titled)], Period::OneHour, 'count', 'desc', (new StubScreen())->sorts());
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'badges' => [], 'screens' => ['stub']]));

        $panel = $crawler->filter('#jm-nplus1-wrap');
        static::assertSame(['section', 'jm-panel', 'jm-nplus1-title'], [$panel->nodeName(), $panel->attr('class'), $panel->attr('aria-labelledby')]);
        static::assertSame('Repeated queries', $panel->filter('.jm-panel__header > h2')->text());
        static::assertSame(['jm-nplus1-scroll', 'region', 'jm-nplus1-title'], [$panel->filter('.jm-table-wrap')->attr('id'), $panel->filter('.jm-table-wrap')->attr('role'), $panel->filter('.jm-table-wrap')->attr('aria-labelledby')]);

        $untitled = $crawler->filter('#jm-routes-wrap');
        static::assertSame(['div', 'jm-table-wrap'], [$untitled->nodeName(), $untitled->attr('class')]);
        static::assertNull($untitled->closest('.jm-panel')?->attr('id'));

        $inSection = new Crawler($this->composed(Block::section(new Section('commands', 'Commands', 'Console commands.', [Block::table($titled)]))));
        static::assertSame(['div', 'jm-table-wrap'], [$inSection->filter('#jm-nplus1-wrap')->nodeName(), $inSection->filter('#jm-nplus1-wrap')->attr('class')]);
        static::assertNull($inSection->filter('.jm-panel')->attr('id'));
        static::assertCount(1, $inSection->filter('[id$="-wrap"]'));
        static::assertCount(2, $crawler->filter('.jm-table-wrap[id]'));
    }

    public function testATileThatNamesATableMissingFromThePageIsNotALink(): void
    {
        $tiles = Block::tiles([
            new Tile('Repeated queries', '2', tag: new Tag('Warning', 'warn'), table: 'nplus1'),
            new Tile('Slow queries', '3', tag: new Tag('Warning', 'warn'), sort: 'problems', table: 'nplus1'),
        ]);

        foreach ([[], [Block::unavailable(Block::TABLE, BlockState::Error)], [Block::unavailable(Block::TABLE, BlockState::Empty, 'Nothing yet')]] as $others) {
            $crawler = new Crawler($this->tilesPage([$tiles, Block::table(self::slimTable()), ...$others]));

            static::assertSame(['div', 'div'], $crawler->filter('.jm-tiles > .jm-tile')->each(static fn(Crawler $tile): string => $tile->nodeName()));
            static::assertCount(0, $crawler->filter('.jm-tiles [href]'));
        }

        $untagged = new Crawler($this->tilesPage([Block::tiles([new Tile('Repeated queries', '0', table: 'nplus1')]), Block::table(self::repeatedTable())]));

        static::assertSame('div', $untagged->filter('.jm-tile')->nodeName());
    }

    public function testATagThatNamesATableOfThePageLeadsToItsAnchorKeepingThePeriodAndTheSort(): void
    {
        $table = self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1'), new Tag('slow', 'warn', table: 'missing')]);
        $page = new Page(new StubScreen(), [Block::table($table), Block::table(self::repeatedTable())], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
        $cell = (new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub/mirror', 'badges' => [], 'screens' => ['stub']])))->filter('#jm-stubs-wrap td.jm-col-problems');

        static::assertSame(['a', 'span'], $cell->children()->each(static fn(Crawler $tag): string => $tag->nodeName()));
        static::assertSame('/host/page/stub/mirror?menu=3&period=1h&sort=name&dir=asc#jm-nplus1-wrap', $cell->filter('a')->attr('href'));
        static::assertSame(['jm-tag jm-tag--warn', 'jm-tag jm-tag--warn'], $cell->children()->each(static fn(Crawler $tag): string => (string) $tag->attr('class')));
        static::assertSame('N+1 slow', $cell->text());

        $withoutPeriod = new Page(new StubBlockScreen('stack'), [Block::table($table), Block::table(self::repeatedTable())], null, '', '', [], ['connection' => 'cache']);
        $bare = (new Crawler($this->render('_screen.html.twig', ['page' => $withoutPeriod, 'path' => 'stack', 'badges' => []])))->filter('#jm-stubs-wrap td.jm-col-problems a');

        static::assertSame('/host/page/stack?menu=3&connection=cache#jm-nplus1-wrap', $bare->attr('href'));

        foreach ([[], [Block::unavailable(Block::TABLE, BlockState::Error)]] as $others) {
            $missing = new Page(new StubScreen(), [Block::table($table), ...$others], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
            $spans = (new Crawler($this->render('_screen.html.twig', ['page' => $missing, 'path' => 'stub', 'badges' => [], 'screens' => ['stub']])))->filter('td.jm-col-problems');

            static::assertSame(['span', 'span'], $spans->children()->each(static fn(Crawler $tag): string => $tag->nodeName()));
        }
    }

    public function testATagThatNamesATableInAnotherSectionKeepsTheSortOfThePage(): void
    {
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', Space::Application, [new StubSection('commands')]);
        $page = new Page($screen, [
            Block::section(new Section('commands', 'Commands', 'Console commands.', [Block::table(self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1')]))], 'runs', 'asc', ['runs' => 'desc'])),
            Block::section(new Section('messages', 'Messages', 'Messenger messages.', [Block::table(self::repeatedTable())])),
        ], Period::OneHour, 'commands.runs', 'asc', []);
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'background', 'badges' => [], 'screens' => ['background']]));

        static::assertSame('/host/page/background?menu=3&period=1h&sort=commands.runs&dir=asc#jm-nplus1-wrap', $crawler->filter('#jm-stubs-wrap a.jm-tag')->attr('href'));
        static::assertCount(1, $crawler->filter('#jm-messages #jm-nplus1-wrap'));
    }

    public function testATagThatNamesATableOfAnotherScreenLeadsToItsAnchorOnlyWhenTheScreenIsAvailable(): void
    {
        $table = self::taggedTable([new Tag('N+1', 'warn', 'queries', 'nplus1'), new Tag('12 × 5xx', 'bad', 'exceptions')]);
        $page = new Page(new StubScreen(), [Block::table($table)], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
        $cell = (new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'badges' => [], 'screens' => ['stub', 'queries', 'exceptions']])))->filter('td.jm-col-problems');

        static::assertSame(['/host/page/queries?menu=3&period=1h#jm-nplus1-wrap', '/host/page/exceptions?menu=3&period=1h'], $cell->filter('a')->each(static fn(Crawler $a): string => (string) $a->attr('href')));

        $unavailable = (new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'badges' => [], 'screens' => ['stub', 'exceptions']])))->filter('td.jm-col-problems');

        static::assertSame(['span', 'a'], $unavailable->children()->each(static fn(Crawler $tag): string => $tag->nodeName()));
        static::assertSame('jm-tag jm-tag--warn', $unavailable->filter('span')->attr('class'));
    }

    public function testATitledTableCanLeaveOutItsCountAndKeepItsTitle(): void
    {
        $table = self::repeatedTable();
        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]));
        $panel = $crawler->filter('.jm-panel');

        static::assertSame(['section', 'jm-nplus1-title'], [$panel->nodeName(), $panel->attr('aria-labelledby')]);
        static::assertSame(['h2'], $panel->filter('.jm-panel__header')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame('Repeated queries', $crawler->filter('h2#jm-nplus1-title.jm-panel__title')->text());
        static::assertCount(0, $crawler->filter('.jm-panel__meta'));
        static::assertStringNotContainsString('Calls of the period', $crawler->html());
        static::assertSame(['region', 'jm-nplus1-title', null], [$crawler->filter('#jm-nplus1-scroll')->attr('role'), $crawler->filter('#jm-nplus1-scroll')->attr('aria-labelledby'), $crawler->filter('#jm-nplus1-scroll')->attr('aria-label')]);
        static::assertSame('2 more queries not shown', $panel->filter('.jm-panel__footer')->text());

        $inSection = new Crawler($this->composed(Block::section(new Section('commands', 'Commands', 'Console commands.', [Block::table($table)]))));

        static::assertCount(0, $inSection->filter('.jm-panel__header'));
        static::assertSame('jm-section-commands-title', $inSection->filter('#jm-nplus1-wrap')->attr('aria-labelledby'));

        $legend = new Table('nplus1', 'Repeated queries', $table->columns, $table->rows, partsLegend: true, counted: false);
        $withLegend = new Crawler($this->composed(Block::section(new Section('commands', 'Commands', 'Console commands.', [Block::table($legend)]))));

        static::assertSame(['div'], $withLegend->filter('.jm-panel__header')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertCount(1, $withLegend->filter('.jm-panel__header > .jm-legend'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfALinkToATable(): void
    {
        $blocks = [
            Block::tiles([new Tile('Repeated queries', '2', tag: new Tag('Warning', 'warn'), table: 'nplus1'), new Tile('Slow queries', '3', tag: new Tag('Warning', 'warn'), sort: 'problems', table: 'nplus1')]),
            Block::table(self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1'), new Tag('slow', 'warn', table: 'missing'), new Tag('N+1', 'warn', 'queries', 'nplus1')])),
            Block::table(self::repeatedTable()),
        ];
        $context = ['page' => new Page(new StubScreen(), $blocks, Period::OneHour, 'count', 'desc', (new StubScreen())->sorts()), 'path' => 'stub', 'badges' => [], 'screens' => ['stub', 'queries']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('href="/host/page/stub?menu=3&amp;period=1h&amp;sort=count&amp;dir=desc#jm-nplus1-wrap"', $expected);
        static::assertStringContainsString('href="/host/page/stub?menu=3&amp;period=1h&amp;sort=problems&amp;dir=desc#jm-nplus1-wrap"', $expected);
        static::assertStringContainsString('href="/host/page/queries?menu=3&amp;period=1h#jm-nplus1-wrap"', $expected);
        static::assertStringContainsString('<h2 class="jm-panel__title" id="jm-nplus1-title">Repeated queries</h2>', $expected);
        foreach (['a string', ['stub', 'queries', 'nplus1'], new \ArrayObject(['id' => 'missing', 'path' => 'queries', 'table' => 'missing', 'sort' => 'name', 'tone' => 'bad', 'text' => 'x', 'counted' => true, 'titled' => true]), new \stdClass(), true, false, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tile', 'tag', 'table', 'target', 'chip', 'chip_linked', 'chip_here', 'chip_query', 'here', 'anchor', 'tile_query', 'linked', 'element', 'heading', 'titled', 'section', 'page_title', 'screens'], $global)));
        }
    }

    public function testASplitWithoutTextOnlySpeaksItsParts(): void
    {
        $html = $this->render('_split.html.twig', ['cell' => Cell::split(['php' => 12.0, 'sql' => 0.0, 'http' => 0.0], '')]);
        $split = (new Crawler($html))->filter('.jm-split');

        static::assertCount(0, $split->filter('.jm-split__text'));
        static::assertStringNotContainsString('title=', $html);
        static::assertSame('PHP 12 ms, SQL 0 ms, HTTP out 0 ms', $split->filter('.jm-visually-hidden')->text());
    }

    public function testAnAverageSplitShowsItsShortTextAndSpeaksItsThreeParts(): void
    {
        $html = $this->render('_split.html.twig', ['cell' => Cell::averageSplit(40.0, 10.0, 0.0)]);

        static::assertSame(
            '<span class="jm-split"><svg viewBox="0 0 96 8" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect class="jm-split__part jm-split__part--php" x="0" width="70.5" height="8"/><rect class="jm-split__part jm-split__part--sql" x="72.5" width="23.5" height="8"/></svg><span class="jm-split__text" aria-hidden="true" title="SQL 10 ms">SQL 10 ms</span><span class="jm-visually-hidden">PHP 30 ms, SQL 10 ms, HTTP out 0 ms</span></span>',
            $html,
        );

        $http = new Crawler($this->render('_split.html.twig', ['cell' => Cell::averageSplit(200.0, 20.0, 95.0)]));
        static::assertSame(['HTTP 95 ms', 'PHP 85 ms, SQL 20 ms, HTTP out 95 ms'], [$http->filter('.jm-split__text')->text(), $http->filter('.jm-visually-hidden')->text()]);

        $php = new Crawler($this->render('_split.html.twig', ['cell' => Cell::averageSplit(200.0, 0.0, 0.0)]));
        static::assertCount(0, $php->filter('.jm-split__text'));
        static::assertSame('PHP 200 ms, SQL 0 ms, HTTP out 0 ms', $php->filter('.jm-visually-hidden')->text());
        static::assertCount(1, $php->filter('rect'));
    }

    public function testATagLeadsToItsScreenOnlyWhenItIsAvailable(): void
    {
        $tags = Cell::tags([new Tag('12 × 5xx', 'bad', 'exceptions'), new Tag('N+1', 'warn', 'queries'), new Tag('slow', 'warn'), new Tag('3 × 5xx', 'bad', 'stack/php')]);
        $table = new Table('routes', 'Routes', [new Column('name', 'Name', false), new Column('problems', 'Problems', false)], [new Row('k1', ['name' => new Cell('a'), 'problems' => $tags])]);
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table), 'screens' => ['exceptions', 'stack']]);
        $cell = (new Crawler($html))->filter('td.jm-col-problems');

        static::assertSame(['a', 'span', 'span', 'a'], $cell->children()->each(static fn(Crawler $tag): string => $tag->nodeName()));
        static::assertSame(['/host/page/exceptions?menu=3&period=1h', '/host/page/stack/php?menu=3&period=1h'], $cell->filter('a')->each(static fn(Crawler $a): string => (string) $a->attr('href')));
        static::assertSame(['jm-tag jm-tag--bad', 'jm-tag jm-tag--warn', 'jm-tag jm-tag--warn', 'jm-tag jm-tag--bad'], $cell->children()->each(static fn(Crawler $tag): string => (string) $tag->attr('class')));
        static::assertSame('12 × 5xx N+1 slow 3 × 5xx', $cell->text());
    }

    public function testALinkedTagHasAnIdMadeOfItsTableItsRowAndWhatItLeadsTo(): void
    {
        $table = new Table('stubs', 'Stubs', [new Column('name', 'Name', false), new Column('problems', 'Problems', false)], [
            new Row('3f2a9c', ['name' => new Cell('a'), 'problems' => Cell::tags([new Tag('12 × 5xx', 'bad', 'exceptions'), new Tag('4 slow', 'warn'), new Tag('N+1', 'warn', 'queries', 'nplus1'), new Tag('Stubs', 'warn', table: 'stubs')])]),
            new Row('77b01e', ['name' => new Cell('b'), 'problems' => Cell::tags([new Tag('1 × 5xx', 'bad', 'exceptions'), new Tag('3 failed', 'bad', 'missing')])]),
            new Row('c0ffee', ['name' => new Cell('c'), 'problems' => Cell::tags([new Tag('2 slow', 'warn')])], muted: true),
        ]);
        $context = ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table), 'screens' => ['stub', 'exceptions', 'queries']];
        $crawler = new Crawler($this->render('block/table.html.twig', $context));
        $tags = $crawler->filter('.jm-tag');

        static::assertSame(
            [
                ['a', 'jm-stubs-3f2a9c-tag-exceptions', '12 × 5xx'],
                ['span', null, '4 slow'],
                ['a', 'jm-stubs-3f2a9c-tag-queries-table-nplus1', 'N+1'],
                ['a', 'jm-stubs-3f2a9c-tag-table-stubs', 'Stubs'],
                ['a', 'jm-stubs-77b01e-tag-exceptions', '1 × 5xx'],
                ['span', null, '3 failed'],
                ['span', null, '2 slow'],
            ],
            $tags->each(static fn(Crawler $tag): array => [$tag->nodeName(), $tag->attr('id'), $tag->text()]),
        );
        static::assertSame($tags->eq(0)->attr('href'), $tags->eq(4)->attr('href'), 'two rows lead to the same address');
        $ids = $crawler->filter('[id]')->each(static fn(Crawler $element): string => (string) $element->attr('id'));
        static::assertSame($ids, array_values(array_unique($ids)));

        $reordered = new Table('stubs', 'Stubs', $table->columns, [$table->rows[1], $table->rows[0]]);
        $again = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$reordered])), 'block' => Block::table($reordered), 'screens' => ['stub', 'exceptions', 'queries']]));

        static::assertSame($tags->eq(4)->attr('href'), $again->filter('#jm-stubs-77b01e-tag-exceptions')->attr('href'), 'a row keeps the id of its tag when it moves');
        static::assertSame('1 × 5xx', $again->filter('#jm-stubs-77b01e-tag-exceptions')->text());
    }

    public function testATagThatComesBeforeALinkedOneChangesNeitherItsIdNorTheOneOfAnotherRow(): void
    {
        $columns = [new Column('name', 'Name', false), new Column('problems', 'Problems', false)];
        $repeated = new Tag('N+1', 'warn', 'queries', 'nplus1');
        $render = fn(array $checkout): Crawler => new Crawler($this->render('block/table.html.twig', [
            'page' => $this->page(new ScreenView([], [$table = new Table('routes', 'Routes', $columns, [
                new Row('3f2a9c', ['name' => new Cell('checkout'), 'problems' => Cell::tags($checkout)]),
                new Row('77b01e', ['name' => new Cell('search'), 'problems' => Cell::tags([new Tag('2 slow', 'warn'), $repeated])]),
            ])])),
            'block' => Block::table($table),
            'screens' => ['stub', 'exceptions', 'queries'],
        ]));
        $ids = static fn(Crawler $crawler): array => $crawler->filter('a.jm-tag')->each(static fn(Crawler $tag): array => [$tag->attr('id'), $tag->text(), $tag->closest('tr')?->filter('th')->text()]);

        $before = $ids($render([$repeated]));
        $slow = $ids($render([new Tag('1 slow', 'warn'), $repeated]));
        $failing = $ids($render([new Tag('3 × 5xx', 'bad', 'exceptions'), new Tag('1 slow', 'warn'), $repeated]));

        static::assertSame([['jm-routes-3f2a9c-tag-queries-table-nplus1', 'N+1', 'checkout'], ['jm-routes-77b01e-tag-queries-table-nplus1', 'N+1', 'search']], $before);
        static::assertSame($before, $slow, 'a tag without link that shows up first moves no id');
        static::assertSame([['jm-routes-3f2a9c-tag-exceptions', '3 × 5xx', 'checkout'], ...$before], $failing, 'nor does a linked tag that leads elsewhere');
    }

    public function testTagsOfOneCellThatLeadToTheSamePlaceAreToldApartByTheirRankAmongThemselves(): void
    {
        $table = self::taggedTable([
            new Tag('2 failed', 'bad', 'exceptions'),
            new Tag('N+1', 'warn', 'queries', 'nplus1'),
            new Tag('1 slow', 'warn'),
            new Tag('1 thrown', 'bad', 'exceptions'),
            new Tag('Queries', 'warn', 'queries'),
            new Tag('again', 'bad', 'exceptions'),
            new Tag('Here', 'warn', table: 'queries'),
            new Tag('PHP', 'warn', 'stack/php'),
        ]);
        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table, new Table('queries', 'Queries', $table->columns, [])])), 'block' => Block::table($table), 'screens' => ['stub', 'exceptions', 'queries', 'stack']]));

        static::assertSame(
            [
                'jm-stubs-k1-tag-exceptions',
                'jm-stubs-k1-tag-queries-table-nplus1',
                null,
                'jm-stubs-k1-tag-exceptions-2',
                'jm-stubs-k1-tag-queries',
                'jm-stubs-k1-tag-exceptions-3',
                'jm-stubs-k1-tag-table-queries',
                'jm-stubs-k1-tag-stack/php',
            ],
            $crawler->filter('.jm-tag')->each(static fn(Crawler $tag): ?string => $tag->attr('id')),
        );
        $ids = $crawler->filter('[id]')->each(static fn(Crawler $element): string => (string) $element->attr('id'));
        static::assertSame($ids, array_values(array_unique($ids)));
        static::assertDoesNotMatchRegularExpression('/\s/', implode('', $ids));
    }

    public function testTheIdOfALinkedTagNamesItsTableSoThatTwoTablesOfAPageNeverShareOne(): void
    {
        $rows = static fn(): array => [new Row('3f2a9c', ['name' => new Cell('a'), 'problems' => Cell::tags([new Tag('1 failed', 'bad', 'exceptions')])])];
        $columns = [new Column('name', 'Name', false, 'name'), new Column('problems', 'Problems', false)];
        $part = static fn(string $id): Block => Block::section(new Section($id, ucfirst($id), '', [Block::table(new Table($id, ucfirst($id), $columns, $rows(), titled: false))], 'name', 'asc', ['name' => 'asc'], tiled: true));
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', Space::Application, [new StubSection('messages')]);
        $html = $this->render('_screen.html.twig', ['page' => new Page($screen, [$part('messages'), $part('commands')], Period::OneHour, '', '', []), 'path' => 'background', 'badges' => [], 'screens' => ['background', 'exceptions']]);
        $crawler = new Crawler($html);

        static::assertSame(['jm-messages-3f2a9c-tag-exceptions', 'jm-commands-3f2a9c-tag-exceptions'], $crawler->filter('a.jm-tag')->each(static fn(Crawler $tag): string => (string) $tag->attr('id')));
        static::assertSame(['/host/page/exceptions?menu=3&period=1h', '/host/page/exceptions?menu=3&period=1h'], $crawler->filter('a.jm-tag')->each(static fn(Crawler $tag): string => (string) $tag->attr('href')));
        $ids = $crawler->filter('[id]')->each(static fn(Crawler $element): string => (string) $element->attr('id'));
        static::assertSame($ids, array_values(array_unique($ids)));
        static::assertStringContainsString('<span class="jm-tag jm-tag--bad">1 failed</span>', $this->render('_screen.html.twig', ['page' => new Page($screen, [$part('messages')], Period::OneHour, '', '', []), 'path' => 'background', 'badges' => [], 'screens' => ['background']]));
    }

    public function testTheKeyOfARowIsEscapedInTheIdOfItsTag(): void
    {
        $table = self::taggedTable([new Tag('1 failed', 'bad', 'exceptions')]);
        $hostile = new Table('stubs', 'Stubs', $table->columns, [new Row('"><i>', $table->rows[0]->cells)]);
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$hostile])), 'block' => Block::table($hostile), 'screens' => ['exceptions']]);

        static::assertStringNotContainsString('"><i>', $html);
        static::assertSame('jm-stubs-"><i>-tag-exceptions', (new Crawler($html))->filter('a.jm-tag')->attr('id'));
    }

    public function testAColumnCanCarryADefinitionOrTheLegendOfTheParts(): void
    {
        $columns = [
            new Column('route', 'Route', false),
            new Column('p95', 'p95', definition: '95 % of the requests are faster.'),
            new Column('split', 'Where the average goes', false, legend: true),
            new Column('parts', 'Parts', false, 'parts', legend: true),
        ];
        $table = new Table('routes', 'Routes', $columns, [new Row('k1', ['route' => new Cell('a'), 'split' => Cell::split(['php' => 1.0, 'sql' => 1.0, 'http' => 0.0], 'SQL 1 ms')])]);
        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]));
        $heads = $crawler->filter('thead th');

        static::assertSame([null, '95 % of the requests are faster.', null, null], $heads->each(static fn(Crawler $th): ?string => $th->attr('title')));
        static::assertSame('p95', trim($heads->eq(1)->text()));
        foreach ([$heads->eq(2), $heads->eq(3)->filter('a.jm-sort')] as $i => $head) {
            static::assertSame(['Where the average goes', 'Parts'][$i], $head->filter('.jm-visually-hidden')->text());
            $legend = $head->filter('.jm-legend[aria-hidden="true"]');
            static::assertSame(['PHP', 'SQL', 'HTTP'], $legend->filter('.jm-legend__item')->each(static fn(Crawler $item): string => $item->text()));
            static::assertSame('PHP SQL HTTP', $legend->text());
            static::assertSame(['jm-legend__swatch jm-legend__swatch--php', 'jm-legend__swatch jm-legend__swatch--sql', 'jm-legend__swatch jm-legend__swatch--http'], $legend->filter('.jm-legend__swatch')->each(static fn(Crawler $swatch): string => (string) $swatch->attr('class')));
        }
        static::assertCount(0, $crawler->filter('.jm-panel__header .jm-legend'));
        static::assertSame('jm-table jm-table--legend', $crawler->filter('table')->attr('class'));
        static::assertCount(2, $crawler->filter('thead th .jm-legend-heading > .jm-visually-hidden + .jm-legend'));

        $plain = new Table('routes', 'Routes', [new Column('route', 'Route', false), new Column('split', 'Where the average goes', false)], [new Row('k1', ['route' => new Cell('a')])]);
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$plain])), 'block' => Block::table($plain)]);

        static::assertStringContainsString('<table class="jm-table">', $html);
        static::assertStringNotContainsString('jm-legend', $html);
    }

    public function testATableWhoseColumnsOnlyCarryADefinitionKeepsItsPlainClass(): void
    {
        $table = new Table('routes', 'Routes', [new Column('route', 'Route', false), new Column('p95', 'p95', definition: '95 % of the requests are faster.')], [new Row('k1', ['route' => new Cell('a'), 'p95' => new Cell('12 ms')])]);
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]);

        static::assertStringContainsString('<table class="jm-table">', $html);
        static::assertStringNotContainsString('jm-table--legend', $html);
    }

    public function testATableWithoutItsLineOfTitleKeepsItsNameForAssistiveTechnologyAndItsFooter(): void
    {
        $table = self::slimTable();
        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]));
        $panel = $crawler->filter('.jm-panel');

        static::assertSame('div', $panel->nodeName());
        static::assertNull($panel->attr('aria-labelledby'));
        static::assertCount(0, $crawler->filter('.jm-panel__header, h2, .jm-panel__meta, .jm-legend'));
        static::assertSame(['region', 'Routes', null], [$crawler->filter('#jm-routes-wrap')->attr('role'), $crawler->filter('#jm-routes-wrap')->attr('aria-label'), $crawler->filter('#jm-routes-wrap')->attr('aria-labelledby')]);
        static::assertSame(['3 more routes not shown', 'A note under the table.'], $panel->children('p')->each(static fn(Crawler $p): string => $p->text()));

        $section = new Section('routes', 'Routes', 'Pages.', [Block::table($table)]);
        $inSection = new Crawler($this->composed(Block::section($section)));

        static::assertSame('jm-section-routes-title', $inSection->filter('.jm-table-wrap')->attr('aria-labelledby'));
        static::assertCount(0, $inSection->filter('.jm-panel__header'));
    }

    public function testTheTextsOfTheTilesAndOfTheBareTableAreEscaped(): void
    {
        $h = self::HOSTILE;
        $table = new Table('routes', $h, [new Column('route', $h, false), new Column('p95', $h, definition: $h), new Column('split', $h, false, legend: true), new Column('problems', $h, false)], [
            new Row('k1', ['route' => Cell::route('GET ' . $h, definition: $h), 'problems' => Cell::tags([new Tag($h, 'bad', 'stub'), new Tag($h, 'warn')])]),
        ], 2, titled: false);
        $html = $this->tilesPage([Block::tiles([new Tile($h, $h, $h, new Tag($h, 'bad'), [1, 2], 'problems', true), new Tile($h, '0', $h)]), Block::table($table)]);

        static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        static::assertDoesNotMatchRegularExpression('/\sstyle=/', $html);
        static::assertSame($h, (new Crawler($html))->filter('#jm-routes-wrap')->attr('aria-label'));
        static::assertSame($h, (new Crawler($html))->filter('code.jm-route')->attr('title'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfTheTilesOrOfTheBareTable(): void
    {
        $context = ['page' => new Page(new StubScreen(), [Block::tiles(self::requestTiles()), Block::table(self::slimTable())], Period::OneHour, 'count', 'desc', (new StubScreen())->sorts()), 'path' => 'stub', 'badges' => [], 'screens' => ['stub', 'exceptions']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('<h1 class="jm-tile__label">Requests</h1>', $expected);
        static::assertStringContainsString('href="/host/page/exceptions?menu=3&amp;period=1h"', $expected);
        static::assertStringContainsString('#jm-routes-wrap', $expected);
        foreach (['a string', ['stub', 'exceptions', 'queries'], new \ArrayObject(['id' => 'x', 'path' => 'queries', 'sort' => 'name', 'tone' => 'bad', 'text' => 'x', 'legend' => true, 'definition' => 'x', 'namesPage' => true]), new \stdClass(), true, false, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tile', 'tag', 'column', 'title', 'label', 'chip', 'chip_linked', 'linked', 'element', 'heading', 'titled', 'target', 'period_query', 'part', 'word', 'section', 'page_title', 'screens'], $global)));
        }
    }

    public function testATiledSectionShowsItsTitleItsTilesThenItsTableInItsOwnPanelWithoutFrameNorSentence(): void
    {
        $html = $this->composed(self::tiledPart('cache', 'Cache', rows: 2));
        $crawler = new Crawler($html);
        $part = $crawler->filter('.jm-screen > section#jm-cache');

        static::assertSame('jm-part', $part->attr('class'));
        static::assertSame('jm-section-cache-title', $part->attr('aria-labelledby'));
        static::assertSame(['h2', 'div', 'div'], $part->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit', 'jm-panel'], $part->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame('Cache', $part->filter('h2#jm-section-cache-title')->text());
        static::assertStringNotContainsString('What the cache part shows.', $html);
        static::assertCount(0, $crawler->filter('.jm-section, .jm-section__header, .jm-section__summary, .jm-section__empty, .jm-panel__header'));
        static::assertSame(['Reads 1,204', 'Hit rate 92 %', 'Pools under 50 % 1 Warning'], $part->filter('.jm-tiles > .jm-tile')->each(static fn(Crawler $tile): string => $tile->text()));
        static::assertNull($part->filter('.jm-tiles')->attr('aria-label'));
        static::assertSame('jm-section-cache-title', $part->filter('.jm-panel > .jm-table-wrap')->attr('aria-labelledby'));
        static::assertSame('jm-pools-wrap', $part->filter('.jm-panel > .jm-table-wrap')->attr('id'));
        static::assertCount(2, $part->filter('tbody tr'));
        static::assertCount(0, $crawler->filter('[aria-label="Summary"]'));
    }

    public function testAnEmptyTiledSectionShowsItsTitleAndItsTilesAlone(): void
    {
        $crawler = new Crawler($this->composed(self::tiledPart('cache', 'Cache', rows: 0)));
        $part = $crawler->filter('.jm-screen > section#jm-cache');

        static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit'], $part->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertCount(0, $crawler->filter('table, .jm-panel, .jm-state, .jm-section__empty'));
        static::assertSame(['div', 'div', 'div'], $part->filter('.jm-tile')->each(static fn(Crawler $tile): string => $tile->nodeName()));
        static::assertCount(0, $crawler->filter('[href*="#jm-pools-wrap"]'));
    }

    public function testASectionWithoutTilesIsRenderedAsBefore(): void
    {
        $section = new Section('tasks', 'Scheduled tasks', 'What Symfony Scheduler starts by the clock.', [Block::notice(new Notice('info', 'No transport'))], empty: ['title' => 'No scheduled task is declared.', 'text' => 'Tasks show up here.']);

        static::assertSame(<<<'HTML'
            <div class="jm-screen" data-jm-state="mixed">
                <div class="jm-heading">
                    <h1 class="jm-heading__title">Background</h1>
                    <p class="jm-heading__text">Work done in the background, last hour.</p>
                </div>
                <section class="jm-section" id="jm-tasks" aria-labelledby="jm-section-tasks-title">
                <div class="jm-section__header">
                    <h2 class="jm-section__title" id="jm-section-tasks-title">Scheduled tasks</h2>
                    <p class="jm-section__summary">What Symfony Scheduler starts by the clock.</p>
                </div>
                <div class="jm-notice jm-notice--info" data-jm-notice="info">
                <p class="jm-notice__title"><span class="jm-mark jm-mark--info">Note</span> <strong>No transport</strong></p>
                </div>

                <p class="jm-section__empty"><strong>No scheduled task is declared.</strong> Tasks show up here.</p>
            </section>

            </div>

            HTML, $this->composed(Block::section($section)));
    }

    public function testAPageThatOpensOnATiledSectionNamesItselfWithAHiddenFirstLevelHeading(): void
    {
        $crawler = new Crawler($this->composed(self::tiledPart('cache', 'Cache', rows: 1), self::tiledPart('http', 'HTTP', rows: 1)));

        static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-visually-hidden', $crawler->filter('h1')->attr('class'));
        static::assertSame(['h1', 'section', 'section'], $crawler->filter('.jm-screen')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertCount(0, $crawler->filter('.jm-heading, .jm-heading__text'));
        static::assertSame(['Cache', 'HTTP'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertCount(0, $crawler->filter('[aria-label="Summary"]'));
        static::assertCount(1, (new Crawler($this->composed(self::tiledPart('cache', 'Cache', rows: 0))))->filter('h1.jm-visually-hidden'));
    }

    public function testAPageThatDoesNotOpenOnATiledSectionKeepsItsVisibleTitleAndItsSubtitle(): void
    {
        $plain = Block::section(new Section('commands', 'Commands', 'Runs of bin/console.', [Block::table($this->table([new Row('k1', ['name' => new Cell('a')])]))]));

        foreach ([
            'a cause first' => [Block::unavailable(Block::TABLE, BlockState::RecordingDisabled), self::tiledPart('cache', 'Cache', rows: 1)],
            'a section without tiles first' => [$plain, self::tiledPart('cache', 'Cache', rows: 1)],
        ] as $case => $blocks) {
            $crawler = new Crawler($this->composed(...$blocks));

            static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()), $case);
            static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'), $case);
            static::assertSame('Work done in the background, last hour.', $crawler->filter('.jm-heading > .jm-heading__text')->text(), $case);
            static::assertCount(0, $crawler->filter('.jm-visually-hidden'), $case);
        }

        $simple = new Crawler($this->tilesPage([Block::tiles([new Tile('Average', '7 ms')]), Block::table(self::slimTable())]));

        static::assertSame(['Stub'], $simple->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(1, $simple->filter('.jm-heading > .jm-heading__text'));
        static::assertCount(1, $simple->filter('.jm-screen > section.jm-tiles[aria-label="Summary"]'));
        static::assertCount(0, $simple->filter('.jm-tiles--fit'));
    }

    public function testATileOfASectionLeadsToTheTopOfItsSectionWithItsTableSortedByItsOwnSort(): void
    {
        $crawler = new Crawler($this->composed(self::tiledPart('cache', 'Cache', rows: 2), self::tiledPart('http', 'HTTP', rows: 1)));
        $tiles = $crawler->filter('#jm-cache .jm-tile');

        static::assertSame(['div', 'div', 'a'], $tiles->each(static fn(Crawler $tile): string => $tile->nodeName()));
        static::assertSame('/host/page/background?menu=3&period=1h&sort=cache.problems&dir=desc#jm-cache', $tiles->eq(2)->attr('href'));
        static::assertSame('jm-tile jm-tile--warn', $tiles->eq(2)->attr('class'));
        static::assertCount(1, $crawler->filter('#jm-pools-wrap'));

        $raised = Block::tiles([new Tile('Pools under 50 %', '1', tag: new Tag('Warning', 'warn'), sort: 'cache.problems', table: 'pools')]);
        $withoutTable = new Crawler($this->composed(Block::section(new Section('cache', 'Cache', '', [$raised], tiled: true)), self::tiledPart('http', 'HTTP', rows: 1)));

        static::assertSame('div', $withoutTable->filter('#jm-cache .jm-tile')->nodeName());
        static::assertNull($withoutTable->filter('#jm-cache .jm-tile')->attr('href'));
        static::assertCount(0, $withoutTable->filter('#jm-pools-wrap'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfATiledSection(): void
    {
        $screen = new ComposedScreen('cache-http', 'Cache & HTTP', 'Cache and outgoing calls', Space::Application, [new StubSection('cache')]);

        foreach ([[self::tiledPart('cache', 'Cache', rows: 2), self::tiledPart('http', 'HTTP', rows: 0)], [Block::unavailable(Block::TABLE, BlockState::RecordingDisabled), self::tiledPart('cache', 'Cache', rows: 1)]] as $i => $blocks) {
            $context = ['page' => new Page($screen, $blocks, Period::OneHour, '', '', []), 'path' => 'cache-http', 'badges' => [], 'screens' => ['cache-http']];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('id="jm-cache-tile-3" href="/host/page/cache-http?menu=3&amp;period=1h&amp;sort=cache.problems&amp;dir=desc#jm-cache"', $expected, (string) $i);
            foreach (['a string', ['cache-http', 'pools'], new \ArrayObject(['id' => 'x', 'tiled' => false, 'title' => 'x', 'summary' => 'x', 'blocks' => [], 'empty' => null, 'sort' => 'name', 'table' => 'missing', 'tone' => 'bad', 'text' => 'x']), new \stdClass(), true, false, null] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tile', 'tag', 'table', 'target', 'section', 'part', 'opening', 'lead_titles', 'title_id', 'inner', 'row', 'here', 'anchor', 'tile_query', 'linked', 'element', 'heading', 'titled', 'page_title', 'screens'], $global)), (string) $i);
            }
        }
    }

    public function testEachLinkedTileHasAnIdOfItsOwnThatNoOtherIdOfThePageTakes(): void
    {
        $part = Block::section(new Section('cache', 'Cache', '', [Block::tiles([
            new Tile('Reads', '12'),
            new Tile('Error responses', '2', tag: new Tag('Warning', 'warn'), sort: 'cache.problems', table: 'pools'),
            new Tile('No answer', '1', tag: new Tag('Critical', 'bad'), sort: 'cache.problems', table: 'pools'),
        ]), Block::table(new Table('pools', 'Pools', [new Column('name', 'Name', false, 'name')], [new Row('k1', ['name' => new Cell('a')])], titled: false))], tiled: true));
        $crawler = new Crawler($this->composed($part, self::tiledPart('http', 'HTTP', rows: 1)));
        $tiles = $crawler->filter('#jm-cache .jm-tile');

        static::assertSame([null, 'jm-cache-tile-2', 'jm-cache-tile-3'], $tiles->each(static fn(Crawler $tile): ?string => $tile->attr('id')));
        static::assertSame($tiles->eq(1)->attr('href'), $tiles->eq(2)->attr('href'));
        static::assertSame([null, null, 'jm-http-tile-3'], $crawler->filter('#jm-http .jm-tile')->each(static fn(Crawler $tile): ?string => $tile->attr('id')));
        $ids = $crawler->filter('[id]')->each(static fn(Crawler $element): string => (string) $element->attr('id'));
        static::assertSame($ids, array_values(array_unique($ids)));
        static::assertContains('jm-cache', $ids);
        static::assertContains('jm-pools-wrap', $ids);
        static::assertContains('jm-section-cache-title', $ids);

        $page = new Crawler($this->tilesPage([Block::tiles(self::requestTiles()), Block::table(self::slimTable())]));

        static::assertSame([null, null, 'jm-tile-3', null, null], $page->filter('.jm-tiles > .jm-tile')->each(static fn(Crawler $tile): ?string => $tile->attr('id')));
        $ids = $page->filter('[id]')->each(static fn(Crawler $element): string => (string) $element->attr('id'));
        static::assertSame($ids, array_values(array_unique($ids)));
    }

    public function testATileWithoutValueIsMutedLikeATileAtZero(): void
    {
        $tiles = (new Crawler($this->tilesPage([Block::tiles([new Tile('Hit rate', Tile::NO_VALUE), new Tile('Reads', '0'), new Tile('Hit rate', '0 %'), new Tile('Name', '-')])])))->filter('.jm-tile');

        static::assertSame(['jm-tile jm-tile--zero', 'jm-tile jm-tile--zero', 'jm-tile', 'jm-tile'], $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));
        static::assertSame('—', Tile::NO_VALUE);
    }

    public function testAPageAtZeroIsNamedByTheLabelOfItsTileAndShowsItsTilesAlone(): void
    {
        $html = $this->tilesPage([Block::tiles(self::zeroTiles())]);
        $crawler = new Crawler($html);

        static::assertSame(['Exceptions'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-tile__label', $crawler->filter('h1')->attr('class'));
        static::assertCount(0, $crawler->filter('.jm-heading, .jm-heading__title, .jm-heading__text, .jm-visually-hidden'));
        static::assertStringNotContainsString('Stub heading', $html);
        static::assertCount(0, $crawler->filter('table, .jm-panel, .jm-table-wrap, .jm-state'));
        static::assertSame('ready', $crawler->filter('.jm-screen')->attr('data-jm-state'));
        static::assertSame(['section'], $crawler->filter('.jm-screen')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        $tiles = $crawler->filter('.jm-screen > section.jm-tiles[aria-label="Summary"] > .jm-tile');
        static::assertSame(['Exceptions 0', 'Classes 0', 'Last one —'], $tiles->each(static fn(Crawler $tile): string => $tile->text()));
        static::assertSame(['jm-tile jm-tile--zero', 'jm-tile jm-tile--zero', 'jm-tile jm-tile--zero'], $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));
        static::assertSame(['div', 'div', 'div'], $tiles->each(static fn(Crawler $tile): string => $tile->nodeName()));
        static::assertCount(0, $crawler->filter('[href], svg, .jm-tag'));
    }

    public function testARowWithoutCurveOutsideASectionKeepsTheWidthOfItsContent(): void
    {
        $compact = new Crawler($this->tilesPage([Block::tiles([
            new Tile('Users', '12', namesPage: true),
            new Tile('Server errors', '2', tag: new Tag('Critical', 'bad'), sort: 'problems'),
        ]), Block::table(self::slimTable())]));

        static::assertSame('jm-tiles jm-tiles--compact', $compact->filter('.jm-screen > section.jm-tiles')->attr('class'));
        static::assertSame('Summary', $compact->filter('.jm-screen > section.jm-tiles')->attr('aria-label'));
        static::assertSame('jm-tiles jm-tiles--compact', (new Crawler($this->tilesPage([Block::tiles(self::zeroTiles())])))->filter('.jm-tiles')->attr('class'));

        foreach ([
            'with a curve first' => self::requestTiles(),
            'with a curve after' => [new Tile('Average', '7 ms'), new Tile('Requests', '12', series: [1, 2])],
        ] as $case => $tiles) {
            static::assertSame('jm-tiles', (new Crawler($this->tilesPage([Block::tiles($tiles), Block::table(self::slimTable())])))->filter('.jm-screen > section.jm-tiles')->attr('class'), $case);
        }

        $part = new Crawler($this->composed(self::tiledPart('cache', 'Cache', rows: 1)));

        static::assertSame('jm-tiles jm-tiles--fit', $part->filter('#jm-cache > .jm-tiles')->attr('class'));
        static::assertCount(0, $part->filter('.jm-tiles--compact'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfAPageAtZeroOrOfARowWithoutCurve(): void
    {
        foreach ([
            'at zero' => [Block::tiles(self::zeroTiles())],
            'without curve' => [Block::tiles([new Tile('Users', '12', namesPage: true), new Tile('Server errors', '2', tag: new Tag('Critical', 'bad'), sort: 'problems')]), Block::table(self::slimTable())],
        ] as $case => $blocks) {
            $context = ['page' => new Page(new StubScreen(), $blocks, Period::OneHour, 'count', 'desc', (new StubScreen())->sorts()), 'path' => 'stub', 'badges' => [], 'screens' => ['stub']];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('<section class="jm-tiles jm-tiles--compact" aria-label="Summary">', $expected, $case);
            static::assertStringContainsString('class="jm-tile__label">' . ($case === 'at zero' ? 'Exceptions' : 'Users') . '</h1>', $expected, $case);
            foreach (['a string', ['stub', 'routes'], new \ArrayObject(['id' => 'x', 'series' => [1, 2], 'namesPage' => true, 'tiled' => true, 'sort' => 'name', 'table' => 'missing', 'tone' => 'bad', 'text' => 'x']), new \stdClass(), true, false, null] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tile', 'tag', 'table', 'target', 'section', 'part', 'row', 'fit', 'here', 'anchor', 'tile_query', 'linked', 'element', 'heading', 'titled', 'opening', 'lead_titles', 'page_title', 'screens'], $global)), $case);
            }
        }
    }

    public function testATallyShowsItsLabelItsTagAndOneFigurePerNameLikeATile(): void
    {
        $html = $this->screen(Block::tally(new Tally('Queues', [new TallyFigure('async', '1,234'), new TallyFigure('failed', '0')], tag: 'now', definition: 'Messages waiting in each transport, counted 12 s ago.')));
        $crawler = new Crawler($html);
        $tally = $crawler->filter('.jm-screen > div.jm-tiles.jm-tiles--compact > .jm-tally');

        static::assertSame(['div', 'jm-tile jm-tally', 'Messages waiting in each transport, counted 12 s ago.'], [$tally->nodeName(), $tally->attr('class'), $tally->attr('title')]);
        static::assertNull($tally->attr('data-jm-reading'));
        static::assertSame(['jm-tally__head', 'jm-tally__figures'], $tally->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['span.jm-tile__label Queues', 'span.jm-tag now'], $tally->filter('.jm-tally__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame('dl', $tally->filter('.jm-tally__figures')->nodeName());
        $figures = $tally->filter('dl > div');
        static::assertSame(['jm-tally__figure', 'jm-tally__figure jm-tally__figure--zero'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertSame([['async', '1,234'], ['failed', '0']], $figures->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value')]));
        static::assertSame([['dt.jm-tally__name async', 'dd.jm-tile__value jm-tally__value 1,234'], ['dt.jm-tally__name failed', 'dd.jm-tile__value jm-tally__value 0']], $figures->each(static fn(Crawler $figure): array => $figure->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text())));
        static::assertSame([null, null], $figures->each(static fn(Crawler $figure): ?string => $figure->attr('title')));
        static::assertCount(2, $crawler->filter('[data-jm-figure]'));
        static::assertCount(0, $crawler->filter('.jm-tally__status, .jm-tally .jm-visually-hidden, .jm-tally [aria-hidden], .jm-tile--warn, .jm-tag--warn, .jm-tally a'));
        static::assertCount(1, $crawler->filter('h1'));
    }

    public function testAFigureWithoutValueIsADashThatSaysItsReasonOnHoverAndToAScreenReader(): void
    {
        $crawler = new Crawler($this->screen(Block::tally(new Tally('Queues', [new TallyFigure('async', '3'), new TallyFigure('events', hint: 'this transport cannot count'), new TallyFigure('batch')], tag: 'now'))));
        $figures = $crawler->filter('.jm-tally dl > div');

        static::assertNull($crawler->filter('.jm-tally')->attr('title'));
        static::assertSame(['jm-tally__figure', 'jm-tally__figure jm-tally__figure--zero', 'jm-tally__figure jm-tally__figure--zero'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertSame([['async', '3', null], ['events', '', 'this transport cannot count'], ['batch', '', null]], $figures->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title')]));
        $missing = $figures->eq(1)->filter('dd');
        static::assertSame(['span', 'span'], $missing->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame(['true', '—'], [$missing->children()->eq(0)->attr('aria-hidden'), $missing->children()->eq(0)->text()]);
        static::assertSame(['jm-visually-hidden', 'this transport cannot count'], [$missing->children()->eq(1)->attr('class'), $missing->children()->eq(1)->text()]);
        static::assertSame('— this transport cannot count', $missing->text());
        static::assertCount(0, $figures->eq(2)->filter('dd')->children());
        static::assertSame('—', $figures->eq(2)->filter('dd')->text());
        static::assertCount(1, $crawler->filter('.jm-tally [aria-hidden]'));
    }

    public function testATallyBeingCountedShowsItsWordWithoutTagAndMarksItself(): void
    {
        $counting = Block::tally(new Tally('Queues', status: 'Counting…', definition: 'The messages waiting in each transport are being counted.'));
        $crawler = new Crawler($this->screen($counting->withReading()));
        $tally = $crawler->filter('.jm-tally');

        static::assertSame(['jm-tile jm-tally', 'The messages waiting in each transport are being counted.', ''], [$tally->attr('class'), $tally->attr('title'), $tally->attr('data-jm-reading')]);
        static::assertSame(['jm-tally__head', 'jm-tally__status'], $tally->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['p', 'Counting…'], [$tally->filter('.jm-tally__status')->nodeName(), $tally->filter('.jm-tally__status')->text()]);
        static::assertCount(0, $tally->filter('.jm-tag, dl, [data-jm-figure], .jm-visually-hidden'));
        static::assertCount(1, $crawler->filter('.jm-screen[data-jm-reading]'));
        static::assertCount(2, $crawler->filter('[data-jm-reading]'));
        static::assertCount(0, (new Crawler($this->screen($counting)))->filter('[data-jm-reading]'));
    }

    public function testATagThatStandsAloneFramesTheTallyAndTakesTheLineOfTheFigures(): void
    {
        $definition = 'The command counting the queues failed (exit code: 1). Next try in 48 s. Turn the count off with jmonitor.stack.symfony.messenger: false.';
        $crawler = new Crawler($this->screen(Block::tally(new Tally('Queues', tag: 'Not counted', tone: 'warn', definition: $definition))));
        $tally = $crawler->filter('.jm-tally');

        static::assertSame(['jm-tile jm-tally jm-tile--warn', $definition], [$tally->attr('class'), $tally->attr('title')]);
        static::assertSame(['Queues'], $tally->filter('.jm-tally__head')->children()->each(static fn(Crawler $child): string => $child->text()));
        static::assertSame(['span.jm-tag jm-tag--warn Not counted', 'span.jm-visually-hidden ' . $definition], $tally->filter('p.jm-tally__status')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertCount(1, $tally->filter('.jm-tag'));
        static::assertCount(0, $tally->filter('dl, [data-jm-figure], [data-jm-reading]'));

        $bare = new Crawler($this->screen(Block::tally(new Tally('Queues', tag: 'Not counted', tone: 'bad'))));

        static::assertSame('jm-tile jm-tally jm-tile--bad', $bare->filter('.jm-tally')->attr('class'));
        static::assertNull($bare->filter('.jm-tally')->attr('title'));
        static::assertSame(['jm-tag jm-tag--bad'], $bare->filter('.jm-tally__status')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-tally__head'], (new Crawler($this->screen(Block::tally(new Tally('Queues')))))->filter('.jm-tally')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
    }

    public function testAToneWithFiguresFramesTheTallyAndKeepsItsTagBesideTheLabelFollowedByItsDefinition(): void
    {
        $crawler = new Crawler($this->screen(Block::tally(new Tally('Queues', [new TallyFigure('async', '12')], tag: 'stale', tone: 'warn', definition: 'Could not be counted again: did not answer.'))));
        $tally = $crawler->filter('.jm-tally');

        static::assertSame(['jm-tile jm-tally jm-tile--warn', 'Could not be counted again: did not answer.'], [$tally->attr('class'), $tally->attr('title')]);
        static::assertSame(['jm-tile__label', 'jm-tag jm-tag--warn', 'jm-visually-hidden'], $tally->filter('.jm-tally__head')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame('stale', $tally->filter('.jm-tag')->text());
        static::assertSame('Could not be counted again: did not answer.', $tally->filter('.jm-tally__head > .jm-visually-hidden')->text());
        static::assertSame(['12'], $tally->filter('[data-jm-figure="async"]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')));
        static::assertCount(0, $tally->filter('.jm-tally__status'));
        static::assertCount(1, $tally->filter('.jm-visually-hidden'));
    }

    public function testATallyWithAWordAndATagKeepsItsTagBesideItsLabel(): void
    {
        $crawler = new Crawler($this->screen(Block::tally(new Tally('Queues', status: 'Counting…', tag: 'stale', tone: 'warn', definition: 'Why.'))));
        $tally = $crawler->filter('.jm-tally');

        static::assertSame(['jm-tally__head', 'jm-tally__status'], $tally->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-tile__label', 'jm-tag jm-tag--warn', 'jm-visually-hidden'], $tally->filter('.jm-tally__head')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame('Counting…', $tally->filter('.jm-tally__status')->text());
        static::assertCount(0, $tally->filter('.jm-tally__status')->children());
        static::assertCount(1, $tally->filter('.jm-tag'));
    }

    public function testATallyWithFiguresAndAWordShowsItsFigures(): void
    {
        $crawler = new Crawler($this->screen(Block::tally(new Tally('Queues', [new TallyFigure('async', '12')], 'Counting…', 'now'))));
        $tally = $crawler->filter('.jm-tally');

        static::assertSame(['jm-tally__head', 'jm-tally__figures'], $tally->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['12'], $tally->filter('[data-jm-figure="async"]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')));
        static::assertCount(0, $tally->filter('.jm-tally__status'));
        static::assertStringNotContainsString('Counting…', $tally->text());
        static::assertSame(['jm-tile__label', 'jm-tag'], $tally->filter('.jm-tally__head')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
    }

    public function testOnlyATagThatCarriesAToneIsFollowedByTheDefinitionForAScreenReader(): void
    {
        $figures = [new TallyFigure('async', '12')];

        foreach ([
            'a tone and figures' => [new Tally('Queues', $figures, tag: 'stale', tone: 'warn', definition: 'Why.'), 1],
            'a tone alone' => [new Tally('Queues', tag: 'Not counted', tone: 'bad', definition: 'Why.'), 1],
            'a tone without definition' => [new Tally('Queues', $figures, tag: 'stale', tone: 'warn'), 0],
            'no tone' => [new Tally('Queues', $figures, tag: 'now', definition: 'Why.'), 0],
            'no tone alone' => [new Tally('Queues', tag: 'now', definition: 'Why.'), 0],
            'no tag' => [new Tally('Queues', status: 'Counting…', definition: 'Why.'), 0],
        ] as $case => [$tally, $told]) {
            $crawler = new Crawler($this->screen(Block::tally($tally)));

            static::assertCount($told, $crawler->filter('.jm-tally .jm-visually-hidden'), $case);
            static::assertSame($tally->definition === '' ? null : 'Why.', $crawler->filter('.jm-tally')->attr('title'), $case);
        }
    }

    public function testATallyOfFiftyFiguresKeepsOneElementPerFigureAndALongNameWhole(): void
    {
        $long = str_pad('a_transport_with_a_very_long_name', 200, '_and_a_very_long_name');
        $figures = array_map(static fn(int $i): TallyFigure => new TallyFigure($i === 7 ? $long : 'transport_' . $i, (string) $i), range(1, 50));
        $crawler = new Crawler($this->screen(Block::tally(new Tally('Queues', $figures, tag: 'now'))));

        static::assertSame(200, \strlen($long));
        static::assertCount(50, $crawler->filter('.jm-tally dl > div.jm-tally__figure'));
        static::assertCount(50, $crawler->filter('.jm-tally dt'));
        static::assertCount(50, $crawler->filter('.jm-tally dd'));
        static::assertSame(array_map('strval', range(1, 50)), $crawler->filter('[data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')));
        static::assertSame($long, $crawler->filter('[data-jm-figure]')->eq(6)->attr('data-jm-figure'));
        static::assertSame($long, $crawler->filter('[data-jm-figure]')->eq(6)->filter('dt')->text());
        static::assertCount(1, $crawler->filter('.jm-tally'));
    }

    public function testTheTextsOfATallyAreEscaped(): void
    {
        $h = self::HOSTILE;
        $html = $this->screen(
            Block::tally(new Tally($h, [new TallyFigure($h, $h, $h), new TallyFigure($h, hint: $h)], tag: $h, definition: $h)),
            Block::tally(new Tally($h, status: $h, definition: $h)),
            Block::tally(new Tally($h, tag: $h, tone: 'warn', definition: $h)),
        );

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('"x', $html);
        static::assertSame(19, substr_count($html, '&lt;b&gt;&amp;&quot;x'));
        $crawler = new Crawler($html);
        static::assertSame([$h, $h], $crawler->filter('[data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')));
        static::assertSame([$h, $h, $h], $crawler->filter('.jm-tally')->each(static fn(Crawler $tally): string => (string) $tally->attr('title')));
        static::assertStringNotContainsString(' style=', $html);
    }

    public function testATallyEndsTheRowOfTilesOfATiledSectionOrStandsThereAlone(): void
    {
        $tally = Block::tally(new Tally('Queues', [new TallyFigure('async', '3')], tag: 'now'));
        $tiles = Block::tiles([new Tile('Sent', '667', 'Messages put in a transport.'), new Tile('Failed', '0')]);
        $table = Block::table(new Table('messages', 'Messages', [new Column('name', 'Name', false, 'name')], [new Row('k1', ['name' => new Cell('a')])], titled: false));
        $crawler = new Crawler($this->composed(
            Block::section(new Section('messages', 'Messages', 'Hidden.', [$tiles, $table], tiled: true, tallies: [$tally->withReading()])),
            Block::section(new Section('tasks', 'Scheduled tasks', 'Hidden.', [Block::tiles([])], tiled: true, tallies: [$tally, $tally])),
            Block::section(new Section('commands', 'Commands', 'Hidden.', [$tiles], tiled: true)),
        ));

        $messages = $crawler->filter('.jm-screen > section#jm-messages');
        static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit', 'jm-panel'], $messages->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-tile', 'jm-tile jm-tile--zero', 'jm-tile jm-tally'], $messages->filter('.jm-tiles')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame('', $messages->filter('.jm-tally')->attr('data-jm-reading'));
        static::assertSame('div', $messages->filter('.jm-tiles')->nodeName());
        static::assertNull($messages->filter('.jm-tiles')->attr('aria-label'));
        $tasks = $crawler->filter('.jm-screen > section#jm-tasks');
        static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit'], $tasks->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-tile jm-tally', 'jm-tile jm-tally'], $tasks->filter('.jm-tiles')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertCount(0, $tasks->filter('[data-jm-reading]'));
        static::assertSame(['jm-tile', 'jm-tile jm-tile--zero'], $crawler->filter('#jm-commands > .jm-tiles')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertCount(0, $crawler->filter('.jm-tiles--compact, .jm-section, .jm-section__empty, .jm-tiles .jm-tiles'));
        static::assertSame(['Background'], $crawler->filter('h1.jm-visually-hidden')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame(['Messages', 'Scheduled tasks', 'Commands'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
    }

    public function testATallyOfASectionWithAFrameIsARowOfItsOwnAboveItsFigures(): void
    {
        $tally = Block::tally(new Tally('Queues', [new TallyFigure('async', '3')], tag: 'now'));
        $table = Block::table($this->table([new Row('k1', ['name' => new Cell('a')])]));
        $crawler = new Crawler($this->composed(Block::section(new Section('messages', 'Messages', 'Work handed to Messenger.', [$tally, $table]))));

        $messages = $crawler->filter('.jm-screen > section#jm-messages');
        static::assertSame(['jm-section__header', 'jm-tiles jm-tiles--compact', 'jm-panel'], $messages->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-tile jm-tally'], $messages->children()->eq(1)->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame('div', $messages->children()->eq(1)->nodeName());
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
    }

    public function testAPageThatOpensOnASectionTiledWithoutTilesNamesItselfWithAHiddenHeadingUnlessACauseComesFirst(): void
    {
        $tally = Block::tally(new Tally('Queues', [new TallyFigure('async', '3')], tag: 'now'));
        $bare = Block::section(new Section('messages', 'Messages', 'Hidden.', [], tiled: true));
        $alone = Block::section(new Section('messages', 'Messages', 'Hidden.', [Block::tiles([])], tiled: true, tallies: [$tally]));

        foreach (['a tally alone' => $alone, 'a title alone' => $bare] as $case => $section) {
            $crawler = new Crawler($this->composed($section));

            static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()), $case);
            static::assertSame('jm-visually-hidden', $crawler->filter('h1')->attr('class'), $case);
            static::assertSame(['h1', 'section'], $crawler->filter('.jm-screen')->children()->each(static fn(Crawler $child): string => $child->nodeName()), $case);
            static::assertCount(0, $crawler->filter('.jm-heading'), $case);
            static::assertSame(['Messages'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()), $case);
        }
        static::assertSame(['jm-part__title'], (new Crawler($this->composed($bare)))->filter('#jm-messages')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));

        foreach ([BlockState::NoConnection, BlockState::StorageError, BlockState::RecordingDisabled, BlockState::BufferUnavailable] as $cause) {
            $crawler = new Crawler($this->composed(Block::unavailable(Block::TABLE, $cause), $alone));

            static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()), $cause->value);
            static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'), $cause->value);
            static::assertSame(['jm-heading', 'jm-state jm-state--' . (\in_array($cause, [BlockState::RecordingDisabled], true) ? 'info' : 'bad'), 'jm-part'], $crawler->filter('.jm-screen')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), $cause->value);
            static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit'], $crawler->filter('#jm-messages')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), $cause->value);
            static::assertCount(1, $crawler->filter('#jm-messages .jm-tiles > .jm-tally'), $cause->value);
            static::assertCount(0, $crawler->filter('.jm-visually-hidden'), $cause->value);
        }
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfATally(): void
    {
        $tallies = [
            Block::tally(new Tally('Queues', [new TallyFigure('async', '3'), new TallyFigure('events', hint: 'this transport cannot count')], tag: 'now', definition: 'Messages waiting in each transport.'))->withReading(),
            Block::tally(new Tally('Queues', status: 'Counting…', definition: 'Being counted.')),
            Block::tally(new Tally('Queues', tag: 'Not counted', tone: 'warn', definition: 'No reason given.')),
        ];
        $tiles = Block::tiles([new Tile('Sent', '667'), new Tile('Failed', '2', tag: new Tag('Critical', 'bad'), sort: 'messages.problems')]);
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', Space::Application, [new StubSection('messages')]);

        foreach ([
            'alone on a page' => $tallies,
            'in a row of tiles' => [Block::section(new Section('messages', 'Messages', '', [$tiles], tiled: true, tallies: $tallies))],
            'alone in a row' => [Block::section(new Section('messages', 'Messages', '', [Block::tiles([])], tiled: true, tallies: $tallies))],
            'in a frame' => [Block::section(new Section('messages', 'Messages', 'Summary.', $tallies))],
        ] as $case => $blocks) {
            $context = ['page' => new Page($screen, $blocks, Period::OneHour, '', '', []), 'path' => 'background', 'badges' => [], 'screens' => ['background']];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertSame(3, substr_count($expected, 'class="jm-tile jm-tally'), $case);
            static::assertSame(1, substr_count($expected, ' data-jm-reading>') - 1, $case);
            static::assertStringContainsString('data-jm-figure="events" data-jm-value="" title="this transport cannot count"', $expected, $case);
            foreach (['a string', ['background'], new \ArrayObject(['label' => 'x', 'figures' => [], 'status' => 'x', 'tag' => 'x', 'tone' => 'bad', 'definition' => 'x', 'name' => 'x', 'value' => 'x', 'hint' => 'x', 'muted' => true, 'missing' => true, 'content' => null, 'reading' => true, 'tallies' => [], 'tiled' => false, 'id' => 'x', 'title' => 'x', 'summary' => 'x', 'blocks' => [], 'empty' => null]), new \stdClass(), true, false, null] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tally', 'reading', 'alone', 'figure', 'ending', 'block', 'section', 'part', 'row', 'fit', 'inner', 'tile', 'tag', 'opening', 'lead_titles', 'title_id', 'page_title', 'screens'], $global)), $case);
            }
        }
    }

    public function testAComponentTileWithAPathIsOneLinkToItsDetailAndOneWithoutIsNot(): void
    {
        $html = $this->screen(Block::componentTiles(new ComponentTiles([
            new ComponentTile('mysql.main', 'MySQL · main', 'ok', [new Vital('Connections', '9 / 151')], [], 'MySQL 8.4.3', 'stack/mysql', ['instance' => 'main'], 'db.internal:3306 · 2 connections', readAt: 1800000000),
            new ComponentTile('php', 'PHP', 'ok', [new Vital('OPcache memory', '38.2 %')], version: '8.5.13'),
        ])));
        $crawler = new Crawler($html);
        $row = $crawler->filter('.jm-screen > div.jm-ctiles > section.jm-ctiles__row');
        $tiles = $row->children();

        static::assertSame('Components', $row->attr('aria-label'));
        static::assertSame(['section'], $crawler->filter('.jm-ctiles')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame(['a', 'div'], $tiles->each(static fn(Crawler $tile): string => $tile->nodeName()));
        static::assertSame(['jm-tile jm-ctile', 'jm-tile jm-ctile'], $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));
        static::assertSame(
            ['jm-component-mysql.main', '/host/page/stack/mysql?menu=3&instance=main', 'db.internal:3306 · 2 connections', 'mysql.main', 'ok', '1800000000', null],
            array_map($tiles->eq(0)->attr(...), ['id', 'href', 'title', 'data-jm-component', 'data-jm-verdict', 'data-jm-read-at', 'data-jm-reading']),
        );
        static::assertSame(
            [null, null, null, 'php', 'ok', null, null],
            array_map($tiles->eq(1)->attr(...), ['id', 'href', 'title', 'data-jm-component', 'data-jm-verdict', 'data-jm-read-at', 'data-jm-reading']),
        );
        static::assertCount(1, $crawler->filter('.jm-ctiles a'), 'the tile is the only link: nothing inside it is one');
        static::assertCount(0, $crawler->filter('.jm-ctiles [id] [id]'));
        static::assertSame(['Stack'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertStringNotContainsString(' style=', $html);
    }

    public function testAComponentTileShowsItsNameThenItsVersionThenItsFiguresThenItsLines(): void
    {
        $crawler = new Crawler($this->screen(Block::componentTiles(new ComponentTiles([
            new ComponentTile('redis.cache', 'Redis · cache', 'bad', [new Vital('Memory', '38.2 MB', 'of 256 MB')], [new ComponentLine('redis.end_of_life', 'Critical', 'bad', 'Redis 8.4.0 has reached its end of life')], 'Redis 8.4.0', 'stack/redis'),
            new ComponentTile('symfony', 'Symfony', 'ok'),
        ]))));
        $tile = $crawler->filter('[data-jm-component="redis.cache"]');
        $bare = $crawler->filter('[data-jm-component="symfony"]');

        static::assertSame(['div.jm-ctile__head', 'dl.jm-ctile__figures', 'p.jm-ctile__line'], $tile->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['h2.jm-ctile__name Redis · cache', 'span.jm-ctile__version Redis 8.4.0'], $tile->filter('.jm-ctile__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame('Redis · cache Redis 8.4.0 Memory 38.2 MB Critical Redis 8.4.0 has reached its end of life', $tile->text());
        static::assertSame(['div.jm-ctile__head'], $bare->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['h2.jm-ctile__name Symfony'], $bare->filter('.jm-ctile__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame(['Redis · cache', 'Symfony'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
    }

    public function testAFigureOfAComponentTileNamesItsLabelAndItsValueAndTellsItsHintOnHover(): void
    {
        $crawler = new Crawler($this->screen(Block::componentTiles(new ComponentTiles([
            new ComponentTile('mysql.main', 'MySQL · main', 'ok', [new Vital('Connections', '9 / 151'), new Vital('Queries', '8.4 q/s', 'over the last 14 s'), new Vital('Buffer pool hit rate', '99.9 %', 'since the server started')], path: 'stack/mysql', hint: 'db.internal:3306'),
        ]))));
        $figures = $crawler->filter('[data-jm-component="mysql.main"] > dl.jm-ctile__figures > div');

        static::assertSame(['jm-ctile__figure', 'jm-ctile__figure', 'jm-ctile__figure'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertSame(
            [['Connections', '9 / 151', null], ['Queries', '8.4 q/s', 'over the last 14 s'], ['Buffer pool hit rate', '99.9 %', 'since the server started']],
            $figures->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title')]),
        );
        static::assertSame(
            [['dt.jm-tile__label Connections', 'dd.jm-tile__value jm-ctile__value 9 / 151'], ['dt.jm-tile__label Queries', 'dd.jm-tile__value jm-ctile__value 8.4 q/s'], ['dt.jm-tile__label Buffer pool hit rate', 'dd.jm-tile__value jm-ctile__value 99.9 %']],
            $figures->each(static fn(Crawler $figure): array => $figure->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text())),
        );
        static::assertSame('db.internal:3306', $crawler->filter('[data-jm-component="mysql.main"]')->attr('title'));
        static::assertCount(0, $crawler->filter('.jm-ctile .jm-visually-hidden, .jm-ctile [aria-hidden], .jm-ctile__figure--zero, .jm-ctile__reading, .jm-ctile__line'));
        static::assertStringNotContainsString('over the last 14 s', $crawler->filter('.jm-ctiles')->text(), 'a hint is only read on hover');
    }

    public function testAFigureAtZeroWithoutValueOrBeingReadIsMutedAndADashSaysItsReasonToAScreenReader(): void
    {
        $crawler = new Crawler($this->screen(Block::componentTiles(new ComponentTiles([
            new ComponentTile('frankenphp', 'FrankenPHP', 'ok', [
                new Vital('Threads', '2 / 8'),
                new Vital('Queue', '0'),
                new Vital('Requests', Tile::NO_VALUE, 'at the next refresh'),
                new Vital('Workers', Tile::NO_VALUE),
                new Vital('Flex recipes', 'Reading…'),
            ]),
        ]))));
        $figures = $crawler->filter('[data-jm-component="frankenphp"] dl > div');

        static::assertSame(
            ['jm-ctile__figure', 'jm-ctile__figure jm-ctile__figure--zero', 'jm-ctile__figure jm-ctile__figure--zero', 'jm-ctile__figure jm-ctile__figure--zero', 'jm-ctile__figure jm-ctile__figure--zero jm-ctile__figure--reading'],
            $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')),
        );
        static::assertSame(
            [['Threads', '2 / 8', null], ['Queue', '0', null], ['Requests', '', 'at the next refresh'], ['Workers', '', null], ['Flex recipes', '', null]],
            $figures->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title')]),
        );
        $missing = $figures->eq(2)->filter('dd');
        static::assertSame(['span', 'span'], $missing->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame(['true', '—'], [$missing->children()->eq(0)->attr('aria-hidden'), $missing->children()->eq(0)->text()]);
        static::assertSame(['jm-visually-hidden', 'at the next refresh'], [$missing->children()->eq(1)->attr('class'), $missing->children()->eq(1)->text()]);
        static::assertSame('— at the next refresh', $missing->text());
        static::assertCount(0, $figures->eq(3)->filter('dd')->children());
        static::assertSame(['0', '—', 'Reading…'], [$figures->eq(1)->filter('dd')->text(), $figures->eq(3)->filter('dd')->text(), $figures->eq(4)->filter('dd')->text()]);
        static::assertCount(1, $crawler->filter('.jm-ctile [aria-hidden]'));
        static::assertNull($crawler->filter('[data-jm-component="frankenphp"]')->attr('data-jm-reading'), 'one figure being read does not make the tile a tile never read');
    }

    public function testAComponentTileNeverReadSaysReadingInPlaceOfItsFiguresAndMarksItself(): void
    {
        $crawler = new Crawler($this->screen(Block::componentTiles(new ComponentTiles([
            new ComponentTile('mysql.main', 'MySQL · main', 'unknown', path: 'stack/mysql', reading: true),
            new ComponentTile('redis', 'Redis', 'unknown', [new Vital('Memory', 'Reading…'), new Vital('Hit rate', 'Reading…')], reading: true),
            new ComponentTile('php', 'PHP', 'unknown'),
        ]))));
        $waiting = $crawler->filter('[data-jm-component="mysql.main"]');
        $figured = $crawler->filter('[data-jm-component="redis"]');

        static::assertSame(['', 'unknown', null], [$waiting->attr('data-jm-reading'), $waiting->attr('data-jm-verdict'), $waiting->attr('data-jm-read-at')]);
        static::assertSame(['div.jm-ctile__head', 'p.jm-ctile__reading'], $waiting->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame('MySQL · main Reading…', $waiting->text());
        static::assertSame('', $figured->attr('data-jm-reading'));
        static::assertSame(['div.jm-ctile__head', 'dl.jm-ctile__figures'], $figured->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertCount(2, $figured->filter('.jm-ctile__figure--zero.jm-ctile__figure--reading'));
        static::assertSame('PHP', $crawler->filter('[data-jm-component="php"]')->text(), 'a tile without figures that is not being read says nothing in their place');
        static::assertCount(2, $crawler->filter('.jm-ctile[data-jm-reading]'));
        static::assertCount(1, $crawler->filter('.jm-ctile__reading'));
        static::assertNull($crawler->filter('.jm-screen')->attr('data-jm-reading'), 'the page only asks for its rest when the block says so');
        static::assertSame('', (new Crawler($this->screen(Block::componentTiles(new ComponentTiles([new ComponentTile('php', 'PHP', 'ok')]))->withReading())))->filter('.jm-screen')->attr('data-jm-reading'));
    }

    public function testEachLineOfAComponentTileCarriesItsWordAndTheFirstOneFramesTheTile(): void
    {
        $refused = 'An exception occurred in the driver: SQLSTATE[HY000] [2002] Connection refused';
        $crawler = new Crawler($this->screen(Block::componentTiles(new ComponentTiles([
            new ComponentTile('php', 'PHP', 'bad', [new Vital('OPcache memory', '92.4 %')], [
                new ComponentLine('php.end_of_life', 'Critical', 'bad', 'PHP 8.1.2 has reached its end of life'),
                new ComponentLine('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full'),
            ]),
            new ComponentTile('symfony', 'Symfony', 'warn', [new Vital('Debug', 'on')], [new ComponentLine('symfony.security_only', 'Warning', 'warn', 'Symfony 7.3 only receives security fixes')]),
            new ComponentTile('mysql.main', 'MySQL · main', 'bad', lines: [new ComponentLine('mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', $refused)], path: 'stack/mysql', hint: 'db.internal:3306'),
            new ComponentTile('frankenphp', 'FrankenPHP', 'unknown', lines: [new ComponentLine('frankenphp.failed', 'Unknown', 'unknown', 'FrankenPHP could not be read', 'It answered HTTP 404.')]),
            new ComponentTile('redis', 'Redis', 'bad', [new Vital('Memory', '38.2 MB')]),
        ]))));
        $class = static fn(string $id): ?string => $crawler->filter('[data-jm-component="' . $id . '"]')->attr('class');
        $lines = static fn(string $id): array => $crawler->filter('[data-jm-component="' . $id . '"] > p.jm-ctile__line')->each(static fn(Crawler $line): array => [
            $line->attr('data-jm-check'),
            $line->attr('data-jm-severity'),
            $line->attr('title'),
            $line->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()),
        ]);

        static::assertSame(['jm-tile jm-ctile jm-tile--bad', 'jm-tile jm-ctile jm-tile--warn', 'jm-tile jm-ctile jm-tile--bad', 'jm-tile jm-ctile jm-tile--unknown', 'jm-tile jm-ctile'], array_map($class, ['php', 'symfony', 'mysql.main', 'frankenphp', 'redis']));
        static::assertSame([
            ['php.end_of_life', 'bad', null, ['span.jm-tag jm-tag--bad Critical', 'span.jm-ctile__title PHP 8.1.2 has reached its end of life']],
            ['php.opcache_memory', 'warn', null, ['span.jm-tag jm-tag--warn Warning', 'span.jm-ctile__title OPcache memory is 92.4 % full']],
        ], $lines('php'));
        static::assertSame([['mysql.failed', 'bad', $refused, ['span.jm-tag jm-tag--bad Critical', 'span.jm-ctile__title MySQL cannot be reached', 'span.jm-visually-hidden ' . $refused]]], $lines('mysql.main'));
        static::assertSame([['frankenphp.failed', 'unknown', 'It answered HTTP 404.', ['span.jm-tag jm-tag--unknown Unknown', 'span.jm-ctile__title FrankenPHP could not be read', 'span.jm-visually-hidden It answered HTTP 404.']]], $lines('frankenphp'));
        static::assertSame([], $lines('redis'), 'a verdict without a line frames nothing');
        static::assertSame('bad', $crawler->filter('[data-jm-component="redis"]')->attr('data-jm-verdict'));
        static::assertSame('MySQL · main Critical MySQL cannot be reached ' . $refused, $crawler->filter('[data-jm-component="mysql.main"]')->text());
        static::assertSame('db.internal:3306', $crawler->filter('[data-jm-component="mysql.main"]')->attr('title'));
        static::assertCount(5, $crawler->filter('.jm-ctile__line'));
        static::assertSame(5, $crawler->filter('.jm-ctile__line > .jm-tag')->reduce(static fn(Crawler $tag): bool => trim($tag->text()) !== '')->count(), 'a tone is never told by its colour alone');
        static::assertCount(0, $crawler->filter('.jm-ctile .jm-mark, .jm-ctile code, .jm-ctile a'));
    }

    public function testTheFootOfTheComponentTilesTellsWhatWasLeftOutThenWhatWasNotDetected(): void
    {
        $tile = new ComponentTile('php', 'PHP', 'ok');
        $absent = [new AbsentComponent('PostgreSQL', 'No PostgreSQL Doctrine connection found.'), new AbsentComponent('Web server', 'FrankenPHP, Apache and Nginx were not found serving this page')];
        $foot = fn(ComponentTiles $row): Crawler => (new Crawler($this->screen(Block::componentTiles($row))))->filter('.jm-screen > .jm-ctiles');
        $parts = static fn(Crawler $block): array => $block->filter('p.jm-ctiles__foot')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text());

        $both = $foot(new ComponentTiles([$tile], '2 more connections', $absent));
        static::assertSame(['section', 'p'], $both->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame([
            'span.jm-ctiles__more 2 more connections',
            'span.jm-ctiles__label Not detected',
            'span.jm-ctiles__absent PostgreSQL No PostgreSQL Doctrine connection found.',
            'span.jm-ctiles__absent Web server FrankenPHP, Apache and Nginx were not found serving this page',
        ], $parts($both));
        static::assertSame(
            [['No PostgreSQL Doctrine connection found.', 'span.jm-visually-hidden No PostgreSQL Doctrine connection found.'], ['FrankenPHP, Apache and Nginx were not found serving this page', 'span.jm-visually-hidden FrankenPHP, Apache and Nginx were not found serving this page']],
            $both->filter('.jm-ctiles__absent')->each(static fn(Crawler $name): array => [$name->attr('title'), ...$name->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text())]),
        );
        static::assertNull($both->filter('.jm-ctiles__foot')->closest('section'), 'the foot stands under the row, outside the region of the tiles');

        static::assertSame(['span.jm-ctiles__more 1 more server'], $parts($foot(new ComponentTiles([$tile], '1 more server'))));
        static::assertSame(['span.jm-ctiles__label Not detected', 'span.jm-ctiles__absent PostgreSQL No PostgreSQL Doctrine connection found.'], $parts($foot(new ComponentTiles([$tile], absent: [$absent[0]]))));

        $bare = $foot(new ComponentTiles([$tile]));
        static::assertSame(['section'], $bare->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertStringNotContainsString('Not detected', $bare->text());

        $alone = $foot(new ComponentTiles([], absent: $absent));
        static::assertSame(['p'], $alone->children()->each(static fn(Crawler $child): string => $child->nodeName()), 'without a tile, the line stands alone: no empty region');
        static::assertSame('Not detected PostgreSQL No PostgreSQL Doctrine connection found. Web server FrankenPHP, Apache and Nginx were not found serving this page', $alone->text());

        static::assertSame('', trim($this->render('block/component_tiles.html.twig', ['block' => Block::componentTiles(new ComponentTiles([]))])));
        static::assertCount(0, $foot(new ComponentTiles([])));
    }

    public function testTheIdOfALinkedComponentTileIsMadeOfItsIdentifierAndIsValidWhateverItHolds(): void
    {
        $ids = ['mysql.main', 'mysql.reports', 'mysql.read:replica 1', 'mysql.it\'s "quoted"', 'mysql.a b', 'mysql.a_b', 'mysql.a%20b', 'mysql.<b>&', 'mysql.é', 'php'];
        $tiles = array_map(static fn(string $id): ComponentTile => new ComponentTile($id, 'MySQL', 'ok', path: 'stack/mysql', query: ['instance' => $id]), $ids);
        $render = fn(ComponentTile ...$shown): Crawler => new Crawler($this->screen(Block::componentTiles(new ComponentTiles(array_values($shown)))));
        $crawler = $render(...$tiles);
        $found = $crawler->filter('a.jm-ctile')->each(static fn(Crawler $tile): string => (string) $tile->attr('id'));

        static::assertSame(
            ['jm-component-mysql.main', 'jm-component-mysql.reports', 'jm-component-mysql.read%3Areplica%201', 'jm-component-mysql.it%27s%20%22quoted%22', 'jm-component-mysql.a%20b', 'jm-component-mysql.a_b', 'jm-component-mysql.a%2520b', 'jm-component-mysql.%3Cb%3E%26', 'jm-component-mysql.%C3%A9', 'jm-component-php'],
            $found,
        );
        static::assertSame($found, array_values(array_unique($found)), 'two instances of one component never share an id');
        foreach ($found as $id) {
            static::assertMatchesRegularExpression('/^[A-Za-z][A-Za-z0-9._%-]*$/', $id);
        }
        static::assertSame($ids, $crawler->filter('a.jm-ctile')->each(static fn(Crawler $tile): string => (string) $tile->attr('data-jm-component')), 'the identifier itself is kept whole beside it');
        $all = $crawler->filter('[id]')->each(static fn(Crawler $element): string => (string) $element->attr('id'));
        static::assertSame($all, array_values(array_unique($all)));

        $fewer = $render($tiles[1], $tiles[9]);
        static::assertSame(['jm-component-mysql.reports', 'jm-component-php'], $fewer->filter('a.jm-ctile')->each(static fn(Crawler $tile): string => (string) $tile->attr('id')), 'a tile keeps its id when another one leaves before it');
        static::assertSame($crawler->filter('a.jm-ctile')->eq(1)->attr('href'), $fewer->filter('a.jm-ctile')->eq(0)->attr('href'));
        static::assertNull($render(new ComponentTile('mysql.main', 'MySQL', 'ok'))->filter('.jm-ctile')->attr('id'), 'only a link takes the focus, so only a link carries an id');
    }

    public function testALongNameALongVersionAndManyTilesKeepOneElementEach(): void
    {
        $instance = str_pad('reporting_read_replica_with_a_very_long_name', 64, '_and_a_longer_one');
        $version = 'PostgreSQL 17.2 (Debian 17.2-1.pgdg120+1) on x86_64-pc-linux-gnu';
        $sentence = str_repeat('The cache of compiled scripts is nearly full and new scripts are compiled on every request. ', 3);
        $tiles = array_map(static fn(int $i): ComponentTile => new ComponentTile('postgresql.' . ($i === 3 ? $instance : 'pg_' . $i), 'PostgreSQL · ' . ($i === 3 ? $instance : 'pg_' . $i), 'warn', [new Vital('Connections', (string) $i)], [new ComponentLine('postgresql.connections', 'Warning', 'warn', trim($sentence))], $version, 'stack/postgresql', ['instance' => $i === 3 ? $instance : 'pg_' . $i]), range(1, 8));
        $crawler = new Crawler($this->screen(Block::componentTiles(new ComponentTiles($tiles))));

        static::assertSame(64, \strlen($instance));
        static::assertCount(8, $crawler->filter('section.jm-ctiles__row > a.jm-ctile'));
        static::assertSame('PostgreSQL · ' . $instance, $crawler->filter('.jm-ctile__name')->eq(2)->text());
        static::assertSame('jm-component-postgresql.' . $instance, $crawler->filter('a.jm-ctile')->eq(2)->attr('id'));
        static::assertSame($version, $crawler->filter('.jm-ctile__version')->eq(2)->text());
        static::assertSame(trim($sentence), $crawler->filter('.jm-ctile__title')->eq(2)->text());
        static::assertCount(8, $crawler->filter('.jm-ctile__line'));
        static::assertSame(array_map('strval', range(1, 8)), $crawler->filter('[data-jm-figure="Connections"]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')));
    }

    public function testAPageThatOpensOnTheTilesOfTheComponentsNamesItselfWithAHiddenHeadingUnlessANoticeComesFirst(): void
    {
        $subnav = Block::subnav(new SubNav('Stack', [new SubNavItem('All components', 'stack', true), new SubNavItem('PHP', 'stack/php')], 'web-1'));
        $tiles = Block::componentTiles(new ComponentTiles([new ComponentTile('php', 'PHP', 'ok', [new Vital('OPcache memory', '38.2 %')], path: 'stack/php')], absent: [new AbsentComponent('Redis', 'No Redis DSN found.')]));
        $notice = Block::notice(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown.'));
        $absent = Block::componentTiles(new ComponentTiles([], absent: [new AbsentComponent('Symfony', 'No kernel')]));
        $page = fn(Block ...$blocks): Crawler => new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('stack'), array_values($blocks), null, '', '', []), 'path' => 'stack', 'badges' => []]));

        foreach (['after the tabs' => $page($subnav, $tiles), 'reading' => $page($subnav, $tiles->withReading()), 'without tabs' => $page($tiles)] as $case => $crawler) {
            static::assertSame(['jm-visually-hidden'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => (string) $h1->attr('class')), $case);
            static::assertSame('Stack', $crawler->filter('h1')->text(), $case);
            static::assertCount(0, $crawler->filter('.jm-heading, .jm-heading__text'), $case);
            static::assertSame('jm-ctiles', $crawler->filter('h1')->nextAll()->first()->attr('class'), $case);
            static::assertSame(['PHP'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()), $case);
        }

        foreach (['a notice first' => $page($subnav, $notice, $tiles), 'no component' => $page($subnav, $notice, $absent), 'a notice alone' => $page($subnav, $notice), 'the absent components alone' => $page($subnav, $absent), 'another block first' => $page($subnav, Block::checks(new CheckList([])), $tiles)] as $case => $crawler) {
            static::assertSame(['jm-heading__title'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => (string) $h1->attr('class')), $case);
            static::assertSame('Stack', $crawler->filter('.jm-heading > h1')->text(), $case);
            static::assertSame('Stub heading.', $crawler->filter('.jm-heading > p.jm-heading__text')->text(), $case);
            static::assertCount(0, $crawler->filter('h1.jm-visually-hidden'), $case);
        }
    }

    public function testTilesOfTheComponentsThatAreNotReadyKeepTheVisibleTitleOfThePage(): void
    {
        $subnav = Block::subnav(new SubNav('Stack', [new SubNavItem('All components', 'stack', true)], 'web-1'));

        foreach ([BlockState::Error, BlockState::Reading, BlockState::Empty] as $state) {
            $crawler = new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('stack'), [$subnav, Block::unavailable(Block::COMPONENT_TILES, $state, 'The components could not be shown', 'Why.')], null, '', '', []), 'path' => 'stack', 'badges' => []]));

            static::assertSame(['jm-heading__title'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => (string) $h1->attr('class')), $state->value);
            static::assertSame('Stack', $crawler->filter('.jm-heading > h1')->text(), $state->value);
            static::assertCount(1, $crawler->filter('.jm-screen > .jm-heading + .jm-state'), $state->value);
            static::assertCount(0, $crawler->filter('.jm-ctiles, h1.jm-visually-hidden'), $state->value);
        }
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfTheComponentTiles(): void
    {
        $rows = [
            'every state' => new ComponentTiles([
                new ComponentTile('mysql.main', 'MySQL · main', 'bad', [new Vital('Connections', '9 / 151', 'of 151'), new Vital('Queries', Tile::NO_VALUE, 'at the next refresh'), new Vital('Queue', '0')], [new ComponentLine('mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', 'Connection refused'), new ComponentLine('mysql.connections', 'Warning', 'warn', 'Connections near the limit')], 'MySQL 8.4.3', 'stack/mysql', ['instance' => 'main'], 'db.internal:3306', false, 1800000000),
                new ComponentTile('redis', 'Redis', 'unknown', reading: true),
                new ComponentTile('php', 'PHP', 'ok', [new Vital('OPcache memory', '38.2 %')]),
            ], '2 more connections', [new AbsentComponent('PostgreSQL', 'No PostgreSQL Doctrine connection found.')]),
            'absent components alone' => new ComponentTiles([], absent: [new AbsentComponent('PostgreSQL', 'No PostgreSQL Doctrine connection found.')]),
            'a sentence alone' => new ComponentTiles([new ComponentTile('php', 'PHP', 'ok')], '1 more server'),
        ];
        $names = ['row', 'footed', 'tile', 'element', 'figure', 'line', 'absent', 'block', 'section', 'page_title', 'opening', 'lead_titles', 'screens', 'path', 'card', 'components', 'tiles', 'more', 'reading', 'tone', 'hint'];

        foreach ($rows as $case => $row) {
            $context = ['page' => new Page(new StubBlockScreen('stack'), [Block::componentTiles($row)->withReading()], null, '', '', []), 'path' => 'stack', 'badges' => []];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('class="jm-ctiles"', $expected, $case);
            foreach (['a string', ['stack'], new \ArrayObject(['tiles' => [], 'more' => 'x', 'absent' => [], 'id' => 'x', 'name' => 'x', 'verdict' => 'bad', 'figures' => [], 'lines' => [], 'version' => 'x', 'path' => 'x', 'query' => [], 'hint' => 'x', 'reading' => true, 'readAt' => 1, 'tone' => 'bad', 'label' => 'x', 'value' => 'x', 'muted' => true, 'missing' => true, 'read' => false, 'word' => 'x', 'title' => 'x', 'cause' => 'x', 'reason' => 'x', 'content' => null]), new \stdClass(), true, false, null] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys($names, $global)), $case . ' ' . get_debug_type($global));
            }
        }
    }

    public function testTheTextsOfTheComponentTilesAreEscapedInEveryPlace(): void
    {
        $h = self::HOSTILE;
        $html = $this->screen(Block::componentTiles(new ComponentTiles([
            new ComponentTile($h, $h, 'bad', [new Vital($h, $h, $h), new Vital($h, Tile::NO_VALUE, $h)], [new ComponentLine($h, $h, 'bad', $h, $h)], $h, $h, [$h => $h], $h, false, 1800000000),
        ], $h, [new AbsentComponent($h, $h)])));
        $crawler = new Crawler($html);

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('"x', $html);
        static::assertSame(23, substr_count($html, '&lt;b&gt;&amp;&quot;x'));
        static::assertSame('jm-component-%3Cb%3E%26%22x', $crawler->filter('a.jm-ctile')->attr('id'));
        static::assertSame([$h, $h, $h], [$crawler->filter('.jm-ctile')->attr('data-jm-component'), $crawler->filter('.jm-ctile')->attr('title'), $crawler->filter('.jm-ctile__line')->attr('data-jm-check')]);
        static::assertSame([[$h, $h, $h], [$h, '', $h]], $crawler->filter('[data-jm-figure]')->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title')]));
        static::assertSame([$h, $h], [$crawler->filter('.jm-ctile__line')->attr('title'), $crawler->filter('.jm-ctiles__absent')->attr('title')]);
        static::assertStringNotContainsString(' style=', $html);
    }

    public function testTheHeadOfAComponentShowsItsNameItsVersionThenItsNotesOnOneLine(): void
    {
        $html = $this->screen(Block::componentHead(new ComponentHead('mysql.default', 'MySQL · default', 'ok', 'MySQL 8.4.3', 'MySQL Community Server - GPL', ['db.internal:3306', 'read 2 min ago'], readAt: 1800000000)));
        $crawler = new Crawler($html);
        $head = $crawler->filter('.jm-screen > div.jm-chead');

        static::assertCount(1, $head);
        static::assertSame(
            ['mysql.default', 'ok', '1800000000', null],
            array_map($head->attr(...), ['data-jm-component', 'data-jm-verdict', 'data-jm-read-at', 'data-jm-reading']),
        );
        static::assertSame(['div.jm-chead__line'], $head->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(
            ['h1.jm-chead__name MySQL · default', 'span.jm-chead__version MySQL 8.4.3', 'span.jm-chead__note db.internal:3306', 'span.jm-chead__note read 2 min ago'],
            $head->filter('.jm-chead__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()),
        );
        static::assertSame('MySQL Community Server - GPL', $head->filter('.jm-chead__version')->attr('title'));
        static::assertSame([null, null, null], $head->filter('.jm-chead__name, .jm-chead__note')->each(static fn(Crawler $part): ?string => $part->attr('title')));
        static::assertSame('MySQL · default MySQL 8.4.3 db.internal:3306 read 2 min ago', $head->text());
        static::assertStringNotContainsString('MySQL Community Server', $head->text(), 'the comment of the version is only read on hover');
        static::assertSame(['MySQL · default'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(0, $head->filter('a, [id], .jm-mark, .jm-tag, .jm-chead__reading'));
        static::assertStringNotContainsString(' style=', $html);
    }

    public function testTheHeadOfAComponentGoesWithoutVersionNoteOrTimeOfReadingUnlessGiven(): void
    {
        $crawler = new Crawler($this->screen(
            Block::componentHead(new ComponentHead('php', 'PHP', 'warn')),
            Block::componentHead(new ComponentHead('symfony', 'Symfony', 'bad', '8.1.12')),
        ));
        $bare = $crawler->filter('[data-jm-component="php"]');
        $versioned = $crawler->filter('[data-jm-component="symfony"]');

        static::assertSame(['h1.jm-chead__name PHP'], $bare->filter('.jm-chead__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame(['warn', null, null], array_map($bare->attr(...), ['data-jm-verdict', 'data-jm-read-at', 'data-jm-reading']));
        static::assertSame(['h2.jm-chead__name Symfony', 'span.jm-chead__version 8.1.12'], $versioned->filter('.jm-chead__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame(['bad', null], [$versioned->attr('data-jm-verdict'), $versioned->filter('.jm-chead__version')->attr('title')]);
    }

    public function testTheNameOfAHeadIsTheTitleOfThePageOnlyWhenItsCallerSaysSo(): void
    {
        $block = Block::componentHead(new ComponentHead('php', 'PHP', 'ok', '8.5.13'));
        $names = fn(bool $titles): array => (new Crawler($this->render('block/component_head.html.twig', ['block' => $block, 'page_title' => $titles])))
            ->filter('.jm-chead__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text());

        static::assertSame(['h1.jm-chead__name PHP', 'span.jm-chead__version 8.5.13'], $names(true));
        static::assertSame(['h2.jm-chead__name PHP', 'span.jm-chead__version 8.5.13'], $names(false));

        $page = new Crawler($this->screen($block, $block));
        static::assertSame(['PHP'], $page->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()), 'only the first head titles the page');
        static::assertSame(['PHP'], $page->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
    }

    public function testAHeadNeverReadSaysReadingUnderItsLineAndMarksItself(): void
    {
        $waiting = Block::componentHead(new ComponentHead('redis.cache', 'Redis · redis:6379', 'unknown', reading: true));
        $crawler = new Crawler($this->screen($waiting, Block::componentHead(new ComponentHead('php', 'PHP', 'ok', '8.5.13', readAt: 1800000000))));
        $head = $crawler->filter('[data-jm-component="redis.cache"]');

        static::assertSame(['', 'unknown', null], array_map($head->attr(...), ['data-jm-reading', 'data-jm-verdict', 'data-jm-read-at']));
        static::assertSame(['div.jm-chead__line', 'p.jm-chead__reading'], $head->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['h1.jm-chead__name'], $head->filter('.jm-chead__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(Vital::READING, $head->filter('.jm-chead__reading')->text());
        static::assertSame('Redis · redis:6379 Reading…', $head->text());
        static::assertCount(1, $crawler->filter('.jm-chead[data-jm-reading]'));
        static::assertCount(1, $crawler->filter('.jm-chead__reading'));
        static::assertNull($crawler->filter('.jm-screen')->attr('data-jm-reading'), 'the page only asks for its rest when the block says so');
        static::assertSame('', (new Crawler($this->screen($waiting->withReading())))->filter('.jm-screen')->attr('data-jm-reading'));
        static::assertNull((new Crawler($this->screen(Block::componentHead(new ComponentHead('php', 'PHP', 'ok'))->withReading())))->filter('.jm-chead')->attr('data-jm-reading'), 'a head that was read is not marked, whatever the page still reads');
    }

    public function testALongNameAndALongVersionOfAHeadKeepOneElementEach(): void
    {
        $name = str_pad('reporting_read_replica_with_a_very_long_name', 64, '_and_a_longer_one');
        $version = str_pad('PostgreSQL 17.2 (Debian 17.2-1.pgdg120+1) on x86_64', 60, '-pc-linux-gnu');
        $crawler = new Crawler($this->screen(Block::componentHead(new ComponentHead('postgresql.' . $name, $name, 'ok', $version, null, ['db.internal:5432']))));

        static::assertSame([64, 60], [\strlen($name), \strlen($version)]);
        static::assertSame([$name], $crawler->filter('.jm-chead__name')->each(static fn(Crawler $part): string => $part->text()));
        static::assertSame([$version], $crawler->filter('.jm-chead__version')->each(static fn(Crawler $part): string => $part->text()));
        static::assertSame('postgresql.' . $name, $crawler->filter('.jm-chead')->attr('data-jm-component'));
    }

    public function testNothingIsRenderedWithoutACheckOfTheComponent(): void
    {
        static::assertSame('', trim($this->render('block/component_checks.html.twig', ['block' => Block::componentChecks([])])));

        $crawler = new Crawler($this->screen(Block::componentChecks([])));
        static::assertCount(0, $crawler->filter('.jm-cchecks, .jm-ccheck, ul, [data-jm-check]'));
        static::assertCount(1, $crawler->filter('.jm-screen > .jm-heading'));
    }

    public function testACheckOfTheComponentIsACardWithItsWordItsTitleItsIdThenItsCauseAndItsExplanation(): void
    {
        $refused = 'An exception occurred in the driver: SQLSTATE[HY000] [2002] Connection refused';
        $why = 'The application reaches this server through the same connection. Fix the cause given, then refresh.';
        $html = $this->screen(Block::componentChecks([
            new ComponentCheck('mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', $why, $refused, 'read 2 min ago'),
            new ComponentCheck('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', 'Once full, OPcache caches no new script.'),
            new ComponentCheck('redis.hit_rate', 'Info', 'info', 'The hit rate is 61.2 % over the last 14 s', ''),
        ]));
        $crawler = new Crawler($html);
        $list = $crawler->filter('.jm-screen > ul.jm-cchecks');
        $cards = $list->children();
        $parts = static fn(Crawler $element): array => $element->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text());

        static::assertCount(1, $list);
        static::assertSame('Checks', $list->attr('aria-label'));
        static::assertSame(['li', 'li', 'li'], $cards->each(static fn(Crawler $card): string => $card->nodeName()));
        static::assertSame(
            ['jm-tile jm-ccheck jm-tile--bad', 'jm-tile jm-ccheck jm-tile--warn', 'jm-tile jm-ccheck'],
            $cards->each(static fn(Crawler $card): string => (string) $card->attr('class')),
            'an Info check keeps the plain frame',
        );
        static::assertSame(
            [['mysql.failed', 'bad'], ['php.opcache_memory', 'warn'], ['redis.hit_rate', 'info']],
            $cards->each(static fn(Crawler $card): array => [$card->attr('data-jm-check'), $card->attr('data-jm-severity')]),
        );
        static::assertSame(
            [['span.jm-tag jm-tag--bad Critical', 'div.jm-ccheck__body'], ['span.jm-tag jm-tag--warn Warning', 'div.jm-ccheck__body'], ['span.jm-tag jm-tag--info Info', 'div.jm-ccheck__body']],
            $cards->each(static fn(Crawler $card): array => [$parts($card)[0], $card->children()->eq(1)->nodeName() . '.' . $card->children()->eq(1)->attr('class')]),
        );
        static::assertSame(
            ['p.jm-ccheck__head MySQL cannot be reached mysql.failed read 2 min ago', 'p.jm-ccheck__cause ' . $refused, 'p.jm-ccheck__text ' . $why],
            $parts($cards->eq(0)->filter('.jm-ccheck__body')),
        );
        static::assertSame(
            ['strong.jm-ccheck__title MySQL cannot be reached', 'code.jm-ccheck__id mysql.failed', 'span.jm-ccheck__age read 2 min ago'],
            $parts($cards->eq(0)->filter('.jm-ccheck__head')),
        );
        static::assertSame(
            ['p.jm-ccheck__head OPcache memory is 92.4 % full php.opcache_memory', 'p.jm-ccheck__text Once full, OPcache caches no new script.'],
            $parts($cards->eq(1)->filter('.jm-ccheck__body')),
            'neither cause nor age unless given',
        );
        static::assertSame(['strong.jm-ccheck__title OPcache memory is 92.4 % full', 'code.jm-ccheck__id php.opcache_memory'], $parts($cards->eq(1)->filter('.jm-ccheck__head')));
        static::assertSame(['p.jm-ccheck__head The hit rate is 61.2 % over the last 14 s redis.hit_rate'], $parts($cards->eq(2)->filter('.jm-ccheck__body')), 'no line for an explanation that says nothing');
        static::assertSame(3, $cards->children('.jm-tag')->reduce(static fn(Crawler $tag): bool => trim($tag->text()) !== '')->count(), 'a tone is never told by its colour alone');
        static::assertCount(0, $list->filter('a, [id], [title], .jm-mark, .jm-visually-hidden, h2'));
        static::assertSame(['Stack'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertStringNotContainsString(' style=', $html);
    }

    public function testACauseWithoutASpaceAndALongExplanationKeepOneElementEach(): void
    {
        $cause = substr(str_repeat('SQLSTATE[HY000][2002]php_network_getaddresses:getaddrinfo-failed/', 5), 0, 300);
        $why = 'A lookup that finds no key leaves the application to compute the value again. A low rate is usual right after a restart. Otherwise, the keys may expire too soon.';
        $crawler = new Crawler($this->screen(Block::componentChecks([new ComponentCheck('redis.failed', 'Critical', 'bad', 'Redis cannot be reached', $why, $cause)])));

        static::assertSame(300, \strlen($cause));
        static::assertStringNotContainsString(' ', $cause);
        static::assertSame([$cause], $crawler->filter('.jm-ccheck__cause')->each(static fn(Crawler $part): string => $part->text()));
        static::assertSame([$why], $crawler->filter('.jm-ccheck__text')->each(static fn(Crawler $part): string => $part->text()));
    }

    public function testARowWithoutABoxToShowIsNotRenderedAndABoxWithNothingToShowIsLeftOut(): void
    {
        $empty = [FigureBox::ofFigures('Usage', []), FigureBox::ofNames('Bundles', [])];

        static::assertSame('', trim($this->render('block/figure_boxes.html.twig', ['block' => Block::figureBoxes([])])));
        static::assertSame('', trim($this->render('block/figure_boxes.html.twig', ['block' => Block::figureBoxes($empty)])));
        static::assertSame('', trim($this->render('block/figure_boxes.html.twig', ['block' => Block::figureBoxes($empty)->withReading()])));
        static::assertCount(0, (new Crawler($this->screen(Block::figureBoxes($empty))))->filter('.jm-fboxes, .jm-fbox, section, dl'));

        $crawler = new Crawler($this->screen(Block::figureBoxes([$empty[0], FigureBox::ofFigures('Traffic', [new Figure('Queries', '8.4 q/s')]), $empty[1], FigureBox::ofNames('Recipes', ['symfony/flex'])])));
        static::assertSame(['Traffic', 'Recipes'], $crawler->filter('.jm-screen > div.jm-fboxes > div.jm-fboxes__row > section')->each(static fn(Crawler $box): string => (string) $box->attr('aria-label')));
        static::assertSame(['Traffic', 'Recipes'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
    }

    public function testABoxIsASectionNamedByItsTitleWithItsFiguresAsLabelsOverValues(): void
    {
        $html = $this->screen(Block::figureBoxes([
            FigureBox::ofFigures('Traffic', [new Figure('Queries', '8.4 q/s', 'over the last 14 s'), new Figure('Running threads', '2')]),
            FigureBox::ofFigures('Database · app', [new Figure('max_connections', '151', setting: true), new Figure('Data', '1.8 GB')], 'As cached by MySQL, up to a day old'),
        ]));
        $crawler = new Crawler($html);
        $row = $crawler->filter('.jm-screen > div.jm-fboxes');
        $boxes = $row->children()->children();
        $figures = $boxes->eq(0)->filter('dl.jm-fbox__figures > div');

        static::assertCount(1, $row);
        static::assertNull($row->attr('data-jm-reading'));
        static::assertSame(['div.jm-fboxes__row'], $row->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')), 'one row while no box lists names');
        static::assertSame(['section', 'section'], $boxes->each(static fn(Crawler $box): string => $box->nodeName()));
        static::assertSame(['jm-tile jm-fbox', 'jm-tile jm-fbox'], $boxes->each(static fn(Crawler $box): string => (string) $box->attr('class')));
        static::assertSame(['Traffic', 'Database · app'], $boxes->each(static fn(Crawler $box): string => (string) $box->attr('aria-label')));
        static::assertSame(['div.jm-fbox__head', 'dl.jm-fbox__figures'], $boxes->eq(0)->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['h2.jm-fbox__title Traffic'], $boxes->eq(0)->filter('.jm-fbox__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame([null, 'As cached by MySQL, up to a day old'], $boxes->each(static fn(Crawler $box): ?string => $box->filter('h2')->attr('title')));
        static::assertSame(['jm-fbox__figure', 'jm-fbox__figure'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertSame(
            [['Queries', '8.4 q/s', 'over the last 14 s'], ['Running threads', '2', null]],
            $figures->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title')]),
        );
        static::assertSame(
            [['dt.jm-fbox__label Queries', 'dd.jm-fbox__data 8.4 q/s'], ['dt.jm-fbox__label Running threads', 'dd.jm-fbox__data 2']],
            $figures->each(static fn(Crawler $figure): array => $figure->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text())),
        );
        static::assertSame(['span.jm-fbox__line'], $figures->eq(0)->filter('dd')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['span.jm-fbox__value 8.4 q/s'], $figures->eq(0)->filter('.jm-fbox__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame(['jm-fbox__label jm-fbox__label--setting', 'jm-fbox__label'], $boxes->eq(1)->filter('dt')->each(static fn(Crawler $label): string => (string) $label->attr('class')), 'the name of a setting is told apart from a label');
        static::assertStringNotContainsString('over the last 14 s', $row->text(), 'a hint is only read on hover');
        static::assertSame('Traffic Queries 8.4 q/s Running threads 2', $boxes->eq(0)->text());
        static::assertCount(0, $row->filter('a, [id], svg, ul, .jm-tag, .jm-mark, .jm-visually-hidden, [aria-hidden], .jm-fbox__figure--zero, .jm-fbox__reading'));
        static::assertSame(['Stack'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertStringNotContainsString(' style=', $html);
    }

    public function testAFigureCarriesTheWordOfItsMarkAndTheWorstCriticalOrWarningOneFramesItsBox(): void
    {
        $critical = new Mark('bad', 'Critical');
        $warning = new Mark('warn', 'Warning');
        $info = new Mark('info', 'Info');
        $crawler = new Crawler($this->screen(Block::figureBoxes([
            FigureBox::ofFigures('OPcache', [new Figure('Hit rate', '99.8 %'), new Figure('Memory', '92.4 %', mark: $warning), new Figure('Keys', '100 %', mark: $critical)]),
            FigureBox::ofFigures('Usage', [new Figure('Connections', '151 / 151', mark: $critical), new Figure('Memory', '81 %', mark: $warning)]),
            FigureBox::ofFigures('Traffic', [new Figure('Hit rate', '61.2 %', mark: $info), new Figure('Commands', '4.9 cmd/s')]),
            FigureBox::ofFigures('Server', [new Figure('Mode', 'standalone')]),
        ])));
        $boxes = $crawler->filter('.jm-fboxes__row > section');
        $figure = static fn(int $box, int $rank): Crawler => $boxes->eq($box)->filter('[data-jm-figure]')->eq($rank);

        static::assertSame(
            ['jm-tile jm-fbox jm-tile--bad', 'jm-tile jm-fbox jm-tile--bad', 'jm-tile jm-fbox', 'jm-tile jm-fbox'],
            $boxes->each(static fn(Crawler $box): string => (string) $box->attr('class')),
            'a warning that comes first does not hide a critical one, and an Info mark frames nothing',
        );
        static::assertSame(
            [['jm-fbox__figure', 'jm-fbox__figure jm-fbox__figure--warn', 'jm-fbox__figure jm-fbox__figure--bad'], ['jm-fbox__figure jm-fbox__figure--bad', 'jm-fbox__figure jm-fbox__figure--warn'], ['jm-fbox__figure', 'jm-fbox__figure'], ['jm-fbox__figure']],
            $boxes->each(static fn(Crawler $box): array => $box->filter('[data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('class'))),
        );
        static::assertSame(
            ['span.jm-fbox__value 92.4 %', 'span.jm-tag jm-tag--warn Warning'],
            $figure(0, 1)->filter('dd > .jm-fbox__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()),
        );
        static::assertSame(
            ['jm-tag jm-tag--warn Warning', 'jm-tag jm-tag--bad Critical', 'jm-tag jm-tag--bad Critical', 'jm-tag jm-tag--warn Warning', 'jm-tag jm-tag--info Info'],
            $crawler->filter('.jm-fbox .jm-fbox__line > .jm-tag')->each(static fn(Crawler $tag): string => $tag->attr('class') . ' ' . $tag->text()),
        );
        static::assertSame('92.4 % Warning', $figure(0, 1)->filter('dd')->text());
        static::assertSame('92.4 %', $figure(0, 1)->attr('data-jm-value'), 'the word of the mark is not part of the value');
        static::assertCount(0, $crawler->filter('.jm-fbox .jm-mark, .jm-fbox svg'));
    }

    public function testAFigureOfABoxAtZeroOrWithoutValueIsMutedAndADashSaysItsReasonToAScreenReader(): void
    {
        $crawler = new Crawler($this->screen(Block::figureBoxes([FigureBox::ofFigures('Traffic', [
            new Figure('Queries', '8.4 q/s'),
            new Figure('Slow queries', '0', 'longer than 1 s'),
            new Figure('Requests', Tile::NO_VALUE, 'at the next refresh'),
            new Figure('Workers'),
            new Figure('Lock waits', '0 %'),
        ])])));
        $figures = $crawler->filter('.jm-fbox [data-jm-figure]');

        static::assertSame(
            ['jm-fbox__figure', 'jm-fbox__figure jm-fbox__figure--zero', 'jm-fbox__figure jm-fbox__figure--zero', 'jm-fbox__figure jm-fbox__figure--zero', 'jm-fbox__figure'],
            $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')),
        );
        static::assertSame(
            [['Queries', '8.4 q/s', null], ['Slow queries', '0', 'longer than 1 s'], ['Requests', '', 'at the next refresh'], ['Workers', '', null], ['Lock waits', '0 %', null]],
            $figures->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title')]),
        );
        $missing = $figures->eq(2)->filter('.jm-fbox__value');
        static::assertSame(['span', 'span'], $missing->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame(['true', '—'], [$missing->children()->eq(0)->attr('aria-hidden'), $missing->children()->eq(0)->text()]);
        static::assertSame(['jm-visually-hidden', 'at the next refresh'], [$missing->children()->eq(1)->attr('class'), $missing->children()->eq(1)->text()]);
        static::assertSame('— at the next refresh', $missing->text());
        static::assertCount(0, $figures->eq(1)->filter('.jm-fbox__value')->children(), 'a zero says itself: its hint stays on hover');
        static::assertCount(0, $figures->eq(3)->filter('.jm-fbox__value')->children());
        static::assertSame(['0', '—'], [$figures->eq(1)->filter('.jm-fbox__value')->text(), $figures->eq(3)->filter('.jm-fbox__value')->text()]);
        static::assertCount(1, $crawler->filter('.jm-fbox [aria-hidden]'));
        static::assertCount(1, $crawler->filter('.jm-fbox .jm-visually-hidden'));
    }

    public function testOnlyAFigureWithAShareDrawsABarBoundedAndHiddenFromAssistiveTechnology(): void
    {
        $html = $this->screen(Block::figureBoxes([FigureBox::ofFigures('Usage', [
            new Figure('Connections', '9 / 151', share: 5.96),
            new Figure('Memory', '92.4 %', '236 MB of 256 MB', new Mark('warn', 'Warning'), 92.44),
            new Figure('Disk', '100 %', mark: new Mark('bad', 'Critical'), share: 130.0),
            new Figure('Swap', '0 %', share: 0.0),
            new Figure('Load', '2 %', share: -5.0),
            new Figure('Clients', '12'),
            new Figure('Hit rate', '61.2 %', mark: new Mark('info', 'Info'), share: 61.2),
        ])]));
        $crawler = new Crawler($html);
        $figures = $crawler->filter('.jm-fbox [data-jm-figure]');

        static::assertSame(
            [
                'jm-fbox__figure jm-fbox__figure--share',
                'jm-fbox__figure jm-fbox__figure--share jm-fbox__figure--warn',
                'jm-fbox__figure jm-fbox__figure--share jm-fbox__figure--bad',
                'jm-fbox__figure jm-fbox__figure--share',
                'jm-fbox__figure jm-fbox__figure--share',
                'jm-fbox__figure',
                'jm-fbox__figure jm-fbox__figure--share',
            ],
            $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')),
            'a share at zero still draws its bar, and an Info mark keeps the colour of a plain one',
        );
        static::assertSame([1, 1, 1, 1, 1, 0, 1], $figures->each(static fn(Crawler $figure): int => $figure->filter('dd > svg.jm-fbox__bar')->count()));
        static::assertSame(['6', '92.4', '100', '0', '0', '61.2'], $crawler->filter('svg.jm-fbox__bar > rect.jm-fbox__fill')->each(static fn(Crawler $fill): string => (string) $fill->attr('width')));
        static::assertSame(['100', '100', '100', '100', '100', '100'], $crawler->filter('svg.jm-fbox__bar > rect.jm-fbox__track')->each(static fn(Crawler $track): string => (string) $track->attr('width')));
        static::assertSame(['true', 'true', 'true', 'true', 'true', 'true'], $crawler->filter('svg.jm-fbox__bar')->each(static fn(Crawler $bar): string => (string) $bar->attr('aria-hidden')));
        static::assertSame(6, substr_count($html, '<svg class="jm-fbox__bar" viewBox="0 0 100 4" preserveAspectRatio="none" aria-hidden="true" focusable="false">'));
        static::assertSame(
            ['span.jm-fbox__line', 'svg.jm-fbox__bar'],
            $figures->eq(1)->filter('dd')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')),
            'the bar comes under the line of the value and its mark',
        );
        static::assertSame(['span.jm-fbox__value', 'span.jm-tag jm-tag--warn'], $figures->eq(1)->filter('.jm-fbox__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['span.jm-fbox__line'], $figures->eq(5)->filter('dd')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['92.4 %', '236 MB of 256 MB'], [$figures->eq(1)->attr('data-jm-value'), $figures->eq(1)->attr('title')]);
        static::assertCount(0, $crawler->filter('.jm-fbox [role="meter"], .jm-fbox [aria-valuenow]'), 'the value already says the share');
        static::assertStringNotContainsString(' style=', $html);
    }

    public function testABoxOfNamesListsThemOneElementEach(): void
    {
        $names = array_map(static fn(int $i): string => 'Vendor\\Bundle\\Number' . $i . 'Bundle', range(1, 30));
        $crawler = new Crawler($this->screen(Block::figureBoxes([FigureBox::ofNames('Bundles', $names, 'In the order the kernel registers them')])));
        $box = $crawler->filter('.jm-fboxes > .jm-fboxes__row > section');

        static::assertSame(['jm-fboxes__row jm-fboxes__row--names'], $crawler->filter('.jm-fboxes')->children()->each(static fn(Crawler $row): string => (string) $row->attr('class')));
        static::assertSame(['jm-tile jm-fbox jm-fbox--names', 'Bundles'], [$box->attr('class'), $box->attr('aria-label')]);
        static::assertSame(['div.jm-fbox__head', 'ul.jm-fbox__names'], $box->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['Bundles', 'In the order the kernel registers them'], [$box->filter('h2.jm-fbox__title')->text(), $box->filter('h2')->attr('title')]);
        static::assertSame($names, $box->filter('ul.jm-fbox__names > li.jm-fbox__name')->each(static fn(Crawler $name): string => $name->text()));
        static::assertCount(0, $box->filter('dl, [data-jm-figure], svg, .jm-tag'));
    }

    public function testTheAgeOfABoxIsATagBesideItsTitleThatSaysItsReasonOnHoverAndToAScreenReader(): void
    {
        $reason = 'Could not be read again: composer did not answer. Next try in 30 s.';
        $crawler = new Crawler($this->screen(Block::figureBoxes([
            FigureBox::ofFigures('Flex', [new Figure('Flex recipes', '3 outdated')], age: new BoxAge('read 2 min ago')),
            FigureBox::ofFigures('Settings', [new Figure('gzip', 'on', setting: true)], age: new BoxAge('read 12 min ago', 'warn', $reason)),
            FigureBox::ofFigures('Runtime', [new Figure('SAPI', 'fpm-fcgi')]),
            FigureBox::ofNames('Outdated recipes', ['symfony/flex'], age: new BoxAge('read 2 min ago')),
        ])));
        $heads = $crawler->filter('.jm-fbox > .jm-fbox__head');
        $parts = static fn(int $rank): array => $heads->eq($rank)->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text());

        static::assertSame(['h2.jm-fbox__title Flex', 'span.jm-tag read 2 min ago'], $parts(0));
        static::assertSame(['h2.jm-fbox__title Settings', 'span.jm-tag jm-tag--warn read 12 min ago', 'span.jm-visually-hidden ' . $reason], $parts(1));
        static::assertSame(['h2.jm-fbox__title Runtime'], $parts(2));
        static::assertSame(['h2.jm-fbox__title Outdated recipes', 'span.jm-tag read 2 min ago'], $parts(3), 'a box of names carries its age the same way');
        static::assertSame([null, $reason, null], $crawler->filter('.jm-fbox__head > .jm-tag')->each(static fn(Crawler $tag): ?string => $tag->attr('title')));
        static::assertSame(['Flex', 'Settings', 'Runtime', 'Outdated recipes'], $crawler->filter('.jm-fbox')->each(static fn(Crawler $box): string => (string) $box->attr('aria-label')), 'the age is not part of the name of the box');
        static::assertSame(['jm-tile jm-fbox', 'jm-tile jm-fbox', 'jm-tile jm-fbox', 'jm-tile jm-fbox jm-fbox--names'], $crawler->filter('.jm-fbox')->each(static fn(Crawler $box): string => (string) $box->attr('class')), 'the tone of an age frames nothing');
    }

    public function testABoxBeingReadOnlySaysReadingAndItsRowMarksItself(): void
    {
        $figures = FigureBox::ofFigures('Runtime', [new Figure('SAPI', 'fpm-fcgi')]);
        $crawler = new Crawler($this->screen(Block::figureBoxes([$figures, FigureBox::beingRead('More figures')])));
        $box = $crawler->filter('.jm-fboxes > .jm-fboxes__row > section')->eq(1);

        static::assertSame(['jm-tile jm-fbox', 'More figures'], [$box->attr('class'), $box->attr('aria-label')]);
        static::assertSame(['p.jm-fbox__reading ' . Vital::READING], $box->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame(['Runtime'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()), 'a box being read has no visible title');
        static::assertSame('', $crawler->filter('.jm-fboxes')->attr('data-jm-reading'));
        static::assertSame('', $crawler->filter('.jm-screen')->attr('data-jm-reading'));
        static::assertCount(1, $crawler->filter('.jm-fbox__reading'));

        $steady = new Crawler($this->screen(Block::figureBoxes([$figures])));
        static::assertSame([null, null], [$steady->filter('.jm-fboxes')->attr('data-jm-reading'), $steady->filter('.jm-screen')->attr('data-jm-reading')]);
        static::assertCount(0, $steady->filter('.jm-fbox__reading'));

        $told = new Crawler($this->screen(Block::figureBoxes([$figures])->withReading()));
        static::assertSame(['', ''], [$told->filter('.jm-fboxes')->attr('data-jm-reading'), $told->filter('.jm-screen')->attr('data-jm-reading')]);
        static::assertCount(0, $told->filter('.jm-fbox__reading'));
    }

    public function testTheBoxesOfNamesComeOnARowOfTheirOwnAfterEveryBoxOfFigures(): void
    {
        $crawler = new Crawler($this->screen(Block::figureBoxes([
            FigureBox::ofFigures('Application', [new Figure('Environment', 'prod')]),
            FigureBox::ofNames('Bundles', ['FrameworkBundle', 'TwigBundle']),
            FigureBox::ofFigures('Flex', [new Figure('Flex recipes', '2 outdated')]),
            FigureBox::ofNames('Outdated recipes', ['symfony/flex']),
            FigureBox::ofFigures('Nothing', []),
            FigureBox::beingRead('More figures'),
        ])));
        $rows = $crawler->filter('.jm-screen > div.jm-fboxes')->children();

        static::assertSame(['div.jm-fboxes__row', 'div.jm-fboxes__row jm-fboxes__row--names'], $rows->each(static fn(Crawler $row): string => $row->nodeName() . '.' . $row->attr('class')));
        static::assertSame(
            [['Application', 'Flex', 'More figures'], ['Bundles', 'Outdated recipes']],
            $rows->each(static fn(Crawler $row): array => $row->children('section')->each(static fn(Crawler $box): string => (string) $box->attr('aria-label'))),
            'a box of figures never shares the row of a list, and the box being read ends the row of the figures',
        );
        static::assertCount(0, $rows->eq(0)->filter('.jm-fbox--names, ul'));
        static::assertCount(0, $rows->eq(1)->filter('dl, .jm-fbox__reading'));
        static::assertSame('', $crawler->filter('.jm-fboxes')->attr('data-jm-reading'));
        static::assertCount(0, $rows->filter('[data-jm-reading]'), 'the block marks itself once');

        $figures = (new Crawler($this->screen(Block::figureBoxes([FigureBox::ofFigures('Application', [new Figure('Environment', 'prod')])]))))->filter('.jm-fboxes')->children();
        static::assertSame(['jm-fboxes__row'], $figures->each(static fn(Crawler $row): string => (string) $row->attr('class')), 'no empty row');
    }

    public function testAHeadThatComesAfterNoticesAndTheSelectorOnlyTitlesThePage(): void
    {
        $subnav = Block::subnav(new SubNav('Stack', [new SubNavItem('All components', 'stack'), new SubNavItem('MySQL', 'stack/mysql', true)], 'web-1'));
        $head = Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'ok', 'MySQL 8.4.3'));
        $notice = Block::notice(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown.'));
        $nav = Block::instances(new InstanceNav([new InstanceNavRow('Databases', [new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], true), new InstanceNavItem('reports', 'stack/mysql', ['connection' => 'reports'])])]));
        $boxes = Block::figureBoxes([FigureBox::ofFigures('Usage', [new Figure('Connections', '9 / 151', share: 6.0)])]);
        $table = Block::table(new Table('mysql-slow-queries', 'Slowest queries', [new Column('query', 'Query', false)], [new Row('k1', ['query' => new Cell('SELECT 1', kind: 'sql')])], counted: false));
        $page = fn(Block ...$blocks): Crawler => new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('mysql'), array_values($blocks), null, '', '', []), 'path' => 'stack/mysql', 'badges' => []]));

        foreach ([
            'alone' => $page($subnav, $head, $boxes, $table),
            'without tabs' => $page($head, $boxes),
            'after the selector' => $page($subnav, $nav, $head, $boxes),
            'after the notice of the cache' => $page($subnav, $notice, $head, $boxes),
            'after both' => $page($subnav, $nav, $notice, $head, $boxes, $table),
            'reading' => $page($subnav, $head->withReading(), $boxes),
        ] as $case => $crawler) {
            static::assertSame(['h1.jm-chead__name MySQL · main'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()), $case);
            static::assertCount(0, $crawler->filter('.jm-heading, .jm-heading__title, .jm-heading__text, h1.jm-visually-hidden'), $case);
            static::assertStringNotContainsString('Stub heading', $crawler->filter('.jm-screen')->text(), $case);
            static::assertCount(0, $crawler->filter('.jm-chead h2'), $case);
        }

        foreach ([
            'after boxes' => $page($subnav, $boxes, $head),
            'after a table' => $page($subnav, $table, $head),
            'after a state' => $page($subnav, Block::unavailable(Block::TABLE, BlockState::Error), $head),
            'after a notice that is not ready' => $page($subnav, Block::unavailable(Block::NOTICE, BlockState::Reading), $head),
        ] as $case => $crawler) {
            static::assertSame(['h1.jm-heading__title Mysql'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()), $case);
            static::assertSame('Stub heading.', $crawler->filter('.jm-heading > p.jm-heading__text')->text(), $case);
            static::assertSame(['MySQL · main'], $crawler->filter('.jm-chead h2.jm-chead__name')->each(static fn(Crawler $h2): string => $h2->text()), $case);
        }

        foreach ([
            'a notice alone' => $page($subnav, $notice),
            'the selector and a notice' => $page($subnav, Block::notice(new Notice('warn', 'No connection named "x" is read')), $nav),
            'a head that is not ready' => $page($subnav, Block::unavailable(Block::COMPONENT_HEAD, BlockState::Error)),
        ] as $case => $crawler) {
            static::assertSame(['h1.jm-heading__title Mysql'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()), $case);
            static::assertCount(0, $crawler->filter('.jm-chead'), $case);
        }
    }

    public function testATableSaysItsHintOnHoverOfItsTitleAndShowsNoCountWhenToldNot(): void
    {
        $rows = [new Row('k1', ['query' => new Cell('SELECT 1', kind: 'sql')])];
        $table = static fn(?string $hint, bool $counted): Table => new Table('slow', 'Slowest queries', [new Column('query', 'Query', false)], $rows, noun: 'query', pluralNoun: 'queries', counted: $counted, hint: $hint);
        $render = fn(Table $shown): string => $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$shown])), 'block' => Block::table($shown)]);
        $hinted = new Crawler($render($table(self::HOSTILE, false)));

        static::assertSame(['Slowest queries', self::HOSTILE], [$hinted->filter('h2.jm-panel__title')->text(), $hinted->filter('h2.jm-panel__title')->attr('title')]);
        static::assertStringNotContainsString('<b>', $render($table(self::HOSTILE, false)));
        static::assertCount(0, $hinted->filter('.jm-panel__meta'));
        static::assertSame(['div.jm-panel__header', 'div.jm-table-wrap'], $hinted->filter('section.jm-panel')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertStringContainsString('<h2 class="jm-panel__title" id="jm-slow-title">Slowest queries</h2>', $render($table(null, false)), 'a table without a hint is rendered as before');
        static::assertSame('1 query', (new Crawler($render($table(null, true))))->filter('.jm-panel__meta')->text());
    }

    public function testATableOfOlderValuesSaysItsAgeBesideItsTitleAndItsReasonOnHoverAndToAScreenReader(): void
    {
        $rows = [new Row('k1', ['query' => new Cell('SELECT 1', kind: 'sql')])];
        $table = new Table('slow', 'Slowest queries', [new Column('query', 'Query', false)], $rows, noun: 'query', pluralNoun: 'queries', counted: false, hint: 'the slowest on average');
        $render = fn(Table $shown): string => $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$shown])), 'block' => Block::table($shown)]);
        $header = fn(Table $shown): array => (new Crawler($render($shown)))->filter('section.jm-panel > .jm-panel__header')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text());
        $reason = 'Could not be read again: Access denied. (next try in 30 s)';

        static::assertSame(['h2.jm-panel__title Slowest queries'], $header($table));
        static::assertSame(['h2.jm-panel__title Slowest queries', 'span.jm-tag jm-panel__age read 2 min ago'], $header($table->withAge(new BoxAge('read 2 min ago'))));
        static::assertSame(
            ['h2.jm-panel__title Slowest queries', 'span.jm-tag jm-panel__age jm-tag--warn read 12 min ago', 'span.jm-visually-hidden ' . $reason],
            $header($table->withAge(new BoxAge('read 12 min ago', 'warn', $reason))),
        );

        $aged = new Crawler($render($table->withAge(new BoxAge('read 12 min ago', 'warn', self::HOSTILE))));
        static::assertSame([self::HOSTILE, 'the slowest on average'], [$aged->filter('.jm-panel__age')->attr('title'), $aged->filter('h2')->attr('title')]);
        static::assertSame('jm-slow-title', $aged->filter('section.jm-panel')->attr('aria-labelledby'), 'the age is not part of the name of the table');
        static::assertStringNotContainsString('<b>', $render($table->withAge(new BoxAge(self::HOSTILE, 'warn', self::HOSTILE))));
        static::assertNull((new Crawler($render($table->withAge(new BoxAge('read 2 min ago')))))->filter('.jm-panel__age')->attr('title'));

        $plain = static fn(?BoxAge $age): Table => new Table('routes', 'Routes', [new Column('query', 'Query', false)], $rows, 2, 'route', note: 'in the last hour', partsLegend: true, footnote: 'A note.', age: $age);
        static::assertStringNotContainsString('jm-panel__age', $render($plain(null)), 'a table without an age writes nothing of it');
        static::assertSame(
            ['h2.jm-panel__title', 'span.jm-tag jm-panel__age', 'p.jm-panel__meta', 'div.jm-legend'],
            (new Crawler($render($plain(new BoxAge('read 2 min ago')))))->filter('.jm-panel__header')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')),
            'the age follows the title, before the count and the legend',
        );

        $section = new Section('commands', 'Commands', 'Summary.', [Block::table($table->withAge(new BoxAge('read 2 min ago')))], 'count', 'desc', ['count' => 'desc']);
        static::assertCount(0, (new Crawler($this->composed(Block::section($section))))->filter('.jm-panel__age'), 'in a section, whose title is not the one of the table, the age is not written');
    }

    public function testSixteenFiguresALongNameOfSettingAndALongValueKeepOneElementEach(): void
    {
        $setting = str_pad('opcache.', 40, 'interned_strings_buffer_');
        $path = '/etc/nginx/conf.d/very-long-name.conf';
        $databases = array_map(static fn(int $i): Figure => new Figure('db' . $i, (string) (1000 + $i), $i . ' with an expiry', setting: true), range(0, 15));
        $crawler = new Crawler($this->screen(Block::figureBoxes([
            FigureBox::ofFigures('Keyspace', $databases),
            FigureBox::ofFigures('Settings', [new Figure($setting, '8 MB', setting: true), new Figure('Configuration file', $path)]),
        ])));

        static::assertSame(40, \strlen($setting));
        static::assertCount(16, $crawler->filter('section[aria-label="Keyspace"] dl > div[data-jm-figure]'));
        static::assertSame(array_map(static fn(int $i): string => (string) (1000 + $i), range(0, 15)), $crawler->filter('section[aria-label="Keyspace"] [data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')));
        static::assertSame('15 with an expiry', $crawler->filter('[data-jm-figure="db15"]')->attr('title'));
        static::assertSame([$setting, 'Configuration file'], $crawler->filter('section[aria-label="Settings"] dt')->each(static fn(Crawler $label): string => $label->text()));
        static::assertSame(['8 MB', $path], $crawler->filter('section[aria-label="Settings"] .jm-fbox__value')->each(static fn(Crawler $value): string => $value->text()));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfTheBlocksOfADetail(): void
    {
        $blocks = [
            'head' => ['jm-chead', Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'bad', 'MySQL 8.4.3', 'MySQL Community Server - GPL', ['db.internal:3306', 'read 2 min ago'], readAt: 1800000000))],
            'head never read' => ['jm-chead', Block::componentHead(new ComponentHead('redis', 'Redis', 'unknown', reading: true))->withReading()],
            'checks' => ['jm-cchecks', Block::componentChecks([
                new ComponentCheck('mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', 'Fix the cause given.', 'Connection refused', 'read 2 min ago'),
                new ComponentCheck('redis.hit_rate', 'Info', 'info', 'The hit rate is 61.2 %', ''),
            ])],
            'boxes' => ['jm-fboxes', Block::figureBoxes([
                FigureBox::ofFigures('Usage', [new Figure('Memory', '92.4 %', '236 MB of 256 MB', new Mark('warn', 'Warning'), 92.4), new Figure('Requests', Tile::NO_VALUE, 'at the next refresh'), new Figure('max_connections', '0', setting: true)], 'A note', new BoxAge('read 2 min ago', 'warn', 'It did not answer.')),
                FigureBox::ofNames('Bundles', ['FrameworkBundle', 'TwigBundle']),
                FigureBox::ofFigures('Nothing', []),
                FigureBox::beingRead('More figures'),
            ])],
        ];
        $names = ['head', 'heading', 'check', 'checks', 'box', 'boxes', 'row', 'rows', 'head_at', 'head_reached', 'figure', 'name', 'note', 'drawn', 'tone', 'age', 'block', 'section', 'page_title', 'opening', 'lead_titles', 'screens', 'path', 'reading', 'hint', 'mark', 'share', 'title', 'version', 'notes', 'figures', 'names'];
        $globals = ['a string', ['stack'], new \ArrayObject(['id' => 'x', 'name' => 'x', 'verdict' => 'bad', 'version' => 'x', 'versionHint' => 'x', 'notes' => ['x'], 'reading' => true, 'readAt' => 1, 'word' => 'x', 'tone' => 'bad', 'title' => 'x', 'explanation' => 'x', 'cause' => 'x', 'age' => 'x', 'figures' => [], 'names' => ['x'], 'hint' => 'x', 'label' => 'x', 'value' => 'x', 'mark' => null, 'share' => 50.0, 'setting' => true, 'muted' => true, 'missing' => true, 'empty' => false, 'text' => 'x', 'reason' => 'x', 'content' => null]), new \stdClass(), true, false, null];

        foreach ($blocks as $case => [$class, $block]) {
            $context = ['page' => new Page(new StubBlockScreen('stack'), [$block], null, '', '', []), 'path' => 'stack', 'badges' => []];
            $expected = $this->render('_screen.html.twig', $context);
            $alone = ['block' => $block, 'page_title' => true];
            $titled = $this->render('block/' . $block->type . '.html.twig', $alone);

            static::assertStringContainsString('class="' . $class . '"', $expected, $case);
            foreach ($globals as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys($names, $global)), $case . ' ' . get_debug_type($global));
                static::assertSame($titled, $this->render('block/' . $block->type . '.html.twig', $alone, array_fill_keys(array_diff($names, ['block', 'page_title']), $global)), $case . ' alone ' . get_debug_type($global));
            }
        }
    }

    public function testTheTextsOfTheBlocksOfADetailAreEscapedInEveryPlace(): void
    {
        $h = self::HOSTILE;
        $html = $this->screen(
            Block::componentHead(new ComponentHead($h, $h, $h, $h, $h, [$h, $h], true, 1800000000)),
            Block::componentChecks([new ComponentCheck($h, $h, 'bad', $h, $h, $h, $h)]),
            Block::figureBoxes([
                FigureBox::ofFigures($h, [new Figure($h, $h, $h, new Mark('warn', $h), 50.0, true), new Figure($h, Tile::NO_VALUE, $h)], $h, new BoxAge($h, 'warn', $h)),
                FigureBox::ofNames($h, [$h, $h], $h),
                FigureBox::beingRead($h),
            ]),
        );
        $crawler = new Crawler($html);

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('"x', $html);
        static::assertSame(36, substr_count($html, '&lt;b&gt;&amp;&quot;x'));
        static::assertSame([$h, $h, $h], [$crawler->filter('.jm-chead')->attr('data-jm-component'), $crawler->filter('.jm-chead')->attr('data-jm-verdict'), $crawler->filter('.jm-chead__version')->attr('title')]);
        static::assertSame([$h, 'bad'], [$crawler->filter('.jm-ccheck')->attr('data-jm-check'), $crawler->filter('.jm-ccheck')->attr('data-jm-severity')]);
        static::assertSame([$h, $h, $h], $crawler->filter('.jm-fbox')->each(static fn(Crawler $box): ?string => $box->attr('aria-label')));
        static::assertSame([[$h, $h, $h], [$h, '', $h]], $crawler->filter('.jm-fbox [data-jm-figure]')->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title')]));
        static::assertSame([$h, $h, $h], [$crawler->filter('.jm-fbox__title')->eq(0)->attr('title'), $crawler->filter('.jm-fbox__title')->eq(1)->attr('title'), $crawler->filter('.jm-fbox__head > .jm-tag')->attr('title')]);
        static::assertStringNotContainsString(' style=', $html);
    }

    private static function tiledPart(string $id, string $title, int $rows): Block
    {
        $table = new Table($id === 'cache' ? 'pools' : 'hosts', 'Rows', [new Column('name', 'Name', false, 'name'), new Column('reads', 'Reads', sort: 'reads')], array_map(
            static fn(int $i): Row => new Row('k' . $i, ['name' => new Cell('row ' . $i, kind: 'code'), 'reads' => new Cell((string) $i)]),
            $rows === 0 ? [] : range(1, $rows),
        ), titled: false);
        $tiles = Block::tiles([
            new Tile('Reads', $rows === 0 ? '0' : '1,204', 'Times your code asked the cache.'),
            new Tile('Hit rate', $rows === 0 ? '—' : '92 %'),
            $rows === 0 ? new Tile('Pools under 50 %', '0', sort: $id . '.problems', table: $table->id) : new Tile('Pools under 50 %', '1', tag: new Tag('Warning', 'warn'), sort: $id . '.problems', table: $table->id),
        ]);

        return Block::section(new Section($id, $title, 'What the ' . $id . ' part shows.', $rows === 0 ? [$tiles] : [$tiles, Block::table($table)], 'reads', 'desc', ['reads' => 'desc', 'name' => 'asc', 'problems' => 'desc'], tiled: true));
    }

    /** @return list<Tile> */
    private static function requestTiles(): array
    {
        return [
            new Tile('Requests', '1,284', series: [1, 4, 2, 6], namesPage: true),
            new Tile('Average', '7 ms', 'The mean response time.'),
            new Tile('Server errors', '12', 'Responses with a 5xx status.', new Tag('Critical', 'bad'), sort: 'problems'),
            new Tile('Slow requests', '0', '1 s or more.', sort: 'problems'),
            new Tile('Failed', '3', tag: new Tag('Warning', 'warn')),
        ];
    }

    /** @return list<Tile> */
    private static function zeroTiles(): array
    {
        return [
            new Tile('Exceptions', '0', 'Errors your code did not recover from.', namesPage: true),
            new Tile('Classes', '0', 'Distinct kinds of error.'),
            new Tile('Last one', Tile::NO_VALUE, 'When the most recent one was thrown.'),
        ];
    }

    private static function slimTable(): Table
    {
        return new Table('routes', 'Routes', [
            new Column('route', 'Route', false, 'route'),
            new Column('problems', 'Problems', false),
        ], [
            new Row('k1', ['route' => Cell::route('GET app_checkout'), 'problems' => Cell::tags([new Tag('12 × 5xx', 'bad', 'exceptions'), new Tag('N+1', 'warn', 'queries')])]),
            new Row('k2', ['route' => Cell::route('GET (unmatched)', definition: 'Requests that matched no route.'), 'problems' => Cell::tags([])]),
        ], 3, 'route', footnote: 'A note under the table.', titled: false);
    }

    private static function repeatedTable(): Table
    {
        return new Table('nplus1', 'Repeated queries', [
            new Column('query', 'Query', false),
            new Column('calls', 'Calls'),
        ], [
            new Row('q1', ['query' => new Cell('SELECT * FROM food WHERE id = ?', kind: 'sql'), 'calls' => new Cell('4')]),
        ], 2, 'query', 'queries', 'Calls of the period', counted: false);
    }

    /** @param list<Tag> $tags */
    private static function taggedTable(array $tags): Table
    {
        return new Table('stubs', 'Stubs', [new Column('name', 'Name', false), new Column('problems', 'Problems', false)], [
            new Row('k1', ['name' => new Cell('a'), 'problems' => Cell::tags($tags)]),
        ]);
    }

    /** @param list<Block> $blocks */
    private function tilesPage(array $blocks, ?Period $period = Period::OneHour): string
    {
        $page = new Page(new StubScreen(), $blocks, $period, $period === null ? '' : 'count', $period === null ? '' : 'desc', $period === null ? [] : (new StubScreen())->sorts());

        return $this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'badges' => [], 'screens' => ['stub', 'exceptions']]);
    }

    /** @param list<string> $screens */
    private function mapScreen(array $screens, Block ...$blocks): string
    {
        return $this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('overview'), $blocks, Period::OneHour, '', '', []), 'path' => 'overview', 'badges' => [], 'screens' => $screens]);
    }

    private function cells(Column $column, Cell ...$cells): string
    {
        $table = new Table('stubs', 'Stubs', [new Column('name', 'Name', false), $column], array_map(
            static fn(int $i, Cell $cell): Row => new Row('k' . $i, ['name' => new Cell('row ' . $i), $column->id => $cell]),
            array_keys($cells),
            $cells,
        ));

        return $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([], [$table])), 'block' => Block::table($table)]);
    }

    private function composed(Block ...$blocks): string
    {
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', Space::Application, [new StubSection('commands')]);

        return $this->render('_screen.html.twig', ['page' => new Page($screen, $blocks, Period::OneHour, '', '', []), 'path' => 'background', 'badges' => []]);
    }

    private function sectionPage(SectionInterface $section, ScreenView $view, string $sort, string $direction): Page
    {
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', Space::Application, [$section]);
        $block = Block::section(new Section($section->id(), $section->title(), $section->summary(), array_map(Block::table(...), $view->tables), $sort, $direction, $section->sorts()));

        return new Page($screen, [$block], Period::OneHour, '', '', []);
    }

    private function screen(Block ...$blocks): string
    {
        return $this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('stack'), $blocks, null, '', '', []), 'path' => 'stack', 'badges' => []]);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $globals
     */
    private function render(string $template, array $context, array $globals = []): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__ . '/../../templates', 'Jmonitor');
        $twig = new Environment($loader, ['autoescape' => false, 'strict_variables' => true]);
        $twig->addExtension(new JmonitorExtension());
        foreach ($globals as $name => $value) {
            $twig->addGlobal($name, $value);
        }

        return $twig->render('@Jmonitor/dashboard/' . $template, $context + ['urls' => new FakeHostUrls(), 'standalone' => false, 'actions' => [], 'token' => null, 'screens' => ['stack']]);
    }

    private function page(ScreenView $view): Page
    {
        return new Page(new StubScreen(), $this->blocks($view), Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
    }

    /** @return list<Block> */
    private function blocks(ScreenView $view): array
    {
        return [Block::cards($view->cards), ...array_map(Block::table(...), $view->tables)];
    }

    /**
     * @param list<Row> $rows
     */
    private function table(array $rows): Table
    {
        return new Table('stubs', 'Stubs', [
            new Column('name', 'Name', false, 'name'),
            new Column('query', 'Query', false),
            new Column('count', 'Count', sort: 'count'),
        ], $rows);
    }
}
