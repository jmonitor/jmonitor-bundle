<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Twig;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Dashboard\Page;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Section\CommandsSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\MessagesSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\Section\TasksSection;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentComponent;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentDigest;
use Jmonitor\JmonitorBundle\Dashboard\View\AwaitedDigest;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\Donut;
use Jmonitor\JmonitorBundle\Dashboard\View\Fold;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Dashboard\View\NameList;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailNote;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailTab;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\BoxAge;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\CardPart;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSort;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentPill;
use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\Drawer;
use Jmonitor\JmonitorBundle\Dashboard\View\FaceItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNav;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Heading;
use Jmonitor\JmonitorBundle\Dashboard\View\Histogram;
use Jmonitor\JmonitorBundle\Dashboard\View\HistogramBar;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\Reference;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareList;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareTick;
use Jmonitor\JmonitorBundle\Dashboard\View\Tab;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tabs;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\ServerCard;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Dashboard\View\Track;
use Jmonitor\JmonitorBundle\Dashboard\View\TrackScale;
use Jmonitor\JmonitorBundle\Dashboard\View\Version;
use Jmonitor\JmonitorBundle\Embed\PageContent;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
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
        $view = new ScreenView([$table]);

        $outputs = [
            $this->render('block/table.html.twig', ['page' => $this->page($view), 'block' => Block::table($table)]),
            $this->render('page.html.twig', ['page' => $this->page($view), 'periods' => Period::cases()]),
            $this->render('page.html.twig', ['page' => $this->page($view), 'periods' => Period::cases(), 'standalone' => true]),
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
            $view = $section->build($reader, Period::OneHour, 1800000000, (string) array_key_first($section->sorts()), 'desc', new RaisedChecks([], []));
            $page = $this->sectionPage($section, $view, (string) array_key_first($section->sorts()), 'desc');

            foreach ([
                $this->render('_screen.html.twig', ['page' => $page, 'path' => 'background']),
                $this->render('page.html.twig', ['page' => $page, 'periods' => Period::cases()]),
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
        $view = $section->build(new FixedReader(new Report([$stored], keyCount: 1)), Period::OneHour, 1800000000, 'next', 'asc', new RaisedChecks([], []));
        $page = $this->sectionPage($section, $view, 'next', 'asc');

        static::assertCount(2, $view->tables[0]->rows);
        foreach ([
            $this->render('_screen.html.twig', ['page' => $page, 'path' => 'background']),
            $this->render('page.html.twig', ['page' => $page, 'periods' => Period::cases()]),
        ] as $html) {
            static::assertStringContainsString('app:work --note=&quot;&lt;script&gt;alert(1)&lt;/script&gt;&quot;', $html);
            static::assertStringNotContainsString(self::HOSTILE_SQL, $html);
            static::assertStringNotContainsString('"><i>', $html);
        }
    }

    public function testALateRunKeepsItsTimeAndSaysItsNextOneOnHoverAndToAScreenReader(): void
    {
        $table = $this->table([new Row('late', ['query' => Cell::late(1799992800, 1800000000, 1800079200, 'bad')])]);

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);

        static::assertStringContainsString('data-jm-at="1799992800" hidden></time><span class="jm-tag jm-tag--bad" title="Next one due in 22 h">2 h late<span class="jm-visually-hidden"> Next one due in 22 h</span></span></td>', $html);
    }

    public function testALongQueryIsFoldedAndAShortOneIsNot(): void
    {
        $long = 'SELECT ' . implode(', ', array_map(static fn(int $i): string => 'column_' . $i, range(1, 30))) . ' FROM t WHERE id = ?';
        $table = $this->table([
            new Row('hash-long', ['query' => new Cell($long, kind: 'sql')]),
            new Row('hash-short', ['query' => new Cell('SELECT 1', kind: 'sql')]),
        ]);

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);

        static::assertGreaterThan(120, \strlen($long));
        static::assertStringContainsString(
            '<details class="jm-sql" data-jm-key="hash-long"><summary><code>' . substr($long, 0, 120) . '</code></summary><pre><code>' . $long . '</code></pre></details>',
            $html,
        );
        static::assertStringContainsString('<code class="jm-sql">SELECT 1</code>', $html);
        static::assertSame(1, substr_count($html, '<details'));
    }

    public function testATagThatLeadsOutOfThePageIsALinkWithItsHintAndAnIdentifierOfItsOwn(): void
    {
        $table = $this->table([
            new Row('k1', ['name' => Cell::tags([
                new Tag('CVE-2026-1001 · high', 'bad', href: 'https://symfony.com/cve-2026-1001?a=1&b="2"', hint: 'Profiler <left> open'),
                new Tag('CVE-2026-1002', 'warn', href: 'https://symfony.com/cve-2026-1002'),
                new Tag('PKSA-abcd', 'warn', hint: 'No page'),
                new Tag('CVE-2026-1003', 'warn', href: 'https://symfony.com/cve-2026-1002'),
            ])]),
        ]);

        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]));
        $tags = $crawler->filter('tbody th .jm-tag');

        static::assertSame(['a', 'a', 'span', 'a'], $tags->each(static fn(Crawler $tag): string => $tag->nodeName()));
        static::assertSame(['jm-tag jm-tag--bad', 'jm-tag jm-tag--warn', 'jm-tag jm-tag--warn', 'jm-tag jm-tag--warn'], $tags->each(static fn(Crawler $tag): string => (string) $tag->attr('class')));
        static::assertSame(['https://symfony.com/cve-2026-1001?a=1&b="2"', 'https://symfony.com/cve-2026-1002', null, 'https://symfony.com/cve-2026-1002'], $tags->each(static fn(Crawler $tag): ?string => $tag->attr('href')));
        static::assertSame(['noreferrer', 'noreferrer', null, 'noreferrer'], $tags->each(static fn(Crawler $tag): ?string => $tag->attr('rel')), 'the site of an advisory does not learn where the page is');
        static::assertSame(['Profiler <left> open', null, 'No page', null], $tags->each(static fn(Crawler $tag): ?string => $tag->attr('title')));
        static::assertSame(['CVE-2026-1001 · high Profiler <left> open', 'CVE-2026-1002', 'PKSA-abcd No page', 'CVE-2026-1003'], $tags->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['Profiler <left> open', 'No page'], $crawler->filter('tbody th .jm-tag .jm-visually-hidden')->each(static fn(Crawler $hint): string => $hint->text()));

        $ids = $tags->each(static fn(Crawler $tag): ?string => $tag->attr('id'));
        static::assertSame('jm-stubs-k1-tag-' . rawurlencode('https://symfony.com/cve-2026-1001?a=1&b="2"'), $ids[0], 'the keyboard focus stays on it across a refresh');
        static::assertNotSame($ids[0], $ids[1]);
        static::assertNull($ids[2]);
        static::assertSame($ids[1] . '-2', $ids[3], 'two tags of a cell that lead to the same address are told apart by their rank');
    }

    public function testATableSaysWhatItsRowsAmountToBesideItsTitle(): void
    {
        $render = fn(?ValueBadge $badge): Crawler => new Crawler($this->render('block/table.html.twig', [
            'page' => $this->page(new ScreenView([])),
            'block' => Block::table(new Table('stubs', 'Stubs', [new Column('name', 'Name', false)], [new Row('k1', ['name' => new Cell('a')])], badge: $badge)),
        ]));

        static::assertCount(0, $render(null)->filter('.jm-panel__badge'));

        $badge = $render(new ValueBadge('3 <advisories>', 'warn'))->filter('.jm-panel__header > .jm-panel__badge');
        static::assertSame(['span', 'jm-tag jm-panel__badge jm-tag--warn', '3 <advisories>'], [$badge->nodeName(), $badge->attr('class'), $badge->text()]);
        static::assertSame('h2', $badge->previousAll()->first()->nodeName(), 'beside the title');
    }

    public function testANoteOfACardWritesItsCauseBeforeItsText(): void
    {
        $card = static fn(?string $cause): DetailCard => new DetailCard('flex', 'Flex recipes', [new DetailZone([new DetailNote('Runs <composer> recipes.', $cause)])]);
        $render = fn(?string $cause): Crawler => new Crawler($this->render('_detail_card.html.twig', ['card' => $card($cause), 'placed' => '']));

        static::assertSame(
            ['jm-dnote__cause "composer" <cannot> be run', 'jm-dnote__text Runs <composer> recipes.'],
            $render('"composer" <cannot> be run')->filter('#jm-detail-flex .jm-dnote > p')->each(static fn(Crawler $line): string => $line->attr('class') . ' ' . $line->text()),
        );
        static::assertSame(['jm-dnote__text'], $render(null)->filter('#jm-detail-flex .jm-dnote > p')->each(static fn(Crawler $line): string => (string) $line->attr('class')));
    }

    public function testAComparedListWritesEachValueBesideTheRecommendedOne(): void
    {
        $list = static fn(bool $compared): FigureList => new FigureList([
            new Figure('opcache.memory_consumption', '128 MB', setting: true, badge: 'warn', recommended: '256 MB'),
            new Figure('realpath_cache_ttl', setting: true),
        ], 'php.ini', compared: $compared);
        $card = static fn(bool $compared, ?Reference $reference = null): DetailCard => new DetailCard('recommendations', 'Recommendations', [new DetailZone([$list($compared)])], reference: $reference);
        $render = fn(DetailCard $card): Crawler => (new Crawler($this->render('_detail_card.html.twig', ['card' => $card, 'placed' => ''])))->filter('#jm-detail-recommendations');

        $compared = $render($card(true, new Reference('symfony.com/doc/<performance>', 'https://symfony.com/doc/current/performance.html')));

        static::assertSame(['php.ini', 'Current', 'Recommended'], $compared->filter('.jm-dlist--compared > p.jm-dlist__title > span')->each(static fn(Crawler $head): string => $head->text()));
        static::assertSame([null, 'true', 'true'], $compared->filter('.jm-dlist--compared > p.jm-dlist__title > span')->each(static fn(Crawler $head): ?string => $head->attr('aria-hidden')), 'each line says its own "Recommended"');
        static::assertSame(
            ['128 MB | Recommended: 256 MB', '— | Recommended: —'],
            $compared->filter('.jm-dlist__figure')->each(static fn(Crawler $figure): string => $figure->filter('dd.jm-dlist__value')->text() . ' | ' . $figure->filter('dd.jm-dlist__advised')->text()),
        );
        static::assertSame('jm-tag jm-tag--warn', $compared->filter('.jm-dlist__figure')->first()->filter('dd.jm-dlist__value > span')->attr('class'));
        static::assertSame(
            [2, 'opcache.memory_consumption'],
            [($label = $compared->filter('.jm-dlist__figure')->first()->filter('dt.jm-dlist__label--setting'))->filter('wbr')->count(), $label->text()],
            'the name of a setting breaks after a dot or an underscore before it breaks anywhere',
        );
        static::assertSame(
            ['a', 'https://symfony.com/doc/current/performance.html', 'noreferrer', 'symfony.com/doc/<performance>'],
            [($link = $compared->filter('.jm-card__head > #jm-detail-recommendations-reference'))->nodeName(), $link->attr('href'), $link->attr('rel'), $link->text()],
        );

        $plain = $render($card(false));

        static::assertCount(0, $plain->filter('.jm-dlist--compared, .jm-dlist__advised, .jm-dlist__head, .jm-dcard__reference'));
        static::assertSame('php.ini', $plain->filter('p.jm-dlist__title')->text());
    }

    public function testOnlySortableColumnsLinkAndHiddenRowsAreCounted(): void
    {
        $table = new Table('stubs', 'Stubs', [new Column('name', 'Name', false, 'name'), new Column('query', 'Query', false)], [
            new Row('k1', ['name' => new Cell('a')]),
            new Row('k2', ['name' => new Cell('b')]),
        ], 7, 'stub');

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);

        static::assertSame(1, substr_count($html, 'class="jm-sort"'));
        static::assertStringContainsString('7 more stubs not shown', $html);
    }

    public function testCountsUseThePluralOfTheNoun(): void
    {
        $one = new Table('stubs', 'Stubs', [new Column('name', 'Name', false)], [new Row('k1', ['name' => new Cell('a')])], 1, 'query', 'queries');
        $many = new Table('stubs', 'Stubs', [new Column('name', 'Name', false)], [new Row('k1', ['name' => new Cell('a')])], 2, 'query', 'queries');

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$one])), 'block' => Block::table($one)]);
        static::assertStringContainsString('1 more query not shown', $html);

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$many])), 'block' => Block::table($many)]);
        static::assertStringContainsString('2 more queries not shown', $html);
    }

    public function testTheHeadingNamesThePeriod(): void
    {
        $page = new Page(new StubScreen(), [], Period::SevenDays, 'name', 'asc', (new StubScreen())->sorts());

        $html = $this->render('page.html.twig', ['page' => $page, 'periods' => Period::cases()]);

        static::assertStringContainsString('Stub heading, last 7 days.', $html);
    }

    public function testTheZoneOfTheTabsIsEmptyWhileTheStackShowsNoneSoThatARefreshCanFillIt(): void
    {
        $page = new Page(new StubScreen(), [], Period::SevenDays, 'name', 'asc', (new StubScreen())->sorts());
        $tabs = new Tabs([new Tab('php', 'PHP', 'ok', 'dashboards/php', pinned: true)]);

        $empty = (new Crawler($this->render('page.html.twig', ['page' => $page, 'periods' => Period::cases(), 'tabs_zone' => true])))->filter('nav.jm-tabs[data-jm-slot="tabs"]');
        $filled = (new Crawler($this->render('page.html.twig', ['page' => $page, 'periods' => Period::cases(), 'tabs_zone' => true, 'tabs' => $tabs])))->filter('nav.jm-tabs[data-jm-slot="tabs"]');

        static::assertCount(1, $empty);
        static::assertSame('', $empty->html());
        static::assertSame(['jm-tab-overview', 'jm-tab-php'], $filled->filter('.jm-tabs__list a')->each(static fn(Crawler $tab): string => (string) $tab->attr('id')));
        static::assertCount(0, $filled->filter('[data-jm-tab], [role="tab"]'), 'the script keeps both for the tabs of a detail card');
        static::assertCount(0, (new Crawler($this->render('page.html.twig', ['page' => $page, 'periods' => Period::cases()])))->filter('.jm-tabs'));
    }

    public function testABlockThatIsNotReadyShowsItsPanelNextToTheOthers(): void
    {
        $page = new Page(new StubBlockScreen(), [
            Block::notice(new Notice('info', 'Hits')),
            Block::unavailable(Block::TABLE, BlockState::Empty, '<b>', '<b>'),
        ], null, '', '', []);

        $html = $this->render('_screen.html.twig', ['page' => $page]);

        static::assertStringContainsString('<div class="jm-screen" data-jm-state="mixed">', $html);
        static::assertStringContainsString('<strong>Hits</strong>', $html);
        static::assertStringContainsString('<h2 class="jm-state__title">&lt;b&gt;</h2>', $html);
        static::assertStringContainsString('<p class="jm-state__text">&lt;b&gt;</p>', $html);
        static::assertStringNotContainsString('<b>', $html);
    }

    public function testAScrollableTableRegionHasAStableId(): void
    {
        $table = $this->table([new Row('k1', ['name' => new Cell('a')])]);
        $hostile = new Table('"><i>', 'Stubs', [new Column('name', 'Name', false)], [new Row('k1', ['name' => new Cell('a')])]);

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);
        $escaped = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$hostile])), 'block' => Block::table($hostile)]);

        static::assertStringContainsString('<section class="jm-card jm-panel" id="jm-stubs-wrap" ', $html);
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

    public function testTheLinkToTheRestKeepsThePeriodAndTheSort(): void
    {
        $screen = new StubScreen('messages');
        $page = new Page($screen, [Block::notice(new Notice('info', 'Hits'))->withReading()], Period::SixHours, 'count', 'asc', $screen->sorts());

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'messages']);

        static::assertStringContainsString('<p class="jm-rest"><a data-jm-rest href="/host/page/messages?menu=3&amp;period=6h&amp;sort=count&amp;dir=asc&amp;rest=1">Load the rest</a></p>', $html);
    }

    public function testTheLinkToTheRestOfAScreenWithoutPeriodOnlyAsksForTheRest(): void
    {
        $page = new Page(new StubBlockScreen('stack'), [Block::notice(new Notice('info', 'Hits'))->withReading()], null, '', '', []);

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'stack']);

        static::assertStringContainsString('<p class="jm-rest"><a data-jm-rest href="/host/page/stack?menu=3&amp;rest=1">Load the rest</a></p>', $html);
    }

    public function testTheCountersTellTheCriticalAndWarningChecksApartAndOpenTheirListTheCriticalFirst(): void
    {
        $context = self::alertsContext([
            new Alert('requests.server_errors', 'bad', '35 server errors', 'Requests', 'requests', ['sort' => 'problems', 'dir' => 'desc']),
            new Alert('requests.slow', 'warn', '4 slow requests', 'Requests', 'requests', ['sort' => 'slow', 'dir' => 'desc'], 'jm-routes-wrap'),
        ], [
            new Alert('redis.end_of_life', 'warn', 'Redis 7.2 only receives security fixes', 'Redis', 'stack/redis', ['connection' => 'cache']),
        ]);

        foreach (['page.html.twig' => '.jm-header__inner > [data-jm-slot="alerts"]', '_screen.html.twig' => 'template[data-jm-slot-content="alerts"]'] as $template => $slot) {
            $html = $this->render($template, $context);
            $alerts = (new Crawler($html))->filter($slot);

            static::assertSame('Raised checks: 1 critical 2 warnings', $alerts->filter('button#jm-raised-toggle')->text(), $template);
            static::assertNull($alerts->filter('button#jm-raised-toggle')->attr('title'), $template . ': its name already says the counts');
            static::assertSame(
                [['jm-raised__count jm-raised__count--bad', '1 critical', 'jm-card__dot jm-card__dot--bad jm-raised__mark'], ['jm-raised__count jm-raised__count--warn', '2 warnings', 'jm-card__dot jm-card__dot--warn jm-raised__mark']],
                $alerts->filter('button#jm-raised-toggle .jm-raised__count')->each(static fn(Crawler $count): array => [$count->attr('class'), $count->attr('title'), $count->filter('.jm-card__dot')->attr('class')]),
                $template . ': one button, each count with the shape of its tone',
            );
            static::assertSame('jm-raised-list', $alerts->filter('button')->attr('popovertarget'), $template);
            static::assertSame('1 critical · 2 warnings', $alerts->filter('[popover]#jm-raised-list .jm-raised__head')->text(), $template);
            static::assertSame(
                ['Critical 35 server errors Requests', 'Warning Redis 7.2 only receives security fixes Redis', 'Warning 4 slow requests Requests'],
                $alerts->filter('.jm-raised__item')->each(static fn(Crawler $item): string => $item->text()),
                $template . ': the critical ones first, then in the order of the page',
            );
            static::assertSame(
                [
                    ['/host/page/requests?menu=3&period=1h&sort=problems&dir=desc', '/host/fragment/requests?menu=3&period=1h&sort=problems&dir=desc', 'jm-alert-requests-requests.server_errors', 'bad'],
                    ['/host/page/stack/redis?menu=3&period=1h&connection=cache', '/host/fragment/stack/redis?menu=3&period=1h&connection=cache', 'jm-alert-stack%2Fredis-redis.end_of_life', 'warn'],
                    ['/host/page/requests?menu=3&period=1h&sort=slow&dir=desc#jm-routes-wrap', '/host/fragment/requests?menu=3&period=1h&sort=slow&dir=desc', 'jm-alert-requests-requests.slow', 'warn'],
                ],
                $alerts->filter('a.jm-raised__item')->each(static fn(Crawler $link): array => [$link->attr('href'), $link->attr('data-jm-modal'), $link->attr('id'), $link->attr('data-jm-severity')]),
                $template,
            );

            foreach (['a string', new \ArrayObject(['alerts' => [], 'counts' => [], 'tone' => 'bad', 'count' => 9, 'words' => 'x', 'mention' => 'x']), new \stdClass(), true, null] as $global) {
                static::assertSame($html, $this->render($template, $context, array_fill_keys(['alert', 'alerts', 'count', 'words', 'root', 'target', 'period_query'], $global)), $template);
            }
        }
    }

    public function testAnAlertOfAScreenThatIsNotAvailableIsNotALink(): void
    {
        $context = self::alertsContext([new Alert('requests.slow', 'warn', '4 slow requests', 'Requests', 'requests')], []);
        $alerts = (new Crawler($this->render('page.html.twig', ['screens' => ['stack'], 'modals' => []] + $context)))->filter('.jm-header .jm-raised__item');

        static::assertSame(['span'], $alerts->each(static fn(Crawler $item): string => $item->nodeName()));
        static::assertSame('Warning 4 slow requests Requests', $alerts->text());
    }

    public function testWithoutRaisedCheckTheSlotOfTheCountersIsEmpty(): void
    {
        $context = self::alertsContext([], []);

        foreach (['page.html.twig' => '<div class="jm-raised" data-jm-slot="alerts"></div>', '_screen.html.twig' => '<template data-jm-slot-content="alerts"></template>'] as $template => $slot) {
            static::assertStringContainsString($slot, $this->render($template, $context), $template);
        }
    }

    public function testTheTextsOfAnAlertAreEscaped(): void
    {
        $h = self::HOSTILE;
        $html = $this->render('page.html.twig', self::alertsContext([new Alert($h, 'bad', $h, $h, 'requests', [$h => $h], $h)], []));
        $link = (new Crawler($html))->filter('.jm-header a.jm-raised__item');

        static::assertSame('Critical ' . $h . ' ' . $h, $link->text());
        static::assertSame($h, $link->attr('data-jm-alert'));
        static::assertSame('/host/page/requests?menu=3&period=1h&%3Cb%3E%26%22x=%3Cb%3E%26%22x#' . $h, $link->attr('href'));
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
    }

    public function testTheDrawerHoldsACardOfPreferencesAndACardOfTheConfigurationFile(): void
    {
        $drawer = new Drawer([new CardSetting('Storage', 'default', 'jmonitor.storage.connection')]);
        $context = ['page' => new Page(new StubBlockScreen(), [], Period::OneHour, '', '', [], drawer: $drawer), 'path' => '', 'periods' => Period::cases(), 'standalone' => true];
        $html = $this->render('page.html.twig', $context);
        $toolbar = (new Crawler($html))->filter('.jm-toolbar');
        $panel = $toolbar->filter('[popover]#jm-drawer');

        static::assertSame('jm-drawer', $toolbar->filter('button#jm-drawer-toggle')->attr('popovertarget'));
        static::assertGreaterThan(strpos($html, 'data-jm-live-toggle'), strpos($html, 'id="jm-drawer-toggle"'), 'the button closes the toolbar');
        static::assertSame(['Settings', 'Settings'], [$toolbar->filter('#jm-drawer-toggle')->attr('aria-label'), $panel->filter('#jm-drawer-title')->text()]);
        static::assertSame(['Preferences', 'Configuration file'], $panel->filter('h3')->each(static fn(Crawler $h3): string => $h3->text()));
        static::assertSame(
            [['preferences', true, 'Saved in this browser'], ['configuration', false, 'Read-only']],
            $panel->filter('details.jm-card.jm-fold')->each(static fn(Crawler $card): array => [$card->attr('data-jm-fold'), $card->attr('open') !== null, $card->filter('summary > .jm-fold__mention')->text()]),
        );
        static::assertCount(2, $panel->filter('summary > .jm-card__icon > svg'));
        static::assertNotNull($panel->filter('[data-jm-fold="preferences"]')->attr('hidden'), 'the choice is only offered by the script');
        static::assertSame([['initials', true], ['gravatar', false]], $panel->filter('input[data-jm-avatars]')->each(static fn(Crawler $input): array => [$input->attr('value'), $input->attr('checked') !== null]));
        static::assertSame('Storage default jmonitor.storage.connection', $panel->filter('[data-jm-setting="Storage"]')->text());

        $refreshed = (new Crawler($this->render('_screen.html.twig', $context)))->filter('template[data-jm-slot-content="drawer"]');

        static::assertSame(trim($panel->filter('[data-jm-slot="drawer"]')->html()), trim($refreshed->html()), 'a refresh that changes nothing leaves the drawer as it is');

        foreach (['a string', new \ArrayObject(['settings' => []]), new \stdClass(), true, null] as $global) {
            static::assertSame($html, $this->render('page.html.twig', $context, array_fill_keys(['drawer', 'version', 'setting', 'mark'], $global)));
        }
    }

    public function testTheVersionStandsBesideTheBrandAndOpensTheDetailsOfJmonitor(): void
    {
        $context = static fn(?Version $version, array $screens = ['jmonitor']): array => ['page' => new Page(new StubBlockScreen(), [], Period::SixHours, '', '', [], version: $version), 'path' => '', 'periods' => Period::cases(), 'standalone' => true, 'screens' => $screens, 'modals' => $screens];
        $html = $this->render('page.html.twig', $context(new Version('v3.0.0', '3.1.0 available')));
        $badge = (new Crawler($html))->filter('.jm-header__inner > .jm-brand + .jm-version[data-jm-slot="version"] > a#jm-version-open');

        static::assertSame(['JMonitor v3.0.0, 3.1.0 available', 'JMonitor details · 3.1.0 available'], [$badge->text(), $badge->attr('title')], 'the dot is never told by its colour alone');
        static::assertSame(['/host/page/jmonitor?menu=3&period=6h', '/host/fragment/jmonitor?menu=3&period=6h'], [$badge->attr('href'), $badge->attr('data-jm-modal')]);
        static::assertCount(1, $badge->filter('.jm-version__dot[aria-hidden="true"]'));

        $refreshed = (new Crawler($this->render('_screen.html.twig', $context(new Version('v3.0.0', '3.1.0 available')))))->filter('template[data-jm-slot-content="version"]');
        static::assertSame((new Crawler($html))->filter('[data-jm-slot="version"]')->html(), $refreshed->html(), 'a refresh that changes nothing leaves the version as it is');

        $current = (new Crawler($this->render('page.html.twig', $context(new Version('v3.0.0')))))->filter('#jm-version-open');
        static::assertSame(['JMonitor v3.0.0', 'JMonitor details'], [$current->text(), $current->attr('title')]);
        static::assertCount(0, $current->filter('.jm-version__dot'));

        $alone = (new Crawler($this->render('page.html.twig', $context(new Version('v3.0.0'), []))))->filter('.jm-version');
        static::assertSame([0, 'JMonitor v3.0.0'], [$alone->filter('a')->count(), $alone->filter('span.jm-version__badge')->text()], 'without tables to show, the version opens nothing');

        static::assertStringNotContainsString('jm-version', $this->render('page.html.twig', $context(null)));

        $hostile = $this->render('page.html.twig', $context(new Version(self::HOSTILE, self::HOSTILE)));
        static::assertStringNotContainsString('<b>', $hostile);
        static::assertStringNotContainsString('&"x', $hostile);
        foreach (['a string', new \stdClass(), true, null] as $global) {
            static::assertSame($html, $this->render('page.html.twig', $context(new Version('v3.0.0', '3.1.0 available')), array_fill_keys(['version', 'period', 'linked', 'period_query'], $global)));
        }
    }

    public function testWithoutDrawerTheToolbarHasNoButtonForIt(): void
    {
        $context = ['page' => new Page(new StubBlockScreen(), [], Period::OneHour, '', '', []), 'path' => '', 'periods' => Period::cases(), 'standalone' => true];

        static::assertStringNotContainsString('jm-drawer', $this->render('page.html.twig', $context));
        static::assertStringNotContainsString('jm-drawer', $this->render('_screen.html.twig', $context));
    }

    public function testTheTvModeIsAHiddenButtonBeforeTheSettingsAndAHeadWithTheBrand(): void
    {
        $page = new Page(new StubBlockScreen(), [], Period::SixHours, '', '', [], drawer: new Drawer([]));
        $context = ['page' => $page, 'path' => '', 'periods' => Period::cases()];
        $html = $this->render('page.html.twig', $context + ['tv' => true]);
        $crawler = new Crawler($html);
        $button = $crawler->filter('.jm-toolbar > button#jm-tv-toggle[data-jm-tv-toggle]');

        static::assertSame(['TV mode', 'TV mode'], [$button->attr('aria-label'), $button->attr('title')]);
        static::assertNotNull($button->attr('hidden'), 'the mode is only offered by the script');
        static::assertGreaterThan(strpos($html, 'data-jm-live-toggle'), strpos($html, 'id="jm-tv-toggle"'));
        static::assertLessThan(strpos($html, 'id="jm-drawer-toggle"'), strpos($html, 'id="jm-tv-toggle"'));

        $head = $crawler->filter('.jm-main > [data-jm-tv-head]');
        static::assertSame('JMonitor', $head->text(), 'the script moves the version, the counters and the toolbar of the page into it');
        static::assertCount(1, $head->filter('svg[aria-hidden="true"]'));
        static::assertCount(0, $crawler->filter('[data-jm-content] [data-jm-tv-head]'), 'a refresh leaves the head of the mode alone');
        static::assertSame(['1h', '6h', '24h', '7d'], $crawler->filter('.jm-period a')->extract(['data-jm-period']), 'the script changes the period of the mode by them');

        static::assertStringNotContainsString('jm-tv', $this->render('page.html.twig', $context));
    }

    public function testTheStandalonePageOfTheOverviewAloneOffersToWidenIt(): void
    {
        $context = ['page' => new Page(new StubBlockScreen(), [], Period::OneHour, '', '', []), 'path' => '', 'periods' => Period::cases()];
        $crawler = new Crawler($this->render('page.html.twig', $context + ['tv' => true, 'standalone' => true]));
        $button = $crawler->filter('main > [data-jm-wide][hidden] > button[data-jm-wide-toggle]');

        static::assertSame(['Expand the page', 'false', null], [$button->attr('aria-label'), $button->attr('aria-expanded'), $button->attr('title')]);
        static::assertSame('Expand', $button->filter('[data-jm-wide-label][aria-hidden="true"]')->text());
        static::assertCount(0, $crawler->filter('[data-jm-content] [data-jm-wide]'), 'a refresh leaves the button alone');
        static::assertStringNotContainsString('jm-wide', $this->render('page.html.twig', $context + ['tv' => true, 'standalone' => false]));
        static::assertStringNotContainsString('jm-wide', $this->render('page.html.twig', $context + ['standalone' => true]));
    }

    public function testTheTextsOfTheDrawerAreEscaped(): void
    {
        $h = self::HOSTILE;
        $drawer = new Drawer([new CardSetting($h, $h, $h)]);
        $html = $this->render('page.html.twig', ['page' => new Page(new StubBlockScreen(), [], Period::OneHour, '', '', [], drawer: $drawer), 'path' => '', 'periods' => Period::cases()]);

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        static::assertSame($h, (new Crawler($html))->filter('[data-jm-setting]')->attr('data-jm-setting'));
    }

    public function testAUserShowsItsAvatarBeforeItsNameInATableAndInADigest(): void
    {
        $user = Cell::user('alice@example.com');
        $avatar = '<span class="jm-avatar jm-avatar--' . $user->data['tint'] . '" aria-hidden="true" data-jm-gravatar="' . hash('sha256', 'alice@example.com') . '">A</span>';
        $table = new Table('users', 'Users', [new Column('user', 'User', false)], [new Row('h1', ['user' => $user]), new Row('h2', ['user' => Cell::user('bob')])]);
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);

        static::assertStringContainsString($avatar . 'alice@example.com', $html);
        static::assertStringContainsString('aria-hidden="true">B</span>bob', $html, 'a name that is not an email address keeps its initial alone');

        $digest = new Digest('users', 'Users', 'ok', [], table: DigestTable::of([new Column('user', 'User', false, 'user')], [new Row('h1', ['user' => $user])], [], new CardSort('user')));
        $html = $this->render('block/digests.html.twig', ['page' => $this->page(new ScreenView()), 'block' => Block::digests([$digest])]);

        static::assertStringContainsString($avatar, $html);
        static::assertSame('alice@example.com', (new Crawler($html))->filter('tbody th .jm-digest__name')->text());
    }

    public function testATrackDrawsItsBandsAndItsMarksUnderTheInstantsAndTheKeysOfItsColumn(): void
    {
        $active = array_fill(0, 60, false);
        [$active[0], $active[1], $active[10]] = [true, true, true];
        $track = new Track($active, [1 => ['tone' => 'warn', 'text' => '1 slow <b>request</b>'], 10 => ['tone' => 'bad', 'text' => '2 server errors']], 'Active in 3 of 60 "intervals"');
        $scale = new TrackScale([1800000000 - 3540, 1800000000 - 1740, 1800000000], ['band' => 'Active', 'warn' => 'Slow request', 'bad' => 'Server error']);
        $table = new Table('users', 'Users', [new Column('user', 'User', false), new Column('track', 'Activity', false, scale: $scale)], [new Row('h1', ['user' => new Cell('alice'), 'track' => Cell::track($track)])]);
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);
        $crawler = new Crawler($html);
        $drawn = $crawler->filter('tbody td.jm-col-track svg.jm-track');

        static::assertSame(['img', 'Active in 3 of 60 "intervals"'], [$drawn->attr('role'), $drawn->attr('aria-label')]);
        static::assertStringContainsString('viewBox="0 0 600 18" preserveAspectRatio="none"', $html);
        static::assertSame([['0', '20', '5', '8'], ['100', '10', '5', '8']], $drawn->filter('rect.jm-track__band')->each(static fn(Crawler $band): array => [$band->attr('x'), $band->attr('width'), $band->attr('y'), $band->attr('height')]));
        static::assertSame(
            [['jm-track__mark jm-track__mark--warn', '11', '3', '12', '1 slow <b>request</b>'], ['jm-track__mark jm-track__mark--bad', '101', '0', '18', '2 server errors']],
            $drawn->filter('rect.jm-track__mark')->each(static fn(Crawler $mark): array => [$mark->attr('class'), $mark->attr('x'), $mark->attr('y'), $mark->attr('height'), $mark->filter('title')->text()]),
        );
        static::assertStringNotContainsString('<b>', $html);

        $header = $crawler->filter('thead th.jm-col-track');
        static::assertSame('Activity', $header->filter('.jm-visually-hidden')->text());
        static::assertSame(['1799996460', '1799998260', '1800000000'], $header->filter('.jm-track-times[aria-hidden="true"] time[hidden]')->each(static fn(Crawler $time): ?string => $time->attr('data-jm-at')));
        static::assertSame(['Active', 'Slow request', 'Server error'], $crawler->filter('.jm-panel__header .jm-track-keys[aria-hidden="true"] .jm-track-keys__key')->each(static fn(Crawler $key): string => $key->text()));
        static::assertSame(
            ['jm-track__band', 'jm-track__mark jm-track__mark--warn', 'jm-track__mark jm-track__mark--bad'],
            $crawler->filter('.jm-track-keys__swatch rect')->each(static fn(Crawler $swatch): ?string => $swatch->attr('class')),
        );

        $plain = $this->table([new Row('k1', ['name' => new Cell('a')])]);
        static::assertStringNotContainsString('jm-track', $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$plain])), 'block' => Block::table($plain)]));
    }

    /**
     * @param list<Alert> $application
     * @param list<Alert> $stack
     *
     * @return array<string, mixed>
     */
    private static function alertsContext(array $application, array $stack): array
    {
        $blocks = [
            Block::stack(new StackGlance(alerts: $stack)),
            Block::digests([new Digest('requests', 'Requests', 'bad', [[new DigestFigure('Requests', '12')]], alerts: $application)]),
        ];

        return [
            'page' => new Page(new StubBlockScreen(), $blocks, Period::OneHour, '', '', []),
            'path' => '',
            'periods' => Period::cases(),
            'standalone' => true,
            'screens' => ['requests', 'stack'],
            'modals' => ['requests'],
        ];
    }

    public function testTheHeaderHoldsNoMenuAndTheRefreshedPartNoSlotOfIt(): void
    {
        $context = ['page' => new Page(new StubBlockScreen(), [], Period::OneHour, '', '', []), 'path' => 'probe', 'periods' => Period::cases()];

        foreach ([false, true] as $standalone) {
            $html = $this->render('page.html.twig', $context + ['standalone' => $standalone]);

            static::assertStringNotContainsString('jm-nav', $html);
            static::assertSame(['alerts'], array_values(array_unique((new Crawler($html))->filter('[data-jm-slot], [data-jm-slot-content]')->each(static fn(Crawler $slot): string => (string) ($slot->attr('data-jm-slot') ?? $slot->attr('data-jm-slot-content'))))));
        }

        $hosted = new Crawler($this->render('page.html.twig', $context + ['host_header' => true]));

        static::assertCount(0, $hosted->filter('.jm-header, .jm-toolbar, .jm-raised'), 'the host shows the toolbar and the counters in its own header');
    }

    public function testAPeriodThatIsOffIsShownWithoutALinkAndKeepsTheOneChosen(): void
    {
        $context = ['page' => new Page(new StubBlockScreen('overview'), [], Period::SixHours, '', '', []), 'path' => '', 'periods' => Period::cases()];
        $period = (new Crawler($this->render('page.html.twig', $context + ['period_off' => true])))->filter('.jm-toolbar nav.jm-period');

        static::assertSame(['jm-period jm-period--off', 'Period', 'The stack is read live'], [$period->attr('class'), $period->attr('aria-label'), $period->attr('title')]);
        static::assertSame(array_map(static fn(Period $case): string => $case->label(), Period::cases()), $period->filter('a[role="link"][aria-disabled="true"]')->each(static fn(Crawler $item): string => $item->text()));
        static::assertCount(0, $period->filter('a[href], a[data-jm-period]'));
        static::assertSame(['6h'], $period->filter('a.is-active[aria-current="true"]')->each(static fn(Crawler $item): string => $item->text()));

        $on = (new Crawler($this->render('page.html.twig', $context)))->filter('.jm-toolbar nav.jm-period');

        static::assertSame('jm-period', $on->attr('class'));
        static::assertCount(\count(Period::cases()), $on->filter('a[href][data-jm-period]'));
    }

    public function testTheToolbarOfAScreenWithoutPeriodHoldsNoParagraph(): void
    {
        $page = new Page(new StubBlockScreen('stack'), [], null, '', '', []);
        $context = ['page' => $page, 'path' => 'stack', 'periods' => Period::cases(), 'actions' => ['refresh' => 'Refresh']];
        $toolbar = (new Crawler($this->render('page.html.twig', $context)))->filter('.jm-toolbar');

        static::assertSame('Read right now, no period', $toolbar->filter('.jm-toolbar__note')->text());
        static::assertCount(1, $toolbar->filter('form button'));
        static::assertCount(0, $toolbar->filter('p'));
    }

    public function testTheLiveIndicatorIsAHiddenButtonWithAStateAndAnAge(): void
    {
        $page = new Page(new StubBlockScreen(), [], Period::OneHour, '', '', []);
        $context = ['page' => $page, 'path' => 'probe', 'periods' => Period::cases()];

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
            static::assertSame('updated just now', $live->filter('.jm-live__age[aria-hidden="true"] > [data-jm-live-age]')->text());
            static::assertSame('updated 59 min ago', $live->filter('.jm-live__age[aria-hidden="true"] > [data-jm-live-room]')->text());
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

    public function testEveryIconIsADecorativeDrawingInTheColourOfItsText(): void
    {
        $line = ['line', '0 0 24 24', '2', false];
        $expected = [
            'requests' => $line,
            'queries' => $line,
            'cache' => $line,
            'http' => $line,
            'exceptions' => $line,
            'users' => $line,
            'background' => $line,
            'background-messages' => $line,
            'background-tasks' => $line,
            'background-commands' => $line,
            'clock' => $line,
            'late' => $line,
            'overview' => $line,
            'recurrence' => $line,
            'preferences' => $line,
            'configuration' => $line,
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

    public function testTheNoticeOfLucideNamesTheLineIconsOfTheFolder(): void
    {
        $folder = __DIR__ . '/../../templates/dashboard/icon';
        $lines = [];
        foreach (glob($folder . '/*.html.twig') ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'jm-icon--line')) {
                $lines[] = basename($file, '.html.twig');
            }
        }
        sort($lines);

        static::assertSame(1, preg_match('/^The icons (.+) of this folder come from Lucide/', (string) file_get_contents($folder . '/LICENSE-lucide'), $match));
        $named = preg_split('/, | and /', $match[1]) ?: [];
        sort($named);

        static::assertNotSame([], $lines);
        static::assertSame($lines, $named);
        static::assertStringContainsString('(templates/dashboard/icon/LICENSE-lucide)', (string) file_get_contents(__DIR__ . '/../../THIRD-PARTY-NOTICES.md'));
    }

    public function testAnIconThatIsNotKnownDrawsNothing(): void
    {
        foreach ([null, '', 'memcached', 'Requests', '../page', "requests\n", 'icon/requests'] as $name) {
            static::assertSame('', $this->render('_icon.html.twig', ['name' => $name]), var_export($name, true));
        }
    }

    /**
     * @return iterable<string, array{Block}>
     */
    public static function hostileStackBlocks(): iterable
    {
        $h = self::HOSTILE;
        $mark = new Mark('warn', $h);

        yield 'notice' => [Block::notice(new Notice('bad', $h, $h))];
        yield 'component head' => [Block::componentHead(new ComponentHead($h, $h, 'bad', $h, [$h], true, 1800000000, $h))];
        yield 'component checks' => [Block::componentChecks([new ComponentCheck($h, $h, 'bad', $h, $h, $h, $h), new ComponentCheck($h, $h, 'info', $h, $h)])];
        yield 'figure boxes' => [Block::figureBoxes([FigureBox::beingRead($h)])];
        $parts = [
            new Gauge($h, $h, 42.0, 'warn', $h, $h, $h),
            new Gauge($h, Tile::NO_VALUE, null, 'info', hint: $h),
            new FigureList([new Figure($h, $h, $h, $mark, setting: true, badge: 'ok'), new Figure($h, hint: $h), new Figure($h, $h, mark: $mark, link: $h), new Figure($h, $h, detail: $h)], $h, true),
            new BigValue($h, $h, $h),
            new BigValue($h, $h, labelled: true, mark: $mark, hint: $h),
            new BigValue($h, Tile::NO_VALUE, labelled: true, hint: $h),
            new NameList([$h, $h], true),
            new NameList([$h], inline: true),
            new ShareBar($h, [new SharePart('used', $h, 3, $h, $h), new SharePart('free', $h, 0, $h)], 'warn', $h, new ShareTick($h, 2, $h, $h, $mark)),
            new ShareBar($h, [new SharePart('used', $h, 3, $h, $h), new SharePart('free', $h, 1, $h, $h, bare: true)], 'ok'),
            new FigureList([new Figure($h, $h)], $h, narrow: true),
        ];
        yield 'detail row' => [Block::detailRow(new DetailRow([
            new DetailColumn([new DetailCard($h, $h, [new DetailZone($parts)], badges: [new ValueBadge($h, 'ok', $h), new ValueBadge($h)], age: new BoxAge($h, 'warn', $h))], 2),
            new DetailCard($h, $h, [new DetailZone($parts, 3), new DetailZone($parts)], bounded: true, weight: 3),
            new DetailCard($h, $h, tabs: [new DetailTab($h, $parts, 4), new DetailTab($h, $parts)], bounded: true, age: new BoxAge($h, null, $h)),
            new DetailCard($h, $h, badges: [new ValueBadge($h)]),
        ]))];
    }

    #[DataProvider('hostileStackBlocks')]
    public function testEachStackBlockEscapesWhatItShows(Block $block): void
    {
        $html = $this->screen($block);

        static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
    }

    public function testACardOfADetailIsNamedByItsTitleAndKeepsItsIdentifiersAcrossARefresh(): void
    {
        $config = new DetailCard('config', 'Config', [new DetailZone([new FigureList([
            new Figure('memory_limit', '128 MB', setting: true),
            new Figure('display_errors', 'on', mark: new Mark('warn', 'Warning'), setting: true),
            new Figure('log_errors', 'off', setting: true, badge: 'warn'),
            new Figure('preload', 'Disabled', setting: true, badge: 'neutral'),
            new Figure('error_log', Tile::NO_VALUE, 'the log of the web server', setting: true),
        ])])], bounded: true, weight: 3);
        $files = new DetailCard('inventory', 'INI files and extensions', tabs: [
            new DetailTab('INI files', [new NameList(['/etc/php.ini', 'conf.d/opcache.ini'], true)], 2),
            new DetailTab('Extensions', [new NameList(['apcu', 'Core'], inline: true)], 2),
        ], bounded: true, narrow: true);
        $opcache = new DetailCard('opcache', 'OPcache', [
            new DetailZone([new Gauge('Memory usage', '92 %', 92.4, 'warn', 'Almost full', '88 MB / 95 MB'), new FigureList([new Figure('Used', '83 MB')])], 3),
            new DetailZone([new Gauge('Hit rate', Tile::NO_VALUE, null, 'info', hint: 'at the next refresh')], 2),
        ], badges: [new ValueBadge('Enabled', 'ok'), new ValueBadge('CLI: disabled')], age: new BoxAge('read 2 min ago', 'warn', 'It did not answer.'));
        $version = new DetailCard('version', 'PHP version', [new DetailZone([new BigValue('Version', '8.4.23', 'Debian build')])], badges: [new ValueBadge('Active support', 'ok', 'Active support until 31 Dec 2026')]);

        $crawler = new Crawler($this->screen(
            Block::detailRow(new DetailRow([new DetailColumn([$version], 2), $config, $files])),
            Block::detailRow(new DetailRow([$opcache, new DetailCard('fpm', 'PHP-FPM', badges: [new ValueBadge('Not detected')])])),
        ));

        static::assertSame(2, $crawler->filter('.jm-drow')->count());
        static::assertSame(
            ['jm-drow__item jm-drow__item--w2 jm-dcolumn', 'jm-card jm-dcard jm-drow__item jm-drow__item--w3 jm-dcard--bounded', 'jm-card jm-dcard jm-drow__item jm-drow__item--w1 jm-dcard--bounded jm-dcard--narrow'],
            $crawler->filter('.jm-drow')->first()->children()->each(static fn(Crawler $item): string => (string) $item->attr('class')),
        );
        static::assertSame(['PHP version', 'Config', 'INI files and extensions', 'OPcache', 'PHP-FPM'], $crawler->filter('section.jm-dcard')->each(static fn(Crawler $card): string => (string) $card->attr('aria-label')));

        $body = $crawler->filter('#jm-detail-config-body');
        static::assertSame(['region', '0', 'Config'], [$body->attr('role'), $body->attr('tabindex'), $body->attr('aria-label')], 'a bounded card scrolls from the keyboard, under its name');
        static::assertNull($crawler->filter('#jm-detail-opcache-body')->attr('tabindex'));
        static::assertSame(
            ['128 MB', 'on Warning', 'off', 'Disabled', '— the log of the web server'],
            $crawler->filter('#jm-detail-config .jm-dlist__value')->each(static fn(Crawler $value): string => trim((string) preg_replace('/\s+/', ' ', $value->text()))),
        );
        static::assertSame(
            ['jm-tag jm-tag--warn', 'jm-tag'],
            $crawler->filter('#jm-detail-config .jm-dlist__value > .jm-tag')->reduce(static fn(Crawler $tag): bool => !str_contains($tag->text(), 'Warning'))->each(static fn(Crawler $tag): string => (string) $tag->attr('class')),
            'a value in a badge takes its tone, a neutral one none',
        );
        static::assertSame('', $crawler->filter('#jm-detail-config [data-jm-figure="error_log"]')->attr('data-jm-value'));

        $tabs = $crawler->filter('#jm-detail-inventory [role="tablist"] [role="tab"]');
        static::assertSame([
            ['jm-detail-inventory-tab-1', 'jm-detail-inventory-pane-1', 'true', null],
            ['jm-detail-inventory-tab-2', 'jm-detail-inventory-pane-2', 'false', '-1'],
        ], $tabs->each(static fn(Crawler $tab): array => [$tab->attr('id'), $tab->attr('aria-controls'), $tab->attr('aria-selected'), $tab->attr('tabindex')]));
        static::assertSame(['INI files 2', 'Extensions 2'], $tabs->each(static fn(Crawler $tab): string => $tab->text()));
        static::assertSame([null, ''], $crawler->filter('#jm-detail-inventory [role="tabpanel"]')->each(static fn(Crawler $pane): ?string => $pane->attr('hidden')));
        static::assertSame(['/etc/php.ini', 'conf.d/opcache.ini'], $crawler->filter('#jm-detail-inventory-pane-1 li')->each(static fn(Crawler $name): string => $name->text()));
        static::assertSame('apcu, Core', $crawler->filter('#jm-detail-inventory-pane-2 p.jm-names--inline')->text());

        $gauge = $crawler->filter('#jm-detail-opcache figure.jm-dgauge')->first();
        static::assertSame(['jm-dgauge jm-dgauge--warn', 'Memory usage', '92 %'], [$gauge->attr('class'), $gauge->attr('data-jm-figure'), $gauge->attr('data-jm-value')]);
        static::assertSame('Memory usage', $gauge->filter('figcaption')->text(), 'its label names the figure');
        static::assertStringContainsString('stroke-dasharray="92.4 100"', $gauge->html());
        static::assertSame(['88 MB / 95 MB', 'Almost full'], [$gauge->filter('.jm-dgauge__detail')->text(), $gauge->filter('.jm-tag.jm-tag--warn')->text()]);
        $missing = $crawler->filter('#jm-detail-opcache figure.jm-dgauge')->last();
        static::assertSame(
            ['', 0, 'at the next refresh'],
            [$missing->attr('data-jm-value'), $missing->filter('.jm-dgauge__fill')->count(), $missing->filter('.jm-visually-hidden')->text()],
            'a gauge without value draws only its track and says why to a screen reader',
        );
        static::assertSame(2, $crawler->filter('#jm-detail-opcache .jm-dzones > .jm-dzone')->count());
        static::assertSame(['Enabled', 'CLI: disabled'], $crawler->filter('#jm-detail-opcache .jm-dcard__badges .jm-tag')->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['read 2 min ago', 'It did not answer.'], [$crawler->filter('#jm-detail-opcache .jm-dcard__age')->text(), $crawler->filter('#jm-detail-opcache .jm-dcard__age')->attr('title')]);

        static::assertSame(['8.4.23', 'Debian build'], [$crawler->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'), $crawler->filter('#jm-detail-version .jm-bigvalue__note')->text()]);
        static::assertSame('Active support until 31 Dec 2026', $crawler->filter('#jm-detail-version .jm-dcard__badges .jm-visually-hidden')->text(), 'the dates of a badge are read on hover and by a screen reader');
        static::assertSame([0, 'jm-card jm-dcard jm-drow__item jm-drow__item--w1 jm-dcard--bare'], [$crawler->filter('#jm-detail-fpm .jm-card__body')->count(), $crawler->filter('#jm-detail-fpm')->attr('class')]);
    }

    public function testAValueAmongTheZonesOfACardSaysItsLabelAndTheMarkOfItsCheck(): void
    {
        $crawler = new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('sessions', 'Sessions and locks', [
            new DetailZone([new BigValue('Blocked sessions', '2', labelled: true, mark: new Mark('warn', 'Warning'), hint: 'the longest for 45 s')]),
            new DetailZone([new BigValue('Transactions', Tile::NO_VALUE, labelled: true, hint: 'at the next refresh')]),
            new DetailZone([new BigValue('Oldest transaction', '5 min')]),
        ])]))));
        $values = $crawler->filter('#jm-detail-sessions .jm-bigvalue');

        static::assertSame(
            [
                ['jm-bigvalue jm-bigvalue--labelled', 'Blocked sessions', '2', 'the longest for 45 s', 'Blocked sessions', 'Warning'],
                ['jm-bigvalue jm-bigvalue--labelled', 'Transactions', '', 'at the next refresh', 'Transactions', null],
                ['jm-bigvalue', 'Oldest transaction', '5 min', null, null, null],
            ],
            $values->each(static fn(Crawler $value): array => [
                $value->attr('class'),
                $value->attr('data-jm-figure'),
                $value->attr('data-jm-value'),
                $value->attr('title'),
                $value->filter('.jm-bigvalue__label')->count() === 0 ? null : $value->filter('.jm-bigvalue__label')->text(),
                $value->filter('.jm-tag')->count() === 0 ? null : $value->filter('.jm-tag')->text(),
            ]),
        );
        static::assertSame('jm-tag jm-tag--warn jm-bigvalue__mark', $values->first()->filter('.jm-tag')->attr('class'));
        static::assertSame('at the next refresh', $values->eq(1)->filter('.jm-visually-hidden')->text(), 'a missing value says why to a screen reader');
    }

    public function testAMarkAlwaysCarriesItsWord(): void
    {
        foreach (['bad', 'warn', 'ok', 'unknown', 'info'] as $tone) {
            $mark = new Mark($tone, 'Word ' . $tone);
            $expected = '<span class="jm-mark jm-mark--' . $tone . '">Word ' . $tone . '</span>';

            $block = Block::instances(new InstanceNav([new InstanceNavRow('Connections', [new InstanceNavItem('main', 'stack/mysql', [], mark: $mark)])]));

            static::assertStringContainsString($expected, $this->screen($block), $tone);
        }
    }

    public function testNeighbouringWordsAreSeparatedInTheText(): void
    {
        $crawler = new Crawler($this->screen(
            Block::notice(new Notice('bad', 'The stack could not be read')),
            Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'warn', 'MySQL 8.4.3', ['read 2 min ago'], address: 'db.internal:3306')),
            Block::componentChecks([new ComponentCheck('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', 'Raise it.', null, 'read 2 min ago')]),
        ));

        static::assertSame('Error The stack could not be read', $crawler->filter('.jm-notice__title')->text());
        static::assertSame('MySQL · main MySQL 8.4.3 db.internal:3306 read 2 min ago', $crawler->filter('.jm-chead__line')->text());
        static::assertSame('Warning OPcache memory is 92.4 % full php.opcache_memory read 2 min ago Raise it.', $crawler->filter('.jm-ccheck')->text());
        static::assertSame('Checks', $crawler->filter('.jm-cchecks .jm-card__title')->text());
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
        ));

        $links = $crawler->filter('a[href]')->each(static fn(Crawler $a): string => (string) $a->attr('href'));

        static::assertCount(3, $links);
        foreach ($links as $i => $link) {
            $url = parse_url($link);
            static::assertSame('/host/page/stack/mysql', $url['path'] ?? null);
            parse_str($url['query'] ?? '', $query);
            static::assertSame($names[$i], $query['connection'] ?? null, $link);
        }
    }

    public function testASectionIsNamedByItsTitleAndItsTableHasNoTitleOfItsOwn(): void
    {
        $table = $this->table([new Row('k1', ['name' => new Cell('a'), 'count' => new Cell('3')])]);
        $section = new Section('commands', 'Commands', [Block::notice(new Notice('info', 'No transport to count')), Block::table($table)], 'count', 'desc', ['count' => 'desc', 'name' => 'asc']);

        $html = $this->composed(Block::section($section));
        $crawler = new Crawler($html);
        $element = $crawler->filter('.jm-screen > section.jm-part');

        static::assertCount(1, $element);
        static::assertSame('jm-commands', $element->attr('id'));
        static::assertSame('jm-section-commands-title', $element->attr('aria-labelledby'));
        static::assertSame('Commands', $element->filter('h2#jm-section-commands-title')->text());
        static::assertStringContainsString('No transport to count', $element->filter('.jm-notice')->text());
        static::assertCount(0, $element->filter('.jm-panel h2'));
        static::assertSame('div', $element->filter('.jm-panel')->nodeName());
        static::assertNull($element->filter('.jm-panel')->attr('aria-labelledby'));
        static::assertSame('jm-section-commands-title', $element->filter('.jm-table-wrap')->attr('aria-labelledby'));
        static::assertStringNotContainsString('Stubs', $html);
        static::assertLessThan((int) strpos($html, 'jm-notice'), (int) strpos($html, 'jm-part__title'));
        static::assertLessThan((int) strpos($html, 'jm-panel'), (int) strpos($html, 'jm-notice'));

        $alone = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]));

        static::assertSame('Stubs', $alone->filter('.jm-panel h2#jm-stubs-title')->text());
        static::assertSame('jm-stubs-title', $alone->filter('.jm-panel')->attr('aria-labelledby'));
    }

    public function testTheTextsOfASectionAreEscaped(): void
    {
        $table = $this->table([new Row('k1', ['name' => new Cell(self::HOSTILE)])]);

        foreach ([
            $this->composed(Block::section(new Section('commands', self::HOSTILE, [Block::table($table)], 'count', 'desc', ['count' => 'desc']))),
            $this->composed(Block::section(new Section('tasks', self::HOSTILE, []))),
        ] as $html) {
            static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
            static::assertStringNotContainsString('<b>', $html);
            static::assertStringNotContainsString('<script>', $html);
        }
    }

    public function testGlobalsOfTheHostNamedLikeTheVariablesOfABlockChangeNothing(): void
    {
        $table = $this->table([new Row('k1', ['name' => new Cell('a'), 'count' => new Cell('3')])]);
        $screen = new Page(new StubScreen(), [Block::table($table)], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
        $section = new Section('commands', 'Commands', [Block::table($table)], 'count', 'desc', ['count' => 'desc', 'name' => 'asc']);
        $composed = new Page(new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('commands')]), [Block::section($section)], Period::OneHour, '', '', []);

        foreach (['screen' => [$screen, 'stub'], 'composed' => [$composed, 'background']] as $kind => [$page, $path]) {
            $context = ['page' => $page, 'path' => $path];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('aria-sort=', $expected, $kind);
            foreach (['a string', new \ArrayObject(['id' => 'x', 'sort' => 'name', 'items' => []]), new \stdClass()] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, ['section' => $global]), $kind);
            }
        }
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

    public function testTheTextsOfTheNewBlocksAreEscaped(): void
    {
        $h = self::HOSTILE;
        $table = new Table('routes', $h, [new Column('name', $h, false), new Column('total', $h), new Column('split', $h, false), new Column('problems', $h, false)], [
            new Row('k1', ['name' => new Cell($h), 'total' => Cell::bar($h, 0.5), 'split' => Cell::split(['php' => 1.0, 'sql' => 2.0, 'http' => 3.0], $h), 'problems' => Cell::tags([new Tag($h, 'warn')])]),
        ]);
        $page = new Page(new StubScreen('stub'), [Block::table($table)], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'screens' => ['stub']]);

        static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        $crawler = new Crawler($html);
        static::assertCount(1, $crawler->filter('h1'));
    }

    public function testAHostGlobalDoesNotStandInForABlockVariable(): void
    {
        $table = new Table('routes', 'Routes', [new Column('name', 'Name', false, 'name'), new Column('split', 'Time split', false), new Column('total', 'Total', sort: 'total')], [
            new Row('k1', ['name' => new Cell('a'), 'split' => Cell::split(['php' => 3.0, 'sql' => 1.0, 'http' => 0.0], '3 · 1'), 'total' => Cell::bar('4 ms', 0.4)]),
        ]);
        $blocks = [Block::table($table)];
        $screen = new Page(new StubScreen(), $blocks, Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
        $section = new Section('commands', 'Commands', $blocks, 'total', 'desc', ['total' => 'desc', 'name' => 'asc']);
        $composed = new Page(new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('commands')]), [Block::section($section)], Period::OneHour, '', '', []);

        foreach (['screen' => [$screen, 'stub'], 'composed' => [$composed, 'background']] as $kind => [$page, $path]) {
            $context = ['page' => $page, 'path' => $path, 'screens' => ['stub', 'stack']];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('jm-split', $expected, $kind);
            foreach (['a string', ['stub', 'stack', 'queries'], new \ArrayObject(['id' => 'x', 'sort' => 'name', 'items' => [], 'lines' => []]), new \stdClass(), true] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['screens', 'legend', 'section', 'list', 'table', 'cell', 'page_title'], $global)), $kind);
            }
        }
    }

    public function testANestedRowIsMarked(): void
    {
        $table = new Table('exceptions', 'Exceptions', [new Column('name', 'Name', false), new Column('count', 'Count')], [
            new Row('k1', ['name' => new Cell('RuntimeException'), 'count' => new Cell('3')]),
            new Row('k1-a', ['name' => new Cell('GET app_home'), 'count' => new Cell('2')], ['data-jm-place' => 'a'], nested: true),
            new Row('k1-b', ['name' => new Cell('app:import'), 'count' => new Cell('1')], nested: true),
            new Row('k2', ['name' => new Cell('LogicException'), 'count' => new Cell('1')]),
            new Row('other', ['name' => new Cell('Other places'), 'count' => new Cell('4')], muted: true, nested: true),
            new Row('rest', ['name' => new Cell('Other exceptions'), 'count' => new Cell('5')], muted: true),
        ], 1, 'exception');

        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);
        $rows = (new Crawler($html))->filter('tbody tr');

        static::assertSame([null, 'jm-row--nested', 'jm-row--nested', null, 'jm-row--muted jm-row--nested', 'jm-row--muted'], $rows->each(static fn(Crawler $row): ?string => $row->attr('class')));
        static::assertStringContainsString('<tr class="jm-row--nested" data-jm-place="a">', $html);
        static::assertSame(3, substr_count($html, '<tr>'), 'The row of the header and the two rows that are neither nested nor muted.');
        static::assertSame(1, substr_count($html, '<tr class="jm-row--muted">'));
    }

    public function testAHostGlobalDoesNotStandInForTheVariablesOfAComposedPage(): void
    {
        $table = new Table('exceptions', 'Exceptions', [new Column('name', 'Name', false, 'name'), new Column('count', 'Count', sort: 'count')], [
            new Row('k1', ['name' => new Cell('RuntimeException'), 'count' => new Cell('3')]),
            new Row('k1-a', ['name' => new Cell('GET app_home'), 'count' => new Cell('3')], nested: true),
        ]);
        $section = new Section('messages', 'Messages', [Block::notice(new Notice('info', 'No transport to count')), Block::table($table)], 'count', 'desc', ['count' => 'desc', 'name' => 'asc']);
        $page = new Page(new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('messages')]), [Block::section($section)], Period::OneHour, '', '', []);
        $context = ['page' => $page, 'path' => 'background', 'screens' => ['background']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('class="jm-row--nested"', $expected);
        foreach (['a string', new \ArrayObject(['id' => 'x', 'anchor' => 'x', 'nested' => true, 'muted' => true]), new \stdClass(), true, false, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['nested', 'row', 'block', 'section', 'page_title'], $global)));
        }
    }

    public function testAScreenOpensOnItsNameAsItsOnlyFirstLevelTitle(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview'], Block::table(self::slimTable())));

        static::assertSame(['Overview'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame(['h1.jm-heading__title'], $crawler->filter('.jm-screen > .jm-heading')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['jm-heading', 'jm-card jm-panel'], $crawler->filter('.jm-screen > :not(template)')->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertCount(0, $crawler->filter('h2, .jm-screen > .jm-visually-hidden, .jm-heading .jm-visually-hidden'));
    }

    public function testTheSentenceUnderTheNameOnlyTellsWhatAScreenThatShowsNothingIsAbout(): void
    {
        foreach ([
            'a cause' => [Block::unavailable(Block::TABLE, BlockState::NoConnection)],
            'an empty state' => [Block::unavailable(Block::TABLE, BlockState::Empty, 'Nothing yet', 'Why.')],
            'a notice' => [Block::notice(new Notice('info', 'Note')), Block::table(self::slimTable())],
            'no block' => [],
        ] as $case => $blocks) {
            static::assertSame('Stub heading, last hour.', (new Crawler($this->mapScreen(['overview'], ...$blocks)))->filter('.jm-heading > h1 + p.jm-heading__text')->text(), $case);
        }

        foreach ([
            'a table' => [Block::table(self::slimTable())],
        ] as $case => $blocks) {
            $html = $this->mapScreen(['overview'], ...$blocks);
            static::assertStringNotContainsString('Stub heading', $html, $case);
            static::assertCount(1, (new Crawler($html))->filter('.jm-heading > h1'), $case);
        }
    }

    public function testUnderTheHeaderOfTheHostTheNameIsAHiddenSecondLevelTitleBeforeTheSentenceItKeeps(): void
    {
        $render = fn(Block ...$blocks): Crawler => new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('overview'), array_values($blocks), Period::OneHour, '', '', []), 'path' => 'overview', 'screens' => ['overview'], 'host_header' => true]));

        $table = $render(Block::table(self::slimTable()));
        static::assertCount(0, $table->filter('h1, .jm-heading'));
        static::assertSame(['h2.jm-visually-hidden Overview'], $table->filter('.jm-screen > h2')->each(static fn(Crawler $h2): string => $h2->nodeName() . '.' . $h2->attr('class') . ' ' . $h2->text()));
        static::assertSame('h2', $table->filter('.jm-screen > :not(template)')->first()->nodeName());

        $cause = $render(Block::unavailable(Block::TABLE, BlockState::NoConnection));
        static::assertCount(0, $cause->filter('h1'));
        static::assertSame(['h2.jm-visually-hidden Overview', 'p.jm-heading__text Stub heading, last hour.'], $cause->filter('.jm-screen > .jm-heading')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));

        $head = $render(Block::componentHead(new ComponentHead('php', 'PHP', 'ok', '8.5.13')));
        static::assertCount(0, $head->filter('h1, .jm-heading'));
        static::assertSame(['h2.jm-chead__name jm-visually-hidden PHP'], $head->filter('h2')->each(static fn(Crawler $h2): string => $h2->nodeName() . '.' . $h2->attr('class') . ' ' . $h2->text()));
    }

    public function testAScreenThatOpensOnItsCardsTakesTheWidthOfThePageAndOnlyReadsItsName(): void
    {
        $digests = Block::digests([new Digest('requests', 'Requests', 'ok', [[new DigestFigure('Requests', '12')]])]);
        $render = fn(bool $hostHeader, Block ...$blocks): Crawler => new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('overview'), array_values($blocks), Period::OneHour, '', '', []), 'path' => 'overview', 'screens' => ['overview'], 'host_header' => $hostHeader]));

        $standalone = $render(false, $digests);
        static::assertSame('jm-screen jm-screen--wide', $standalone->filter('.jm-screen')->attr('class'));
        static::assertSame(['h1.jm-visually-hidden Overview'], $standalone->filter('.jm-screen > h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()));
        static::assertCount(0, $standalone->filter('.jm-heading, .jm-heading__text'));
        static::assertSame(['Requests'], $standalone->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));

        $hosted = $render(true, $digests);
        static::assertSame('jm-screen jm-screen--wide', $hosted->filter('.jm-screen')->attr('class'));
        static::assertCount(0, $hosted->filter('h1, .jm-heading'));
        static::assertSame(['Overview', 'Requests'], $hosted->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));

        $cause = $render(false, Block::unavailable(Block::DIGESTS, BlockState::NoConnection));
        static::assertSame('jm-screen', $cause->filter('.jm-screen')->attr('class'));
        static::assertSame(['h1.jm-heading__title Overview', 'p.jm-heading__text Stub heading, last hour.'], $cause->filter('.jm-heading')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
    }

    public function testAPageThatOpensOnTheStackTakesTheWidthOfThePageAndOnlyReadsItsName(): void
    {
        $stack = Block::stack(new StackGlance(new ServerCard('ok', path: 'stack/system')));
        $crawler = new Crawler($this->mapScreen(['overview', 'stack'], $stack, Block::digests([new Digest('requests', 'Requests', 'ok', [[new DigestFigure('Requests', '12')]])])));

        static::assertSame('jm-screen jm-screen--wide', $crawler->filter('.jm-screen')->attr('class'));
        static::assertSame(['h1.jm-visually-hidden Overview'], $crawler->filter('.jm-screen > h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()));
        static::assertSame(['Server', 'Requests'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertSame(['jm-stack', 'jm-digests'], $crawler->filter('.jm-screen > div')->each(static fn(Crawler $div): string => (string) $div->attr('class')));
    }

    public function testTheLastCardOfAnOddNumberIsAloneOnItsRowReadOrAwaited(): void
    {
        $parts = [new CardPart('background-tasks', 'Scheduled tasks', new DigestFace(DigestFace::NEXT))];
        $alone = function (array $ids) use ($parts): array {
            $read = Block::digests([...array_map(static fn(string $id): Digest => new Digest($id, ucfirst($id), 'ok', []), $ids), new Digest('background', 'Background', 'ok', [], parts: $parts)]);
            $awaited = Block::awaitedDigests([...array_map(static fn(string $id): AwaitedDigest => new AwaitedDigest($id, ucfirst($id)), $ids), new AwaitedDigest('background', 'Background', parts: $parts)]);
            [$read, $awaited] = array_map(fn(Block $block): array => (new Crawler($this->mapScreen(['overview'], $block)))->filter('.jm-digest--alone')->each(static fn(Crawler $card): string => (string) $card->attr('aria-labelledby')), [$read, $awaited]);
            static::assertSame($read, $awaited);

            return $read;
        };

        static::assertSame([], $alone(['requests', 'queries']));
        static::assertSame(['jm-digest-exceptions'], $alone(['requests', 'queries', 'exceptions']), 'the cards of the sections are not counted: they have their own row');
    }

    public function testTheCardOfTheServerNamesWhoAnsweredAndDrawsItsThreeGauges(): void
    {
        $server = new ServerCard('warn', [
            new Gauge('CPU', '7 %', 7.0, 'ok', 'Healthy', '4 cores', 'The load over 1 minute, against the CPU cores'),
            new Gauge('Memory', '91.4 %', 91.4, 'warn', 'Warning', '14 GB / 16 GB'),
            new Gauge('Disk', Tile::NO_VALUE, null, 'info'),
        ], path: 'stack/system', readAt: 1_780_000_000);
        $html = $this->mapScreen(['overview', 'stack'], Block::stack(new StackGlance($server, node: 'web-1')));
        $card = (new Crawler($html))->filter('.jm-stack > section.jm-srv');

        static::assertSame(['system', 'warn', '1780000000', 'jm-stack-server'], [$card->attr('data-jm-component'), $card->attr('data-jm-verdict'), $card->attr('data-jm-read-at'), $card->attr('aria-labelledby')]);
        static::assertCount(0, $card->filter('.jm-digest__head .jm-card__dot, .jm-digest__head > .jm-visually-hidden'), 'its gauges tell their tone');
        static::assertSame('Server', $card->filter('h2#jm-stack-server')->text());
        static::assertSame('web-1', $card->filter('.jm-srv__mention')->attr('data-jm-node'));
        static::assertSame('Web server that answered web-1', $card->filter('.jm-srv__mention')->text());

        $open = $card->filter('a.jm-digest__open#jm-component-system');

        static::assertSame(['/host/page/stack/system?menu=3&period=1h', '/host/fragment/stack/system?menu=3&period=1h', 'Server details'], [$open->attr('href'), $open->attr('data-jm-modal'), $open->attr('aria-label')]);
        static::assertSame(
            [['CPU', '7 %', 'CPU · 4 cores'], ['Memory', '91.4 %', 'Memory · 14 GB / 16 GB'], ['Disk', '', 'Disk']],
            $card->filter('.jm-srv__gauge')->each(static fn(Crawler $gauge): array => [$gauge->attr('data-jm-figure'), $gauge->attr('data-jm-value'), implode(' ', $gauge->filter('.jm-srv__part')->each(static fn(Crawler $part): string => $part->text()))]),
        );
        static::assertSame(
            [['Memory', 'Warning', 'jm-srv__raised jm-srv__raised--warn', 'jm-card__dot jm-card__dot--warn']],
            $card->filter('.jm-srv__label .jm-srv__raised')->each(static fn(Crawler $mark): array => [$mark->previousAll()->text(), $mark->text(), $mark->attr('class'), $mark->filter('.jm-card__dot')->attr('class')]),
            'read from afar, a raised gauge shows its word beside its name',
        );
        static::assertSame(
            [['jm-srv__arc jm-ring--ok', '7 100'], ['jm-srv__arc jm-ring--warn', '91.4 100'], ['jm-srv__arc jm-ring--info', null]],
            $card->filter('.jm-srv__value svg.jm-srv__arc[aria-hidden="true"]')->each(static fn(Crawler $arc): array => [$arc->attr('class'), $arc->filter('.jm-ring__fill')->count() === 0 ? null : $arc->filter('.jm-ring__fill')->attr('stroke-dasharray')]),
            'read from afar, each gauge has its arc, empty without a value',
        );
        static::assertSame('The load over 1 minute, against the CPU cores', $card->filter('.jm-srv__gauge')->attr('title'));
        static::assertSame(['7 %', '91.4 % Warning', Tile::NO_VALUE], $card->filter('.jm-digest__value')->each(static fn(Crawler $value): string => $value->text()), 'a raised gauge says its word to a screen reader');
        static::assertStringContainsString('jm-digest__value--warn', (string) $card->filter('.jm-digest__value')->eq(1)->attr('class'));
        static::assertStringContainsString('jm-digest__value--zero', (string) $card->filter('.jm-digest__value')->eq(2)->attr('class'));
        static::assertSame([['jm-ring jm-ring--ok', '7 100'], ['jm-ring jm-ring--warn', '91.4 100']], $card->filter('.jm-srv__value svg.jm-ring')->each(static fn(Crawler $ring): array => [$ring->attr('class'), $ring->filter('.jm-ring__fill')->attr('stroke-dasharray')]), 'a gauge without value draws no ring');
        static::assertSame([['true'], ['true']], $card->filter('svg.jm-ring')->each(static fn(Crawler $ring): array => [$ring->attr('aria-hidden')]));
        static::assertCount(0, $card->filter('.jm-curve'), 'without a curve, the ring stands alone');
        static::assertCount(0, (new Crawler($html))->filter('.jm-pills'), 'without another component, the server stands alone');
    }

    public function testAGaugeOfTheServerWithACurveDrawsItInPlaceOfItsShare(): void
    {
        $curve = new Series([null, 10.0, 20.0], 1_765_000_000, 60);
        $server = new ServerCard('ok', [
            new Gauge('CPU', '20 %', 20.0, 'ok', curve: $curve),
            new Gauge('Memory', '40 %', 40.0, 'ok'),
        ], path: 'stack/system');
        $card = (new Crawler($this->mapScreen(['overview', 'stack'], Block::stack(new StackGlance($server)))))->filter('.jm-srv');

        static::assertSame(['CPU over the period, peak 20' . "\u{a0}" . '%'], $card->filter('svg.jm-sparkline')->each(static fn(Crawler $svg): string => (string) $svg->attr('aria-label')));
        static::assertSame([[1, 1], [0, 1]], $card->filter('.jm-srv__gauge')->each(static fn(Crawler $gauge): array => [$gauge->filter('svg.jm-sparkline')->count(), $gauge->filter('svg.jm-ring')->count()]));
        static::assertSame([['1765000000', '60']], $card->filter('.jm-curve')->each(static fn(Crawler $curve): array => [(string) $curve->attr('data-jm-curve-last'), (string) $curve->attr('data-jm-curve-step')]), 'the curve tells the time of its buckets');

        $detail = new DetailCard('cpu', 'CPU', [new DetailZone([new Gauge('CPU', '20 %', 20.0, 'ok', 'Healthy', titled: true, curve: new Series([null, 10.0, 20.0], 1_765_000_000, 1440)), new FigureList([new Figure('Cores', '4')])])]);
        $card = (new Crawler($this->screen(Block::detailRow(new DetailRow([$detail])))))->filter('#jm-detail-cpu');
        $gauge = $card->filter('figure.jm-dgauge');

        static::assertSame('jm-dgauge jm-dgauge--ok jm-dgauge--titled', $gauge->attr('class'));
        static::assertSame([1, 0, 0, '20 %'], [$gauge->filter('.jm-dgauge__arc')->count(), $gauge->filter('svg.jm-sparkline')->count(), $gauge->filter('.jm-tag')->count(), $gauge->filter('.jm-dgauge__value')->text()], 'the gauge keeps its arc, and leaves its word and its curve to its card');
        static::assertSame(['jm-tag jm-tag--ok jm-dcard__word', 'Healthy'], [$card->filter('.jm-dcard__head .jm-dcard__badges > .jm-tag')->attr('class'), $card->filter('.jm-dcard__head .jm-dcard__badges > .jm-tag')->text()], 'its word stands in the head of the card');
        static::assertSame(['CPU over the period, peak 20' . "\u{a0}" . '%', '1440'], [$card->filter('.jm-dcard__body > .jm-dcard__curve svg.jm-sparkline')->attr('aria-label'), $card->filter('.jm-dcard__body > .jm-dcard__curve > .jm-curve')->attr('data-jm-curve-step')], 'its curve stands at the foot of the card');
        static::assertSame(['jm-dzone', 'jm-dcard__curve'], $card->filter('.jm-dcard__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), 'after its figures');

        $bare = (new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('cpu', 'CPU', [new DetailZone([new Gauge('CPU', '20 %', 20.0, 'info', titled: true)])])])))))->filter('#jm-detail-cpu');
        static::assertSame([1, 0, 0], [$bare->filter('.jm-dgauge__arc')->count(), $bare->filter('.jm-dcard__badges')->count(), $bare->filter('.jm-dcard__curve')->count()], 'without a word nor a curve, the card has neither');

        $untitled = (new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('pool', 'Engine', [new DetailZone([new Gauge('Buffer pool usage', '20 %', 20.0, 'ok', 'Healthy', curve: new Series([10.0], 1_765_000_000, 60))])])])))))->filter('#jm-detail-pool');
        static::assertSame([1, 0, 0, 'Healthy'], [$untitled->filter('.jm-dgauge__arc')->count(), $untitled->filter('.jm-dcard__badges')->count(), $untitled->filter('.jm-dcard__curve')->count(), $untitled->filter('figure.jm-dgauge > .jm-dgauge__word')->text()], 'a gauge its card does not name keeps its word under it');
    }

    public function testAServerNeverReadOrInErrorSaysSoInPlaceOfItsGaugesAndIsOnlyALinkWhileItsScreenIsAvailable(): void
    {
        $reading = (new Crawler($this->mapScreen(['overview'], Block::stack(new StackGlance(new ServerCard('unknown', reading: true, path: 'stack/system'), reading: true)))))->filter('.jm-stack');

        static::assertNotNull($reading->attr('data-jm-reading'));
        static::assertSame('Reading…', $reading->filter('.jm-srv__reading')->text());
        static::assertCount(0, $reading->filter('.jm-srv__gauges, a'));

        $failed = (new Crawler($this->mapScreen(['overview', 'stack'], Block::stack(new StackGlance(new ServerCard('bad', reason: '<b>/proc</b> is not readable', path: 'stack/system'))))))->filter('.jm-stack');

        static::assertNull($failed->attr('data-jm-reading'));
        static::assertSame('<b>/proc</b> is not readable', $failed->filter('.jm-srv__reason')->text());
        static::assertCount(0, $failed->filter('.jm-srv__gauges, .jm-srv__reading, .jm-srv__reason b'));
        static::assertCount(1, $failed->filter('a#jm-component-system'));
    }

    public function testEachComponentIsAPillThatTellsItsToneItsVersionAndWhyAndOpensItsDetail(): void
    {
        $stack = new StackGlance(
            new ServerCard('ok'),
            [
                new ComponentPill('php', 'PHP', 'ok', '8.4.3', '2 info checks', path: 'stack/php', info: true),
                new ComponentPill('mysql', 'MySQL', 'bad', hint: 'MySQL does not <b>answer</b>', path: 'stack/mysql', query: ['connection' => 'a/b é']),
                new ComponentPill('redis', 'Redis', 'unknown', reading: true, path: 'stack/redis'),
            ],
            more: '2 more connections',
            absent: [new AbsentComponent('postgresql', 'PostgreSQL', 'No PostgreSQL Doctrine connection found.'), new AbsentComponent('web-server', 'Web server', 'None was found.')],
        );
        $html = $this->mapScreen(['overview', 'stack'], Block::stack($stack));
        $card = (new Crawler($html))->filter('.jm-stack > section.jm-pills');

        static::assertCount(0, $card->filter('.jm-pills__head .jm-card__dot, .jm-pills__head > .jm-visually-hidden'), 'its pills tell their tone');
        static::assertSame(['Stack', 'Click a component for its details'], [$card->filter('h2#jm-stack-components')->text(), $card->filter('.jm-pills__head .jm-card__mention')->text()]);
        static::assertSame('1 healthy', $card->filter('.jm-pills__head .jm-pills__healthy')->text());
        static::assertCount(0, $card->filter('.jm-pills__beyond'));
        static::assertSame(['jm-pills__item jm-pills__item--ok', 'jm-pills__item jm-pills__item--bad', 'jm-pills__item jm-pills__item--unknown'], $card->filter('.jm-pills__list > li')->slice(0, 3)->each(static fn(Crawler $item): ?string => $item->attr('class')));
        static::assertSame(['2 info checks', 'MySQL does not <b>answer</b>'], $card->filter('.jm-pill > .jm-pill__why.jm-visually-hidden')->each(static fn(Crawler $why): string => $why->text()));
        static::assertSame(['Reading…'], $card->filter('.jm-pill__version--reading')->each(static fn(Crawler $version): string => $version->text()));
        static::assertSame(
            [
                ['a', 'jm-component-php', 'jm-pill jm-pill--ok', '/host/page/stack/php?menu=3&period=1h', '/host/fragment/stack/php?menu=3&period=1h', 'php', 'ok', '2 info checks'],
                ['a', 'jm-component-mysql', 'jm-pill jm-pill--bad', '/host/page/stack/mysql?menu=3&period=1h&connection=a%2Fb%20%C3%A9', '/host/fragment/stack/mysql?menu=3&period=1h&connection=a%2Fb%20%C3%A9', 'mysql', 'bad', 'MySQL does not <b>answer</b>'],
                ['a', 'jm-component-redis', 'jm-pill jm-pill--unknown', '/host/page/stack/redis?menu=3&period=1h', '/host/fragment/stack/redis?menu=3&period=1h', 'redis', 'unknown', null],
            ],
            $card->filter('.jm-pills__list > li.jm-pills__item > .jm-pill[data-jm-component]')->each(static fn(Crawler $pill): array => [$pill->nodeName(), $pill->attr('id'), $pill->attr('class'), $pill->attr('href'), $pill->attr('data-jm-modal'), $pill->attr('data-jm-component'), $pill->attr('data-jm-verdict'), $pill->attr('title')]),
        );
        static::assertSame(
            ['Healthy PHP 8.4.3 2 info checks', 'Critical MySQL MySQL does not <b>answer</b>', 'Unknown Redis Reading…'],
            $card->filter('.jm-pill[data-jm-component]')->each(static fn(Crawler $pill): string => $pill->text()),
            'the word of its tone first, what its worst check says last, both for a screen reader',
        );
        static::assertCount(0, $card->filter('.jm-pill b'));
        static::assertCount(5, $card->filter('.jm-pill > .jm-pill__dot'));
        static::assertSame(['php'], $card->filter('.jm-pill > .jm-pill__info[aria-hidden="true"]')->each(static fn(Crawler $dot): ?string => $dot->ancestors()->first()->attr('data-jm-component')));
        static::assertSame(
            [
                ['button', 'jm-absent-postgresql', 'jm-pill jm-pill--off', 'postgresql', null, null, 'Not detected PostgreSQL', 'jm-card__dot jm-card__dot--off jm-pill__dot'],
                ['button', 'jm-absent-web-server', 'jm-pill jm-pill--off', 'web-server', null, null, 'Not detected Web server', 'jm-card__dot jm-card__dot--off jm-pill__dot'],
            ],
            $card->filter('.jm-pills__list > li.jm-pills__item:nth-child(n+4) > .jm-pill')->each(static fn(Crawler $pill): array => [$pill->nodeName(), $pill->attr('id'), $pill->attr('class'), $pill->attr('data-jm-absent'), $pill->attr('href'), $pill->attr('title'), $pill->text(), $pill->filter('.jm-pill__dot')->attr('class')]),
            'a component not detected follows the pills, greyed out and without a link',
        );
        static::assertSame(
            [
                ['jm-absent-postgresql-reason', 'jm-absent-postgresql-tip', 'manual', 'tooltip', 'Not detected', 'No PostgreSQL Doctrine connection found.'],
                ['jm-absent-web-server-reason', 'jm-absent-web-server-tip', 'manual', 'tooltip', 'Not detected', 'None was found.'],
            ],
            $card->filter('.jm-pill--off')->each(static fn(Crawler $pill): array => [
                $pill->attr('aria-describedby'),
                $pill->nextAll()->attr('id'),
                $pill->nextAll()->attr('popover'),
                $pill->nextAll()->attr('role'),
                $pill->nextAll()->filter('.jm-tip__title')->text(),
                $pill->nextAll()->filter('#' . $pill->attr('aria-describedby'))->text(),
            ]),
            'its tooltip says why, the description of its button for a screen reader',
        );
        static::assertSame('2 more connections', $card->filter('.jm-card__more')->text());

        $without = (new Crawler($this->mapScreen(['overview'], Block::stack($stack))))->filter('section.jm-pills');
        $unlinked = $without->filter('.jm-pill[data-jm-component]');

        static::assertCount(0, $without->filter('.jm-card__mention'), 'no pill opens anything');
        static::assertSame(['span', 'span', 'span'], $unlinked->each(static fn(Crawler $pill): string => $pill->nodeName()), 'without the screens of the stack, a pill is no link');
        static::assertSame([null, null, null], $unlinked->each(static fn(Crawler $pill): ?string => $pill->attr('href')));
    }

    public function testAStackWithoutComponentSaysSoUnlessItsNoticeSaysWhy(): void
    {
        $card = fn(StackGlance $stack): Crawler => (new Crawler($this->mapScreen(['overview', 'stack'], Block::stack($stack))))->filter('.jm-stack > section.jm-pills');

        $none = $card(new StackGlance());

        static::assertSame('No component of the stack is read.', $none->filter('.jm-card__more')->text());
        static::assertCount(0, $none->filter('.jm-pills__head .jm-card__dot, .jm-pills__head .jm-card__mention, .jm-pills__list'));
        static::assertCount(1, $none->filter('.jm-pills__head > .jm-card__icon > svg.jm-icon'));

        $failed = $card(new StackGlance(notice: new Notice('bad', 'The stack could not be read', 'Refused.')));

        static::assertSame('The stack could not be read', $failed->filter('.jm-notice__title strong')->text());
        static::assertCount(0, $failed->filter('.jm-card__more'));

        $absent = $card(new StackGlance(absent: [new AbsentComponent('php', 'PHP', 'turned off')]));

        static::assertSame('No component of the stack is read.', $absent->filter('.jm-card__more')->text());
        static::assertSame(['Not detected PHP'], $absent->filter('.jm-pills__list .jm-pill--off')->each(static fn(Crawler $pill): string => $pill->text()));
    }

    public function testTheStackCountsWhatIsHealthyAndWhatHasNoRoomOnceReadFromAfar(): void
    {
        $pills = static fn(string ...$tones): array => array_map(
            static fn(string $tone, int $rank): ComponentPill => new ComponentPill('c' . $rank, 'C' . $rank, $tone),
            $tones,
            array_keys($tones),
        );
        $head = fn(string ...$tones): Crawler => (new Crawler($this->mapScreen(['overview'], Block::stack(new StackGlance(pills: $pills(...$tones))))))->filter('.jm-pills__head');

        static::assertSame(['2 more…', '1 healthy'], $head('bad', 'warn', 'ok', 'unknown', 'warn', 'bad')->filter('.jm-pills__beyond, .jm-pills__healthy')->each(static fn(Crawler $count): string => $count->text()));
        static::assertSame(['1 healthy'], $head('bad', 'warn', 'ok', 'unknown')->filter('.jm-pills__beyond, .jm-pills__healthy')->each(static fn(Crawler $count): string => $count->text()), 'three components that are not healthy have their room');
        static::assertCount(0, $head('bad', 'warn')->filter('.jm-pills__beyond, .jm-pills__healthy'), 'what goes well is only counted');

        $noticed = new Crawler($this->mapScreen(['overview'], Block::stack(new StackGlance(pills: $pills('bad', 'warn', 'unknown'), notice: new Notice('bad', 'The cache is out of order')))));
        static::assertSame('1 more…', $noticed->filter('.jm-pills__beyond')->text(), 'a notice takes the room of one component');
    }

    public function testACardSaysWhatItsHeadAddsOnceReadFromAfar(): void
    {
        $card = fn(Digest $digest): Crawler => (new Crawler($this->mapScreen(['requests'], Block::digests([$digest]))))->filter('section.jm-digest');

        static::assertSame('avg 12 ms · p95 <1 s', $card(new Digest('requests', 'Requests', 'ok', [], far: 'avg 12 ms · p95 <1 s'))->filter('.jm-digest__head > .jm-card__title + .jm-digest__says > .jm-digest__far')->text());
        static::assertCount(0, $card(new Digest('requests', 'Requests', 'ok', []))->filter('.jm-digest__far'));
    }

    public function testACardSaysItsTopBesideItsTitleOrWhatItHasNot(): void
    {
        $users = static fn(?string $noun = null): Digest => new Digest('users', 'Users', 'ok', [], table: self::cardTable([new Row('h', ['name' => new Cell('alice'), 'runs' => new Cell('3'), 'problems' => Cell::tags([])])], $noun));
        $card = fn(Digest $digest): Crawler => (new Crawler($this->mapScreen(['users'], Block::digests([$digest]))))->filter('section.jm-digest');

        static::assertSame(['Users', 'Top 5 by problems'], [$card($users())->filter('h2.jm-card__title')->text(), $card($users())->filter('.jm-digest__head > .jm-card__title + .jm-digest__says > .jm-digest__top')->text()]);
        static::assertSame('Top 5 hosts by problems', $card($users('hosts'))->filter('.jm-digest__top')->text());
        static::assertCount(0, $card($users())->filter('.jm-digest__figures, .jm-digest__none, .jm-digest__lines'));

        $none = $card(new Digest('users', 'Users', 'ok', []));
        static::assertSame('Nothing recorded', $none->filter('p.jm-digest__none')->text());
        static::assertCount(0, $none->filter('.jm-digest__top, .jm-digest__sorts, .jm-digest__figures, .jm-digest__lines, table'));

        $zero = $card(new Digest('users', 'Users', 'ok', [[new DigestFigure('Calls', '0')]]));
        static::assertSame(['Calls 0', 'Nothing recorded'], [$zero->filter('.jm-digest__figures')->text(), $zero->filter('.jm-digest__figures + p.jm-digest__none')->text()]);
    }

    public function testTheTopOfACardSaysItsSortAndOpensTheListOfItsSorts(): void
    {
        $rows = [new Row('h', ['name' => new Cell('alice'), 'runs' => new Cell('3'), 'problems' => Cell::tags([])])];
        $head = fn(CardSort $sort): Crawler => (new Crawler($this->mapScreen(['users'], Block::digests([new Digest('users', 'Users', 'ok', [], table: self::cardTable($rows, null, $sort))]))))->filter('.jm-digest__head');
        $choices = static fn(Crawler $head): array => $head->filter('#jm-digest-users-sorts[popover][data-jm-sorts] > button')->each(static fn(Crawler $choice): array => [$choice->text(), $choice->attr('id'), $choice->attr('aria-current'), $choice->attr('data-jm-card'), $choice->attr('data-jm-card-sort')]);

        $default = $head(new CardSort('problems'));
        $toggler = $default->filter('.jm-digest__top > button');
        static::assertSame(['button', 'jm-digest-users-by', 'jm-digest-users-sorts', 'problems, change the sort', 'problems'], [$toggler->attr('type'), $toggler->attr('id'), $toggler->attr('popovertarget'), $toggler->attr('aria-label'), $toggler->text()]);
        static::assertSame([['Runs', 'jm-digest-users-by-runs', null, 'users', 'runs.desc'], ['Problems', 'jm-digest-users-by-problems', 'true', 'users', 'problems.desc']], $choices($default));

        $ascending = $head(new CardSort('runs', 'asc', true));
        static::assertSame('Bottom 5 by runs', $ascending->filter('.jm-digest__top')->text());
        static::assertSame([['Runs', 'jm-digest-users-by-runs', 'true', 'users', 'runs.asc'], ['Problems', 'jm-digest-users-by-problems', null, 'users', 'problems.desc']], $choices($ascending));
    }

    public function testTheCardsTheApplicationCannotHaveAreNamedWithTheirReason(): void
    {
        $note = (new Crawler($this->mapScreen(['requests'], Block::absentDigests([new AbsentDigest('HTTP calls', 'HTTP client not enabled', true), new AbsentDigest('<b>Users</b>', 'SecurityBundle not enabled', true)]))))->filter('p.jm-absent');

        static::assertSame('Not detected: HTTP calls (HTTP client not enabled), <b>Users</b> (SecurityBundle not enabled)', $note->text());
        static::assertCount(0, $note->children());
    }

    public function testTheTableOfACardSortsFromItsHeadersAndItsButtonCarriesTheSortThatWasChosen(): void
    {
        $rows = [
            new Row('1', ['name' => Cell::route('GET app_boom', true), 'runs' => new Cell('50'), 'problems' => Cell::tags([new Tag('50 × 5xx', 'bad', 'exceptions'), new Tag('2 slow', 'warn')])]),
            new Row('2', ['name' => Cell::entryPoint('message', 'App\\Message\\Ping'), 'runs' => new Cell('0', 'zero'), 'problems' => Cell::tags([new Tag('1 retried', 'warn')])]),
            new Row('3', ['name' => new Cell('SELECT 1', kind: 'sql'), 'runs' => new Cell('12'), 'problems' => Cell::tags([])]),
            new Row('4', ['name' => new Cell('Other routes'), 'runs' => new Cell('9'), 'problems' => Cell::tags([])], muted: true),
        ];
        $card = fn(CardSort $sort): Crawler => (new Crawler($this->mapScreen(['requests'], Block::digests([new Digest('requests', 'Requests', 'bad', [], table: self::cardTable($rows, null, $sort))]))))->filter('section.jm-digest');

        $default = $card(new CardSort('problems'));
        $table = $default->filter('.jm-digest__scroll#jm-digest-requests-scroll > table.jm-digest__table');
        static::assertSame('jm-digest-requests', $table->attr('aria-labelledby'));
        static::assertSame([['Name', null, null], ['Runs↕', null, 'Their runs.'], ['Problems↓', 'descending', null]], $table->filter('thead th[scope="col"]')->each(static fn(Crawler $th): array => [$th->text(), $th->attr('aria-sort'), $th->attr('title')]));
        static::assertSame(
            [['button', 'jm-digest-requests-sort-runs', 'requests', 'runs.desc'], ['button', 'jm-digest-requests-sort-problems', 'requests', 'problems.asc']],
            $table->filter('thead button')->each(static fn(Crawler $button): array => [$button->attr('type'), $button->attr('id'), $button->attr('data-jm-card'), $button->attr('data-jm-card-sort')]),
        );
        static::assertSame(['↕', '↓'], $table->filter('thead button > .jm-digest__arrow[aria-hidden="true"]')->each(static fn(Crawler $arrow): string => $arrow->text()));
        static::assertSame('/host/page/requests?menu=3&period=1h', $default->filter('a.jm-digest__open')->attr('href'));

        $chosen = $card(new CardSort('runs', 'asc', true));
        static::assertSame(['Runs↑', 'ascending', 'is-sorted'], [$chosen->filter('[aria-sort]')->text(), $chosen->filter('[aria-sort]')->attr('aria-sort'), $chosen->filter('[aria-sort]')->attr('class')]);
        static::assertSame('/host/page/requests?menu=3&period=1h&sort=runs&dir=asc', $chosen->filter('a.jm-digest__open')->attr('href'));

        $names = $table->filter('tbody th[scope="row"]');
        static::assertSame(['app_boom', 'App\\Message\\Ping', 'SELECT 1', 'Other routes'], $names->each(static fn(Crawler $name): string => (string) $name->attr('title')));
        static::assertSame(['app_boom', 'App\\Message\\Ping', 'SELECT 1'], $names->filter('code.jm-digest__code')->each(static fn(Crawler $code): string => $code->text()));
        static::assertSame(['App\\Message\\', 'Ping'], $names->eq(1)->filter('code > span')->each(static fn(Crawler $part): string => $part->text()), 'the namespace is cut before the name');
        static::assertSame(['jm-method jm-method--get', 'jm-method jm-method--other'], $names->filter('.jm-method')->each(static fn(Crawler $method): string => (string) $method->attr('class')));
        static::assertSame([null, null, null, 'jm-row--muted'], $table->filter('tbody tr')->each(static fn(Crawler $row): ?string => $row->attr('class')));

        $problems = $table->filter('tbody tr > :last-child');
        static::assertSame(['50 × 5xx 2 slow', '1 retried', '', ''], $problems->each(static fn(Crawler $cell): string => $cell->text()));
        static::assertSame(['50 × 5xx, 2 slow', null, null, null], $problems->each(static fn(Crawler $cell): ?string => $cell->attr('title')));
        static::assertSame(['50 × 5xx', '1 retried'], $problems->filter('.jm-tag')->each(static fn(Crawler $tag): string => $tag->text()), 'the worst one alone is in view');
        static::assertSame('2 slow', $problems->eq(0)->filter('.jm-visually-hidden')->text());
        static::assertCount(0, $table->filter('a'), 'a tag of a card is not a link');
    }

    public function testACardOfAScreenTellsItsToneItsFiguresAndItsTableAndOpensItsScreen(): void
    {
        $requests = new Digest('requests', 'Requests', 'bad', [[
            new DigestFigure('Requests', '3,814', 'Requests answered', new Series([1, 4, 2], 0, 60)),
            new DigestFigure('p95', '23 ms'),
            new DigestFigure('Server errors', '50', tone: 'bad'),
        ]]);
        $background = new Digest('background', 'Background', 'ok', [
            [new DigestFigure('Messages sent', '276'), new DigestFigure('Failed', '0')],
            [new DigestFigure('Command runs', Tile::NO_VALUE, 'Not recorded')],
        ], empty: true);
        $cache = new Digest('cache', 'Cache', 'warn', [], table: DigestTable::of([new Column('pool', 'Pool', false), new Column('reads', 'Reads', sort: 'reads'), new Column('rate', 'Hit rate', sort: 'rate')], [
            new Row('1', ['pool' => new Cell('cache.cold', kind: 'code'), 'reads' => new Cell('40'), 'rate' => Cell::bar('5 %', .05, 'warn', 'Low hit rate')]),
            new Row('2', ['pool' => new Cell('cache.app', kind: 'code'), 'reads' => new Cell('758'), 'rate' => Cell::bar('80 %', .8)]),
            new Row('3', ['pool' => new Cell('cache.idle', kind: 'code'), 'reads' => new Cell('0'), 'rate' => new Cell('—', 'zero')]),
        ], [], new CardSort('reads')));

        $crawler = new Crawler($this->mapScreen(['requests', 'cache'], Block::digests([$requests, $background, $cache])));
        $cards = $crawler->filter('.jm-digests > section.jm-card.jm-digest');

        static::assertSame(['jm-card jm-digest jm-digest--requests jm-digest--curve', 'jm-card jm-digest jm-digest--background', 'jm-card jm-digest jm-digest--cache jm-digest--alone'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('class')));
        static::assertSame(['Requests', 'Background', 'Cache Top 5 by reads Reads Hit rate'], $cards->each(static fn(Crawler $card): string => $card->filter('.jm-digest__head')->text()));
        static::assertSame(['bad', 'ok', 'warn'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('data-jm-verdict')));
        static::assertSame(
            [
                ['jm-card__icon', 'jm-card__title', 'jm-digest__says', 'jm-digest__open'],
                ['jm-card__icon', 'jm-card__title', 'jm-digest__says'],
                ['jm-card__icon', 'jm-card__title', 'jm-digest__says', 'jm-digest__open'],
            ],
            $cards->each(static fn(Crawler $card): array => $card->filter('.jm-digest__head')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class'))),
            'the icon of its screen before its title, no dot after it: its rows and the top bar tell the checks',
        );
        static::assertSame([[], [], ['jm-digest__top', 'jm-digest__sorts']], $cards->each(static fn(Crawler $card): array => $card->filter('.jm-digest__says')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class'))));
        static::assertSame(3, $crawler->filter('.jm-digest__head > .jm-card__icon > svg.jm-icon')->count());
        foreach (['requests', 'background', 'cache'] as $index => $id) {
            static::assertSame('jm-digest-' . $id, $cards->eq($index)->attr('aria-labelledby'));
            static::assertSame('jm-digest-' . $id, $cards->eq($index)->filter('h2.jm-card__title')->attr('id'));
        }

        $open = $cards->eq(0)->filter('a.jm-digest__open');
        static::assertSame(['jm-digest-requests-open', '/host/page/requests?menu=3&period=1h', 'Requests details', ''], [$open->attr('id'), $open->attr('href'), $open->attr('aria-label'), $open->text()]);
        static::assertSame('true', $open->filter('svg')->attr('aria-hidden'));
        static::assertCount(0, $cards->eq(1)->filter('a'), 'a card whose screen is not available opens nothing');
        static::assertSame('/host/page/cache?menu=3&period=1h', $cards->eq(2)->filter('a')->attr('href'));

        $figures = $cards->eq(0)->filter('.jm-digest__figure');
        static::assertSame(['Requests 3,814', 'p95 23 ms', 'Server errors 50'], $figures->each(static fn(Crawler $figure): string => $figure->text()));
        static::assertSame(['Requests answered', null, null], $figures->each(static fn(Crawler $figure): ?string => $figure->attr('title')));
        static::assertSame(['Requests=3,814', 'p95=23 ms', 'Server errors=50'], $figures->each(static fn(Crawler $figure): string => $figure->attr('data-jm-figure') . '=' . $figure->attr('data-jm-value')));
        static::assertSame(['jm-digest__value', 'jm-digest__value', 'jm-digest__value jm-digest__value--bad'], $figures->each(static fn(Crawler $figure): string => (string) $figure->filter('p')->attr('class')));
        static::assertCount(1, $cards->eq(0)->filter('.jm-digest__group'));
        static::assertCount(1, $cards->eq(0)->filter('.jm-digest__group > .jm-curve > svg.jm-sparkline'));

        static::assertSame([2, 1], $cards->eq(1)->filter('.jm-digest__group')->each(static fn(Crawler $group): int => $group->filter('.jm-digest__figure')->count()));
        static::assertSame(['jm-digest__value', 'jm-digest__value jm-digest__value--zero', 'jm-digest__value jm-digest__value--zero'], $cards->eq(1)->filter('.jm-digest__value')->each(static fn(Crawler $value): string => (string) $value->attr('class')));
        static::assertSame('Not recorded', $cards->eq(1)->filter('.jm-digest__figure')->eq(2)->attr('title'));

        static::assertCount(0, $cards->eq(2)->filter('.jm-digest__figures, .jm-digest__none'), 'its table stands alone');

        $table = $cards->eq(2)->filter('table.jm-digest__table');
        static::assertSame([['Pool', 'col'], ['Reads↓', 'col'], ['Hit rate↕', 'col']], $table->filter('thead th')->each(static fn(Crawler $th): array => [$th->text(), (string) $th->attr('scope')]));
        static::assertSame(['cache.cold 40 Low hit rate 5 %', 'cache.app 758 80 %', 'cache.idle 0 —'], $table->filter('tbody tr')->each(static fn(Crawler $row): string => $row->text()));
        static::assertSame([['cache.cold', 'row', 'cache.cold'], ['cache.app', 'row', 'cache.app'], ['cache.idle', 'row', 'cache.idle']], $table->filter('tbody th')->each(static fn(Crawler $th): array => [$th->filter('code.jm-digest__code')->text(), (string) $th->attr('scope'), (string) $th->attr('title')]));
        $low = $table->filter('tbody tr')->eq(0)->filter('td')->eq(1);
        static::assertSame(['jm-digest__cell--warn', 'Low hit rate', 'Low hit rate', 1], [$low->attr('class'), $low->attr('title'), $low->filter('.jm-visually-hidden')->text(), $low->filter('.jm-card__dot--warn')->count()], 'a low rate is told by its word, not by its colour alone');
        static::assertSame([null, 'jm-digest__cell--zero'], [$table->filter('tbody tr')->eq(1)->filter('td')->eq(1)->attr('class'), $table->filter('tbody tr')->eq(2)->filter('td')->eq(1)->attr('class')]);
        static::assertCount(0, $table->filter('svg.jm-bar, .jm-bar'), 'a rate has no bar in a card');
        static::assertCount(0, $cards->eq(0)->filter('table'));
    }

    public function testAScreenMadeOfSectionsHasOneCardPerSection(): void
    {
        $at = 1_800_010_800;
        $next = [new Column('name', 'Scheduled tasks', false), new Column('next', 'Next run', sort: 'next', ascending: true), new Column('problems', 'Problems', false, 'problems')];
        $task = new Row('1', ['name' => new Cell('app:nightly', kind: 'code'), 'next' => Cell::when($at, $at - 10800), 'problems' => Cell::tags([])]);
        $runs = [new Column('name', 'Commands', false), new Column('last', 'Last run', sort: 'last'), new Column('runs', 'Runs', sort: 'runs'), new Column('problems', 'Problems', false, 'problems')];
        $command = new Row('2', ['name' => new Cell('app:import', kind: 'code'), 'last' => new Cell('1 h ago'), 'runs' => new Cell('3'), 'problems' => Cell::tags([])]);
        $parts = [
            new CardPart('background-tasks', 'Scheduled tasks', new DigestFace(DigestFace::NEXT, [FaceItem::of($task, 'name', 'next')]), DigestTable::of($next, [$task], [], new CardSort('next', 'asc'), followed: false), '1 task'),
            new CardPart('background-messages', 'Messages', new DigestFace(DigestFace::LINES)),
            new CardPart('background-commands', 'Commands', new DigestFace(DigestFace::LINES, [FaceItem::of($command, 'name', 'last')]), DigestTable::of($runs, [$command], [], new CardSort('problems'), 'last', followed: false)),
        ];
        $digests = (new Crawler($this->mapScreen(['background'], Block::digests([new Digest('requests', 'Requests', 'ok', []), new Digest('background', 'Background', 'bad', [], parts: $parts)]))))->filter('.jm-digests');
        $row = $digests->filter('.jm-digest--background');

        static::assertSame(['div', 'jm-digest jm-digest--background jm-digest--row', 'group', 'Background', 'bad', '3'], [$row->nodeName(), $row->attr('class'), $row->attr('role'), $row->attr('aria-label'), $row->attr('data-jm-verdict'), $row->attr('data-jm-parts')]);
        static::assertCount(0, $row->filter('.jm-digest__parts--two, table, .jm-digest__figures'), 'the row has no head, no figure and no table of its own');
        $cards = $row->filter('.jm-digest__parts > section.jm-card.jm-digest__part');
        static::assertSame(
            [['jm-digest-background-tasks', 'next', 'Scheduled tasks'], ['jm-digest-background-messages', 'lines', 'Messages'], ['jm-digest-background-commands', 'lines', 'Commands']],
            $cards->each(static fn(Crawler $card): array => [$card->attr('aria-labelledby'), $card->attr('data-jm-face'), $card->filter('.jm-digest__head > h2.jm-card__title')->text()]),
        );
        static::assertSame(['jm-digest-background-tasks', 'jm-digest-background-messages', 'jm-digest-background-commands'], $cards->filter('h2')->each(static fn(Crawler $title): string => (string) $title->attr('id')));
        static::assertSame([1, 1, 1], $cards->each(static fn(Crawler $card): int => $card->filter('.jm-digest__head > .jm-card__icon > svg.jm-icon')->count()));
        static::assertSame(['1 task', '', 'Top by last run Last run Runs Problems'], $cards->each(static fn(Crawler $card): string => $card->filter('.jm-digest__head > .jm-digest__says')->text()), 'the tasks follow their next run alone; a card says its top without counting its lines');
        static::assertSame(
            [['jm-digest-background-commands-by-last', 'background-commands', 'last.asc', 'true'], ['jm-digest-background-commands-by-runs', 'background-commands', 'runs.desc', null], ['jm-digest-background-commands-by-problems', 'background-commands', 'problems.desc', null]],
            $cards->eq(2)->filter('[data-jm-sorts] > button')->each(static fn(Crawler $choice): array => [$choice->attr('id'), $choice->attr('data-jm-card'), $choice->attr('data-jm-card-sort'), $choice->attr('aria-current')]),
            'without a header to turn the order around, the sort shown does',
        );
        static::assertSame(
            [
                ['jm-digest-background-open', '/host/page/background?menu=3&period=1h#jm-tasks', 'Scheduled tasks details'],
                ['jm-digest-background-messages-open', '/host/page/background?menu=3&period=1h#jm-messages', 'Messages details'],
                ['jm-digest-background-commands-open', '/host/page/background?menu=3&period=1h#jm-commands', 'Commands details'],
            ],
            $cards->filter('a.jm-digest__open')->each(static fn(Crawler $open): array => [$open->attr('id'), $open->attr('href'), $open->attr('aria-label')]),
            'each opens the screen on its section, and the first one is the button the modal gives the focus back to',
        );
        static::assertSame(['Nothing recorded'], $cards->filter('p.jm-digest__none')->each(static fn(Crawler $none): string => $none->text()));
        static::assertCount(2, $cards->filter('.jm-face'));
        $time = $cards->eq(0)->filter('time[data-jm-at]');
        static::assertSame([(string) $at, '', ''], [$time->attr('data-jm-at'), $time->attr('hidden'), $time->text()], 'the hour is written in the time zone of the browser');

        $two = (new Crawler($this->mapScreen(['requests'], Block::digests([new Digest('background', 'Background', 'ok', [], parts: \array_slice($parts, 0, 2))]))))->filter('.jm-digest--row');
        static::assertCount(1, $two->filter('.jm-digest__parts--two'));
        static::assertCount(0, $two->filter('a'), 'a card whose screen is not available opens nothing');

        $awaited = (new Crawler($this->mapScreen(['background'], Block::awaitedDigests([new AwaitedDigest('requests', 'Requests'), new AwaitedDigest('background', 'Background', parts: $parts)]))))->filter('.jm-digest--row');
        static::assertSame(['div', 'group', 'Background', '3'], [$awaited->nodeName(), $awaited->attr('role'), $awaited->attr('aria-label'), $awaited->attr('data-jm-parts')]);
        static::assertSame(['Scheduled tasks Reading…', 'Messages Reading…', 'Commands Reading…'], $awaited->filter('section.jm-card.jm-digest__part')->each(static fn(Crawler $part): string => $part->text()));
        static::assertSame(['jm-digest-background-open', 'jm-digest-background-messages-open', 'jm-digest-background-commands-open'], $awaited->filter('a.jm-digest__open')->each(static fn(Crawler $open): string => (string) $open->attr('id')), 'the frames carry the buttons of the cards');
        static::assertCount(0, $awaited->filter('.jm-face, .jm-digest__top'));
    }

    public function testACardShowsItsFaceInPlaceOfItsTable(): void
    {
        $tag = static fn(?Tag $tag): Cell => Cell::tags($tag === null ? [] : [$tag]);
        $users = new Digest('users', 'Users', 'bad', [], far: '12 users', face: new DigestFace(DigestFace::AVATARS, [
            FaceItem::of(new Row('1', ['user' => Cell::user('ada@example.com'), 'requests' => new Cell('291'), 'problems' => $tag(new Tag('3 × 5xx', 'bad'))]), 'user', 'requests', 'requests'),
            FaceItem::of(new Row('2', ['user' => Cell::user('bob'), 'requests' => new Cell('20'), 'problems' => $tag(null)]), 'user', 'requests'),
            new FaceItem(new Cell('Other users'), new Cell('81'), count: '+7', muted: true),
        ]));
        $cache = new Digest('cache', 'Cache', 'warn', [], face: new DigestFace(DigestFace::GAUGES, [
            FaceItem::of(new Row('1', ['pool' => new Cell('cache.app', kind: 'code'), 'rate' => new Cell('80 %', data: ['share' => 80.0])]), 'pool', 'rate', detail: '758 reads'),
            FaceItem::of(new Row('2', ['pool' => new Cell('cache.cold', kind: 'code'), 'rate' => new Cell('5 %', 'warn', data: ['share' => 5.0, 'title' => 'Low hit rate'])]), 'pool', 'rate', detail: '40 reads'),
            FaceItem::of(new Row('3', ['pool' => new Cell('cache.idle', kind: 'code'), 'rate' => new Cell(Tile::NO_VALUE, 'zero')]), 'pool', 'rate', detail: '0 reads'),
        ]));
        $http = new Digest('http', 'HTTP calls', 'bad', [], face: new DigestFace(DigestFace::TILES, [
            FaceItem::of(new Row('1', ['host' => new Cell('down.example'), 'calls' => new Cell('5'), 'problems' => $tag(new Tag('1 no answer', 'bad'))]), 'host', 'calls', 'calls', 'avg 10 ms'),
            FaceItem::of(new Row('2', ['host' => new Cell('once.example'), 'calls' => new Cell('1'), 'problems' => $tag(null)]), 'host', 'calls', 'call', 'avg 40 ms'),
        ]));
        $digests = (new Crawler($this->mapScreen(['users'], Block::digests([$users, $cache, $http]))))->filter('.jm-digests');
        $face = static fn(string $id): Crawler => $digests->filter('.jm-digest--' . $id . ' > .jm-face');
        $items = static fn(string $id): array => $face($id)->filter('.jm-face__item')->each(static fn(Crawler $item): string => $item->text());

        static::assertSame(['avatars', 'gauges', 'tiles'], $digests->filter('.jm-digest')->each(static fn(Crawler $card): string => (string) $card->attr('data-jm-face')));
        static::assertSame(['jm-face jm-face--avatars', 'jm-face jm-face--gauges', 'jm-face jm-face--tiles'], [$face('users')->attr('class'), $face('cache')->attr('class'), $face('http')->attr('class')]);

        static::assertSame(['A ada@example.com 291 requests 3 × 5xx', 'B bob 20', '+7 Other users 81'], $items('users'), 'a figure says what it counts');
        static::assertSame(
            [['ada@example.com', 'bob', 'Other users'], ['cache.app', 'cache.cold', 'cache.idle'], ['down.example', 'once.example']],
            array_map(static fn(string $id): array => $face($id)->filter('.jm-face__name[title], .jm-face__pool[title]')->each(static fn(Crawler $name): string => (string) $name->attr('title')), ['users', 'cache', 'http']),
            'a name a face cuts is whole on hover',
        );
        static::assertSame(['jm-face__item jm-face__item--bad', 'jm-face__item', 'jm-face__item'], $face('users')->filter('.jm-face__item')->each(static fn(Crawler $item): string => (string) $item->attr('class')));
        static::assertSame([1, 0, 0], $face('users')->filter('.jm-face__item')->each(static fn(Crawler $item): int => $item->filter('.jm-face__avatar > .jm-face__badge .jm-card__dot--bad')->count()), 'a problem is told by the shape of its dot and by its hidden words, not by a ring alone');
        static::assertCount(1, $face('users')->filter('.jm-avatar[data-jm-gravatar]'));
        static::assertSame(['+7', 'true', 'jm-face__name jm-face__name--muted'], [$face('users')->filter('.jm-avatar--rest')->text(), $face('users')->filter('.jm-avatar--rest')->attr('aria-hidden'), $face('users')->filter('.jm-face__name')->eq(2)->attr('class')]);

        static::assertSame(['80 % cache.app 758 reads', '5 % Low hit rate cache.cold 40 reads', '— cache.idle 0 reads'], $items('cache'));
        static::assertSame(['cache.app', 'cache.cold', 'cache.idle'], $face('cache')->filter('.jm-face__name > .jm-face__pool')->each(static fn(Crawler $pool): string => $pool->text()), 'a name is cut apart from its dot');
        static::assertSame(['jm-face__ring jm-ring--ok', 'jm-face__ring jm-ring--warn', 'jm-face__ring jm-ring--ok'], $face('cache')->filter('svg.jm-face__ring')->each(static fn(Crawler $ring): string => (string) $ring->attr('class')));
        static::assertSame([1, 1, 0], $face('cache')->filter('.jm-face__item')->each(static fn(Crawler $item): int => $item->filter('.jm-ring__fill')->count()), 'a pool without a read has an empty ring');
        static::assertSame(['80 100', '5 100'], $face('cache')->filter('.jm-ring__fill')->each(static fn(Crawler $fill): string => (string) $fill->attr('stroke-dasharray')));
        static::assertSame('jm-face__value jm-face__value--zero', $face('cache')->filter('.jm-face__value')->eq(2)->attr('class'));

        static::assertSame(['down.example 5 calls 1 no answer avg 10 ms', 'once.example 1 call avg 40 ms'], $items('http'));
        static::assertSame('jm-tag jm-tag--bad', $face('http')->filter('.jm-face__more > .jm-tag')->attr('class'));

        static::assertCount(0, (new Crawler($this->mapScreen(['users'], Block::digests([new Digest('users', 'Users', 'ok', [], face: new DigestFace(DigestFace::AVATARS))]))))->filter('.jm-face'), 'a card without a row keeps its empty state');
    }

    public function testOnlyACardWhoseFaceIsOptionalRendersItsTableToo(): void
    {
        $rows = [new Row('h', ['name' => new Cell('alice'), 'runs' => new Cell('3'), 'problems' => Cell::tags([])])];
        $card = fn(bool $optional): Crawler => (new Crawler($this->mapScreen(['users'], Block::digests([
            new Digest('users', 'Users', 'ok', [], table: self::cardTable($rows, 'people'), far: '1 user', face: new DigestFace(DigestFace::AVATARS, [FaceItem::of($rows[0], 'name', 'runs')], optional: $optional)),
        ]))))->filter('section.jm-digest');

        $drawn = $card(false);
        static::assertSame([0, 1], [$drawn->filter('table')->count(), $drawn->filter('.jm-face')->count()]);
        static::assertSame(['Top people by problems', '1 user'], [$drawn->filter('.jm-digest__top')->text(), $drawn->filter('.jm-digest__says > .jm-digest__far')->text()], 'a face alone does not count its rows');
        static::assertSame(['runs.desc', 'problems.asc'], $drawn->filter('[data-jm-sorts] > button')->each(static fn(Crawler $choice): string => (string) $choice->attr('data-jm-card-sort')), 'without a header, the sort shown turns the order around');

        $chosen = $card(true);
        static::assertSame([1, 1], [$chosen->filter('.jm-digest__scroll > table')->count(), $chosen->filter('.jm-face')->count()], 'the browser shows one of them');
        static::assertSame(['Top 5 people by problems', ' 5'], [$chosen->filter('.jm-digest__top')->text(), $chosen->filter('.jm-digest__limit')->text(null, false)]);
    }

    public function testTheCardsOfTheSectionsCarryTheirFace(): void
    {
        $at = 1_800_010_800;
        $now = $at - 10800;
        $task = static fn(string $name, Cell $next, ?Tag $failed = null, ?string $schedule = null): FaceItem => FaceItem::of(new Row($name, ['name' => new Cell($name, kind: 'code'), 'next' => $next, 'problems' => Cell::tags($failed === null ? [] : [$failed])]), 'name', 'next', detail: $schedule);
        $line = static fn(string $name, Cell $value, ?Tag $tag = null): FaceItem => FaceItem::of(new Row($name, ['name' => new Cell($name, kind: 'code'), 'value' => $value, 'problems' => Cell::tags($tag === null ? [] : [$tag])]), 'name', 'value');
        $listed = self::cardTable([new Row('1', ['name' => new Cell('listed'), 'runs' => new Cell('1'), 'problems' => Cell::tags([])])]);
        $parts = [
            new CardPart('background-messages', 'Messages', new DigestFace(DigestFace::LINES, [
                $line('App\\Message\\SendInvoice', new Cell('40'), new Tag('3 failed', 'bad')),
                $line('App\\Message\\Fine', new Cell('0', 'zero')),
            ], '134', 'handled'), $listed),
            new CardPart('background-tasks', 'Scheduled tasks', new DigestFace(DigestFace::NEXT, [
                $task('App\\Task\\Nightly', Cell::late($now - 7200, $now, null, 'bad'), new Tag('5 failed', 'bad'), 'every 1 hour'),
                $task('app:soon', Cell::when($at, $now), new Tag('1 failed', 'bad'), '0 3 * * *'),
                $task('app:never', new Cell(Tile::NO_VALUE, 'zero')),
            ]), $listed, '3 tasks'),
            new CardPart('background-commands', 'Commands', new DigestFace(DigestFace::LINES, [
                $line('app:import', new Cell('1 h ago · failed', 'bad')),
                new FaceItem(new Cell('app:often', kind: 'code'), new Cell('8'), 'runs'),
            ]), $listed),
        ];
        $card = (new Crawler($this->mapScreen(['background'], Block::digests([new Digest('background', 'Background', 'bad', [], parts: $parts)]))))->filter('.jm-digest--row');
        $part = static fn(int $rank): Crawler => $card->filter('.jm-digest__part')->eq($rank);

        static::assertSame('3', $card->attr('data-jm-parts'));
        static::assertSame(['lines', 'next', 'lines'], $card->filter('.jm-digest__part')->each(static fn(Crawler $part): string => (string) $part->attr('data-jm-face')));
        static::assertSame(['3 tasks'], $card->filter('.jm-digest__head > .jm-card__title + .jm-digest__says > .jm-digest__far')->each(static fn(Crawler $far): string => $far->text()));

        static::assertSame('134 handled', $part(0)->filter('.jm-face--lines > .jm-face__figure')->text());
        static::assertSame(['SendInvoice 3 failed 40', 'Fine 0'], $part(0)->filter('.jm-face__item')->each(static fn(Crawler $item): string => $item->text()), 'a class is read without its namespace');
        static::assertSame(['jm-face__value', 'jm-face__value jm-face__value--zero'], $part(0)->filter('.jm-face__item .jm-face__value')->each(static fn(Crawler $value): string => (string) $value->attr('class')));

        $labels = static fn(Crawler $card): array => $card->filter('.jm-face--next p.jm-visually-hidden')->each(static fn(Crawler $label): string => $label->text());
        static::assertSame(['Next', 'Then'], $labels($part(1)));
        static::assertSame('Next Nightly every 1 hour 5 failed 2 h late', $part(1)->filter('.jm-face__lead')->text());
        static::assertSame('jm-face__lead jm-face__lead--bad', $part(1)->filter('.jm-face__lead')->attr('class'));
        static::assertSame('jm-face__value jm-face__value--bad', $part(1)->filter('.jm-face__when > .jm-face__value')->attr('class'));
        static::assertSame(['every 1 hour', '0 3 * * *'], $part(1)->filter('[title]:not(code)')->each(static fn(Crawler $schedule): string => (string) $schedule->attr('title')), 'a schedule is whole on hover');
        static::assertSame(['app:soon 0 3 * * * 1 failed in 3 h', 'app:never —'], $part(1)->filter('.jm-face__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame([(string) ($now - 7200), (string) $at], $part(1)->filter('time.jm-face__at[hidden]')->each(static fn(Crawler $time): string => (string) $time->attr('data-jm-at')), 'the hour is written in the time zone of the browser');
        static::assertCount(0, $part(0)->filter('.jm-face__lead, .jm-face__rail'));

        static::assertSame(['app:import 1 h ago · failed', 'app:often 8 runs'], $part(2)->filter('.jm-face__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('runs', $part(2)->filter('.jm-face__value > .jm-face__unit')->text());
        static::assertSame(['App\\Message\\SendInvoice', 'App\\Message\\Fine'], $part(0)->filter('.jm-face__name')->each(static fn(Crawler $name): string => (string) $name->attr('title')), 'whole on hover');
        static::assertSame('jm-face__value jm-face__value--bad', $part(2)->filter('.jm-face__item .jm-face__value')->attr('class'));

        $alone = (new Crawler($this->mapScreen(['background'], Block::digests([new Digest('background', 'Background', 'ok', [], parts: [new CardPart('background-tasks', 'Scheduled tasks', new DigestFace(DigestFace::NEXT, [$task('App\\Task\\Report::send', Cell::when($at, $now))]), $listed)])]))))->filter('.jm-digest--row');
        static::assertSame(['Next'], $labels($alone), 'a single task is followed by none');
        static::assertSame(['Report::send', 'jm-face__lead'], [$alone->filter('.jm-face__lead code')->text(), $alone->filter('.jm-face__lead')->attr('class')]);
        static::assertCount(0, $alone->filter('.jm-face__more'), 'a task without a schedule nor a failure only has its name');

        $undated = (new Crawler($this->mapScreen(['background'], Block::digests([new Digest('background', 'Background', 'ok', [], parts: [new CardPart('background-tasks', 'Scheduled tasks', new DigestFace(DigestFace::NEXT, [$task('app:old', new Cell(Tile::NO_VALUE, 'zero')), $task('app:older', new Cell(Tile::NO_VALUE, 'zero'))]), $listed)])]))))->filter('.jm-digest--row');
        static::assertSame([0, []], [$undated->filter('.jm-face__lead')->count(), $labels($undated)], 'without a next run, no task is the next one');
        static::assertSame(['app:old —', 'app:older —'], $undated->filter('.jm-face__item')->each(static fn(Crawler $item): string => $item->text()));

        $awaited = (new Crawler($this->mapScreen(['background'], Block::awaitedDigests([new AwaitedDigest('background', 'Background', parts: array_map(static fn(CardPart $part): CardPart => new CardPart($part->id, $part->title, new DigestFace($part->face->kind)), $parts))]))))->filter('.jm-digest--row');
        static::assertSame(['3', ['lines', 'next', 'lines']], [$awaited->attr('data-jm-parts'), $awaited->filter('.jm-digest__part')->each(static fn(Crawler $part): string => (string) $part->attr('data-jm-face'))]);
        static::assertCount(0, $awaited->filter('.jm-face'));
    }

    public function testTheCardsSayHowManyColumnsTheirLastRowHas(): void
    {
        $curve = static fn(string $id): array => [new Digest($id, ucfirst($id), 'ok', [[DigestFigure::curved(ucfirst($id), 0, null)]]), new AwaitedDigest($id, ucfirst($id), true)];
        $faced = static fn(string $id, string $kind): array => [new Digest($id, ucfirst($id), 'ok', [], face: new DigestFace($kind)), new AwaitedDigest($id, ucfirst($id), face: new DigestFace($kind))];
        $row = static function (int $count): array {
            $parts = array_map(static fn(int $rank): CardPart => new CardPart('background-' . $rank, 'Part ' . $rank, new DigestFace(DigestFace::LINES)), range(1, $count));

            return [new Digest('background', 'Background', 'ok', [], parts: $parts), new AwaitedDigest('background', 'Background', parts: $parts)];
        };
        $users = $faced('users', DigestFace::AVATARS);
        $cache = $faced('cache', DigestFace::GAUGES);
        $http = $faced('http', DigestFace::TILES);
        $cases = [
            'every card' => [['4', ''], [$curve('requests'), $users, $cache, $http, $row(3)]],
            'two parts are two columns too' => [['4', ''], [$curve('requests'), $users, $cache, $http, $row(2)]],
            'one part' => [['3', ''], [$curve('requests'), $users, $cache, $http, $row(1)]],
            'a short card alone takes its column' => [['4', null], [$curve('requests'), $users, $cache, $row(3)]],
            'without users' => [['3', ''], [$curve('requests'), $cache, $http, $row(3)]],
            'background alone' => [['2', null], [$curve('requests'), $row(3)]],
            'the curves alone' => [['0', null], [$curve('requests'), $curve('queries')]],
        ];

        foreach ($cases as $case => [$expected, $cards]) {
            foreach ([Block::digests(array_column($cards, 0)), Block::awaitedDigests(array_column($cards, 1))] as $block) {
                $digests = (new Crawler($this->mapScreen(['overview'], $block)))->filter('.jm-digests');

                static::assertSame($expected, [$digests->attr('data-jm-far'), $digests->attr('data-jm-short')], $case);
            }
        }
    }

    public function testAFaceIsEscaped(): void
    {
        $h = self::HOSTILE;
        $tags = Cell::tags([new Tag($h, 'bad')]);
        $item = static fn(Cell $name, Cell $value): FaceItem => FaceItem::of(new Row('1', ['name' => $name, 'value' => $value, 'tags' => $tags]), 'name', 'value', $h, $h);
        $faces = array_map(
            static fn(string $kind): DigestFace => new DigestFace($kind, [$item(new Cell($h . '\\' . $h, kind: 'code'), new Cell($h, 'warn', data: ['title' => $h])), $item(new Cell($h), new Cell($h)), new FaceItem(Cell::user($h), new Cell($h), count: $h)], $h, $h),
            [DigestFace::AVATARS, DigestFace::GAUGES, DigestFace::TILES, DigestFace::NEXT, DigestFace::LINES],
        );
        $html = $this->mapScreen(['overview'], Block::digests([new Digest('background', 'Background', 'ok', [], parts: array_map(static fn(DigestFace $face): CardPart => new CardPart('background-tasks', $h, $face, self::cardTable([new Row('1', ['name' => new Cell($h), 'runs' => new Cell($h), 'problems' => Cell::tags([])])], $h), $h), $faces))]));

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        static::assertCount(5, (new Crawler($html))->filter('.jm-digest__part > .jm-face'));
    }

    public function testANarrowCardKeepsTheColumnItIsSortedByAmongTwoThatTakeTheSamePlace(): void
    {
        $spare = function (string $sort): array {
            $table = DigestTable::of([new Column('name', 'Name', false), new Column('avg', 'Avg', sort: 'avg'), new Column('p95', 'p95', sort: 'p95', yieldsTo: 'avg'), new Column('problems', 'Problems', false, 'problems')], [
                new Row('1', ['name' => new Cell('app_a'), 'avg' => new Cell('1 ms'), 'p95' => new Cell('2 ms', 'warn'), 'problems' => Cell::tags([])]),
            ], [], new CardSort($sort, chosen: true));
            $card = (new Crawler($this->mapScreen(['requests'], Block::digests([new Digest('requests', 'Requests', 'ok', [], table: $table)]))))->filter('.jm-digest');

            return $card->filter('[data-jm-spare]')->each(static fn(Crawler $cell): string => $cell->nodeName() . ' ' . $cell->attr('data-jm-column'));
        };

        static::assertSame(['th p95', 'td p95'], $spare('problems'));
        static::assertSame(['th p95', 'td p95'], $spare('avg'));
        static::assertSame(['th avg', 'td avg'], $spare('p95'));
    }

    /** @param list<Row> $rows */
    private static function cardTable(array $rows, ?string $noun = null, CardSort $sort = new CardSort('problems')): ?DigestTable
    {
        return DigestTable::of([new Column('name', 'Name', false), new Column('runs', 'Runs', sort: 'runs', definition: 'Their runs.'), new Column('problems', 'Problems', false, 'problems')], $rows, [], $sort, noun: $noun);
    }

    public function testACardDrawsTheCurveOfItsFigureEvenAtZeroAndNamesNoTimeUnderIt(): void
    {
        $card = static fn(string $title, string $value, ?Series $series, ?string $tone = null): Digest => new Digest(strtolower($title), $title, 'ok', [[new DigestFigure($title, $value, series: $series, tone: $tone)]]);
        $digests = (new Crawler($this->mapScreen(['requests'], Block::digests([
            $card('Requests', '3,814', new Series([1, 4, 2], 0, 60)),
            $card('Queries', '0', new Series([0, 0, 0], 0, 60)),
            new Digest('exceptions', 'Exceptions', 'ok', [[DigestFigure::curved('Exceptions', 0, null)]]),
            $card('Errors', '48', new Series([0, 4, 0], 0, 60), 'bad'),
            $card('Users', '3', null, 'bad'),
        ]))))->filter('.jm-digests[data-jm-curves="4"]');
        $shown = $digests->filter('.jm-digest--curve');

        static::assertSame(['Requests 3,814', 'Queries 0', 'Exceptions 0', 'Errors 48'], $shown->each(static fn(Crawler $card): string => $card->filter('.jm-digest__figures')->text()), 'the time is told on hover');
        static::assertSame(['jm-curve', 'jm-curve', 'jm-curve', 'jm-curve jm-curve--bad'], $shown->each(static fn(Crawler $card): string => (string) $card->filter('.jm-digest__group > .jm-digest__figure + .jm-curve')->attr('class')));
        static::assertSame('[]', $shown->eq(2)->filter('.jm-curve')->attr('data-jm-curve-points'), 'without a series, the ground of the curve keeps its room');
        static::assertSame(
            ['jm-digest__value', 'jm-digest__value jm-digest__value--zero', 'jm-digest__value jm-digest__value--zero', 'jm-digest__value', 'jm-digest__value jm-digest__value--bad'],
            $digests->filter('.jm-digest__value')->each(static fn(Crawler $value): string => (string) $value->attr('class')),
            'the tone of a figure is the one of its curve while it has one',
        );
        static::assertCount(0, $digests->filter('.jm-digest--users .jm-curve'));
    }

    public function testTheFrameOfACardAwaitsItsFiguresAndItsCurve(): void
    {
        $digests = (new Crawler($this->mapScreen(['requests'], Block::awaitedDigests([
            new AwaitedDigest('requests', 'Requests', true, [['Requests']]),
            new AwaitedDigest('http', 'HTTP calls', figures: [['Calls', 'Time in calls']]),
            new AwaitedDigest('users', 'Users'),
        ]))))->filter('.jm-digests[data-jm-awaited][data-jm-curves="1"]');
        $frames = $digests->filter('.jm-digest--awaited');

        static::assertSame(['Requests Reading… Requests', 'HTTP calls Reading… Calls Time in calls', 'Users Reading…'], $frames->each(static fn(Crawler $frame): string => $frame->text()));
        static::assertSame([1, 1, 0], $frames->each(static fn(Crawler $frame): int => $frame->filter('.jm-digest__figures[aria-hidden="true"]')->count()), 'a card without a figure awaits none');
        static::assertSame([1, 0, 0], $frames->each(static fn(Crawler $frame): int => $frame->filter('.jm-digest__group > .jm-awaited--curve')->count()));
        static::assertCount(1, $digests->filter('.jm-digest--curve'));
        static::assertCount(0, $frames->filter('[data-jm-figure], .jm-curve'));
    }

    public function testACardOfAScreenIsEscapedAndReadsNoHostGlobal(): void
    {
        $h = self::HOSTILE;
        $digest = new Digest('requests', $h, 'ok', [[new DigestFigure($h, $h, $h, new Series([1, 2], 0, 60))]], table: DigestTable::of([new Column('a', $h, false), new Column('b', $h, sort: 'b', definition: $h), new Column('c', $h, sort: 'c'), new Column('d', $h, sort: 'd')], [
            new Row('1', ['a' => new Cell($h, kind: 'route', data: ['method' => $h, 'title' => $h]), 'b' => new Cell($h, 'warn', data: ['title' => $h]), 'c' => new Cell($h, 'bad'), 'd' => Cell::tags([new Tag($h, 'bad'), new Tag($h, 'warn')])]),
            new Row('2', ['a' => new Cell($h . '\\' . $h, kind: 'code'), 'b' => new Cell($h), 'c' => new Cell($h), 'd' => Cell::tags([])]),
        ], [], new CardSort('b', chosen: true), noun: $h), far: $h);
        $row = new Row('1', ['name' => new Cell($h), 'runs' => new Cell($h, 'when', data: ['at' => 0]), 'problems' => Cell::tags([])]);
        $sections = new Digest('background', $h, 'ok', [], parts: [
            new CardPart('background-tasks', $h, new DigestFace(DigestFace::LINES, [FaceItem::of($row, 'name', 'runs', $h)]), self::cardTable([$row], $h), $h),
            new CardPart('background-messages', $h, new DigestFace(DigestFace::NEXT)),
        ]);
        $context = ['page' => new Page(new StubBlockScreen('overview'), [Block::digests([$digest, $sections])], Period::OneHour, '', '', []), 'path' => 'overview', 'screens' => ['requests', 'background']];
        $html = $this->render('_screen.html.twig', $context);

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        static::assertSame(50, substr_count($html, '&lt;b&gt;&amp;&quot;x'));
        static::assertSame('jm-method jm-method--other', (new Crawler($html))->filter('.jm-method')->attr('class'));

        foreach (['a string', ['requests'], new \ArrayObject(['id' => 'x', 'tone' => 'bad', 'groups' => []]), new \stdClass(), true, false, null] as $global) {
            static::assertSame($html, $this->render('_screen.html.twig', $context, array_fill_keys(['digest', 'words', 'group', 'figure', 'cell', 'method', 'period', 'digested', 'column', 'row', 'word', 'words', 'tag', 'tags', 'parts', 'active', 'query', 'table', 'sort', 'sorts', 'current', 'part', 'card', 'title', 'spare', 'alone', 'single', 'faced', 'tabled', 'listed', 'counted', 'turns', 'period_query', 'open_icon', 'far', 'short', 'face', 'item', 'lead', 'led', 'late', 'low'], $global)));
        }
    }

    public function testAHostGlobalDoesNotStandInForTheVariablesOfTheNameOfTheScreen(): void
    {
        foreach ([[Block::table(self::slimTable())], [Block::unavailable(Block::TABLE, BlockState::NoConnection)], [Block::digests([new Digest('requests', 'Requests', 'ok', [[new DigestFigure('Requests', '12')]])])]] as $blocks) {
            foreach ([false, true] as $hostHeader) {
                $context = ['page' => new Page(new StubBlockScreen('overview'), $blocks, Period::OneHour, '', '', []), 'path' => 'overview', 'screens' => ['overview'], 'host_header' => $hostHeader];
                $expected = $this->render('_screen.html.twig', $context);
                foreach (['a string', ['overview'], new \ArrayObject(['type' => 'notice', 'state' => 'error']), new \stdClass(), true, false, null] as $global) {
                    static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['opening', 'explained', 'headed', 'digested', 'framed', 'heading', 'host_header', 'screens'], $global)));
                }
            }
        }
    }

    public function testALinkToATableOfThePageKeepsTheChosenConnection(): void
    {
        $blocks = [
            Block::table(self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1')])),
            Block::table(self::repeatedTable()),
        ];
        $page = new Page(new StubScreen(), $blocks, Period::OneHour, 'count', 'desc', (new StubScreen())->sorts(), ['connection' => 'cache']);
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'screens' => ['stub']]));

        static::assertSame('/host/page/stub?menu=3&period=1h&sort=count&dir=desc&connection=cache#jm-nplus1-wrap', $crawler->filter('#jm-stubs-wrap a.jm-tag')->attr('href'));
    }

    public function testALinkToATableOfAPageWithoutSortKeepsOnlyThePeriod(): void
    {
        $blocks = [
            Block::table(self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1')])),
            Block::table(self::repeatedTable()),
        ];
        $page = new Page(new StubScreen(), $blocks, Period::SixHours, '', '', []);
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'screens' => ['stub']]));

        static::assertSame('/host/page/stub?menu=3&period=6h#jm-nplus1-wrap', $crawler->filter('#jm-stubs-wrap a.jm-tag')->attr('href'));
    }

    public function testALinkToATitledTableArrivesOnItsPanelSoThatItsTitleShows(): void
    {
        $titled = self::repeatedTable();
        $page = new Page(new StubScreen(), [Block::table(self::slimTable()), Block::table($titled)], Period::OneHour, 'count', 'desc', (new StubScreen())->sorts());
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'screens' => ['stub']]));

        $panel = $crawler->filter('#jm-nplus1-wrap');
        static::assertSame(['section', 'jm-card jm-panel', 'jm-nplus1-title'], [$panel->nodeName(), $panel->attr('class'), $panel->attr('aria-labelledby')]);
        static::assertSame('Repeated queries', $panel->filter('.jm-card__head > h2')->text());
        static::assertSame(['jm-nplus1-scroll', 'region', 'jm-nplus1-title'], [$panel->filter('.jm-table-wrap')->attr('id'), $panel->filter('.jm-table-wrap')->attr('role'), $panel->filter('.jm-table-wrap')->attr('aria-labelledby')]);

        $untitled = $crawler->filter('#jm-routes-wrap');
        static::assertSame(['div', 'jm-table-wrap'], [$untitled->nodeName(), $untitled->attr('class')]);
        static::assertNull($untitled->closest('.jm-panel')?->attr('id'));

        $inSection = new Crawler($this->composed(Block::section(new Section('commands', 'Commands', [Block::table($titled)]))));
        static::assertSame(['div', 'jm-table-wrap'], [$inSection->filter('#jm-nplus1-wrap')->nodeName(), $inSection->filter('#jm-nplus1-wrap')->attr('class')]);
        static::assertNull($inSection->filter('.jm-panel')->attr('id'));
        static::assertCount(1, $inSection->filter('[id$="-wrap"]'));
        static::assertCount(2, $crawler->filter('.jm-table-wrap[id]'));
    }

    public function testATagThatNamesATableOfThePageLeadsToItsAnchorKeepingThePeriodAndTheSort(): void
    {
        $table = self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1'), new Tag('slow', 'warn', table: 'missing')]);
        $page = new Page(new StubScreen(), [Block::table($table), Block::table(self::repeatedTable())], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
        $cell = (new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub/mirror', 'screens' => ['stub']])))->filter('#jm-stubs-wrap td.jm-col-problems');

        static::assertSame(['a', 'span'], $cell->children()->each(static fn(Crawler $tag): string => $tag->nodeName()));
        static::assertSame('/host/page/stub/mirror?menu=3&period=1h&sort=name&dir=asc#jm-nplus1-wrap', $cell->filter('a')->attr('href'));
        static::assertSame(['jm-tag jm-tag--warn', 'jm-tag jm-tag--warn'], $cell->children()->each(static fn(Crawler $tag): string => (string) $tag->attr('class')));
        static::assertSame('N+1 slow', $cell->text());

        $withoutPeriod = new Page(new StubBlockScreen('stack'), [Block::table($table), Block::table(self::repeatedTable())], null, '', '', [], ['connection' => 'cache']);
        $bare = (new Crawler($this->render('_screen.html.twig', ['page' => $withoutPeriod, 'path' => 'stack'])))->filter('#jm-stubs-wrap td.jm-col-problems a');

        static::assertSame('/host/page/stack?menu=3&connection=cache#jm-nplus1-wrap', $bare->attr('href'));

        foreach ([[], [Block::unavailable(Block::TABLE, BlockState::Error)]] as $others) {
            $missing = new Page(new StubScreen(), [Block::table($table), ...$others], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
            $spans = (new Crawler($this->render('_screen.html.twig', ['page' => $missing, 'path' => 'stub', 'screens' => ['stub']])))->filter('td.jm-col-problems');

            static::assertSame(['span', 'span'], $spans->children()->each(static fn(Crawler $tag): string => $tag->nodeName()));
        }
    }

    public function testATagThatNamesATableInAnotherSectionKeepsTheSortOfThePage(): void
    {
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('commands')]);
        $page = new Page($screen, [
            Block::section(new Section('commands', 'Commands', [Block::table(self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1')]))], 'runs', 'asc', ['runs' => 'desc'])),
            Block::section(new Section('messages', 'Messages', [Block::table(self::repeatedTable())])),
        ], Period::OneHour, 'commands.runs', 'asc', []);
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'background', 'screens' => ['background']]));

        static::assertSame('/host/page/background?menu=3&period=1h&sort=commands.runs&dir=asc#jm-nplus1-wrap', $crawler->filter('#jm-stubs-wrap a.jm-tag')->attr('href'));
        static::assertCount(1, $crawler->filter('#jm-messages #jm-nplus1-wrap'));
    }

    public function testATagThatNamesATableOfAnotherScreenLeadsToItsAnchorOnlyWhenTheScreenIsAvailable(): void
    {
        $table = self::taggedTable([new Tag('N+1', 'warn', 'queries', 'nplus1'), new Tag('12 × 5xx', 'bad', 'exceptions')]);
        $page = new Page(new StubScreen(), [Block::table($table)], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
        $cell = (new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'screens' => ['stub', 'queries', 'exceptions']])))->filter('td.jm-col-problems');

        static::assertSame(['/host/page/queries?menu=3&period=1h#jm-nplus1-wrap', '/host/page/exceptions?menu=3&period=1h'], $cell->filter('a')->each(static fn(Crawler $a): string => (string) $a->attr('href')));

        $unavailable = (new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'screens' => ['stub', 'exceptions']])))->filter('td.jm-col-problems');

        static::assertSame(['span', 'a'], $unavailable->children()->each(static fn(Crawler $tag): string => $tag->nodeName()));
        static::assertSame('jm-tag jm-tag--warn', $unavailable->filter('span')->attr('class'));
    }

    public function testATitledTableShowsItsTitleAlone(): void
    {
        $table = self::repeatedTable();
        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]));
        $panel = $crawler->filter('.jm-panel');

        static::assertSame(['section', 'jm-nplus1-title'], [$panel->nodeName(), $panel->attr('aria-labelledby')]);
        static::assertSame(['h2'], $panel->filter('.jm-panel__header')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame('Repeated queries', $crawler->filter('h2#jm-nplus1-title.jm-panel__title')->text());
        static::assertSame(['region', 'jm-nplus1-title', null], [$crawler->filter('#jm-nplus1-scroll')->attr('role'), $crawler->filter('#jm-nplus1-scroll')->attr('aria-labelledby'), $crawler->filter('#jm-nplus1-scroll')->attr('aria-label')]);
        static::assertSame('2 more queries not shown', $panel->filter('.jm-panel__footer')->text());

        $inSection = new Crawler($this->composed(Block::section(new Section('commands', 'Commands', [Block::table($table)]))));

        static::assertCount(0, $inSection->filter('.jm-panel__header'));
        static::assertSame('jm-section-commands-title', $inSection->filter('#jm-nplus1-wrap')->attr('aria-labelledby'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfALinkToATable(): void
    {
        $blocks = [
            Block::table(self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1'), new Tag('slow', 'warn', table: 'missing'), new Tag('N+1', 'warn', 'queries', 'nplus1')])),
            Block::table(self::repeatedTable()),
        ];
        $context = ['page' => new Page(new StubScreen(), $blocks, Period::OneHour, 'count', 'desc', (new StubScreen())->sorts()), 'path' => 'stub', 'screens' => ['stub', 'queries']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('href="/host/page/stub?menu=3&amp;period=1h&amp;sort=count&amp;dir=desc#jm-nplus1-wrap"', $expected);
        static::assertStringContainsString('href="/host/page/queries?menu=3&amp;period=1h#jm-nplus1-wrap"', $expected);
        static::assertStringContainsString('<h2 class="jm-card__title jm-panel__title" id="jm-nplus1-title">Repeated queries</h2>', $expected);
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
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table), 'screens' => ['exceptions', 'stack']]);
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
        $context = ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table), 'screens' => ['stub', 'exceptions', 'queries']];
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
        $again = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$reordered])), 'block' => Block::table($reordered), 'screens' => ['stub', 'exceptions', 'queries']]));

        static::assertSame($tags->eq(4)->attr('href'), $again->filter('#jm-stubs-77b01e-tag-exceptions')->attr('href'), 'a row keeps the id of its tag when it moves');
        static::assertSame('1 × 5xx', $again->filter('#jm-stubs-77b01e-tag-exceptions')->text());
    }

    public function testATagThatAsksForTheWholeOfItsTableAddsItToTheTablesAlreadyAskedWhole(): void
    {
        $table = new Table('stubs', 'Stubs', [new Column('name', 'Name', false), new Column('problems', 'Problems', false)], [
            new Row('3f2a9c', ['name' => new Cell('a'), 'problems' => Cell::tags([new Tag('N+1', 'warn', 'queries', 'nplus1', whole: true), new Tag('Here', 'warn', table: 'stubs', whole: true), new Tag('Folded', 'warn', table: 'stubs')])]),
        ]);
        $render = function (array $query) use ($table): array {
            $page = new Page(new StubScreen(), [Block::table($table)], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts(), query: $query);
            $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $page, 'block' => Block::table($table), 'screens' => ['stub', 'queries'], 'modals' => ['queries'], 'in_modal' => true]));

            return $crawler->filter('a.jm-tag')->each(static fn(Crawler $tag): array => [$tag->attr('href'), $tag->attr('data-jm-modal')]);
        };

        static::assertSame(
            [
                ['/host/page/queries?menu=3&period=1h&all=nplus1#jm-nplus1-wrap', '/host/fragment/queries?menu=3&period=1h&all=nplus1'],
                ['/host/page/stub?menu=3&period=1h&sort=name&dir=asc&all=stubs#jm-stubs-wrap', '/host/fragment/stub?menu=3&period=1h&sort=name&dir=asc&all=stubs'],
                ['/host/page/stub?menu=3&period=1h&sort=name&dir=asc#jm-stubs-wrap', '/host/fragment/stub?menu=3&period=1h&sort=name&dir=asc'],
            ],
            $render([]),
        );
        static::assertSame(
            [
                '/host/page/queries?menu=3&period=1h&all=nplus1#jm-nplus1-wrap',
                '/host/page/stub?menu=3&period=1h&sort=name&dir=asc&hide=select&all=slow%2Cstubs#jm-stubs-wrap',
                '/host/page/stub?menu=3&period=1h&sort=name&dir=asc&hide=select&all=slow#jm-stubs-wrap',
            ],
            array_column($render(['hide' => 'select', 'all' => 'slow']), 0),
        );
        static::assertSame('/host/page/stub?menu=3&period=1h&sort=name&dir=asc&all=stubs#jm-stubs-wrap', $render(['all' => 'stubs'])[1][0], 'a table already asked whole is named once');
    }

    public function testATagThatComesBeforeALinkedOneChangesNeitherItsIdNorTheOneOfAnotherRow(): void
    {
        $columns = [new Column('name', 'Name', false), new Column('problems', 'Problems', false)];
        $repeated = new Tag('N+1', 'warn', 'queries', 'nplus1');
        $render = fn(array $checkout): Crawler => new Crawler($this->render('block/table.html.twig', [
            'page' => $this->page(new ScreenView([$table = new Table('routes', 'Routes', $columns, [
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
        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table, new Table('queries', 'Queries', $table->columns, [])])), 'block' => Block::table($table), 'screens' => ['stub', 'exceptions', 'queries', 'stack']]));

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
        $part = static fn(string $id): Block => Block::section(new Section($id, ucfirst($id), [Block::table(new Table($id, ucfirst($id), $columns, $rows(), titled: false))], 'name', 'asc', ['name' => 'asc']));
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('messages')]);
        $html = $this->render('_screen.html.twig', ['page' => new Page($screen, [$part('messages'), $part('commands')], Period::OneHour, '', '', []), 'path' => 'background', 'screens' => ['background', 'exceptions']]);
        $crawler = new Crawler($html);

        static::assertSame(['jm-messages-3f2a9c-tag-exceptions', 'jm-commands-3f2a9c-tag-exceptions'], $crawler->filter('a.jm-tag')->each(static fn(Crawler $tag): string => (string) $tag->attr('id')));
        static::assertSame(['/host/page/exceptions?menu=3&period=1h', '/host/page/exceptions?menu=3&period=1h'], $crawler->filter('a.jm-tag')->each(static fn(Crawler $tag): string => (string) $tag->attr('href')));
        $ids = $crawler->filter('[id]')->each(static fn(Crawler $element): string => (string) $element->attr('id'));
        static::assertSame($ids, array_values(array_unique($ids)));
        static::assertStringContainsString('<span class="jm-tag jm-tag--bad">1 failed</span>', $this->render('_screen.html.twig', ['page' => new Page($screen, [$part('messages')], Period::OneHour, '', '', []), 'path' => 'background', 'screens' => ['background']]));
    }

    public function testTheKeyOfARowIsEscapedInTheIdOfItsTag(): void
    {
        $table = self::taggedTable([new Tag('1 failed', 'bad', 'exceptions')]);
        $hostile = new Table('stubs', 'Stubs', $table->columns, [new Row('"><i>', $table->rows[0]->cells)]);
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$hostile])), 'block' => Block::table($hostile), 'screens' => ['exceptions']]);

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
        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]));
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
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$plain])), 'block' => Block::table($plain)]);

        static::assertStringContainsString('<table class="jm-table">', $html);
        static::assertStringNotContainsString('jm-legend', $html);
    }

    public function testATableWhoseColumnsOnlyCarryADefinitionKeepsItsPlainClass(): void
    {
        $table = new Table('routes', 'Routes', [new Column('route', 'Route', false), new Column('p95', 'p95', definition: '95 % of the requests are faster.')], [new Row('k1', ['route' => new Cell('a'), 'p95' => new Cell('12 ms')])]);
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);

        static::assertStringContainsString('<table class="jm-table">', $html);
        static::assertStringNotContainsString('jm-table--legend', $html);
    }

    public function testATableWithoutItsLineOfTitleKeepsItsNameForAssistiveTechnologyAndItsFooter(): void
    {
        $table = self::slimTable();
        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]));
        $panel = $crawler->filter('.jm-panel');

        static::assertSame('div', $panel->nodeName());
        static::assertNull($panel->attr('aria-labelledby'));
        static::assertCount(0, $crawler->filter('.jm-panel__header, h2, .jm-panel__meta, .jm-legend'));
        static::assertSame(['region', 'Routes', null], [$crawler->filter('#jm-routes-wrap')->attr('role'), $crawler->filter('#jm-routes-wrap')->attr('aria-label'), $crawler->filter('#jm-routes-wrap')->attr('aria-labelledby')]);
        static::assertSame(['3 more routes not shown'], $panel->children('p')->each(static fn(Crawler $p): string => $p->text()));

        $section = new Section('routes', 'Routes', [Block::table($table)]);
        $inSection = new Crawler($this->composed(Block::section($section)));

        static::assertSame('jm-section-routes-title', $inSection->filter('.jm-table-wrap')->attr('aria-labelledby'));
        static::assertCount(0, $inSection->filter('.jm-panel__header'));
    }

    public function testTheTextsOfTheBareTableAreEscaped(): void
    {
        $h = self::HOSTILE;
        $table = new Table('routes', $h, [new Column('route', $h, false), new Column('p95', $h, definition: $h), new Column('split', $h, false, legend: true), new Column('problems', $h, false)], [
            new Row('k1', ['route' => Cell::route('GET ' . $h, definition: $h), 'problems' => Cell::tags([new Tag($h, 'bad', 'stub'), new Tag($h, 'warn')])]),
        ], 2, titled: false);
        $html = $this->stubPage([Block::table($table)]);

        static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        static::assertDoesNotMatchRegularExpression('/\sstyle=/', $html);
        static::assertSame($h, (new Crawler($html))->filter('#jm-routes-wrap')->attr('aria-label'));
        static::assertSame($h, (new Crawler($html))->filter('code.jm-route')->attr('title'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfTheBareTable(): void
    {
        $context = ['page' => new Page(new StubScreen(), [Block::table(self::slimTable())], Period::OneHour, 'count', 'desc', (new StubScreen())->sorts()), 'path' => 'stub', 'screens' => ['stub', 'exceptions']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('<h1 class="jm-heading__title">Stub</h1>', $expected);
        static::assertStringContainsString('id="jm-routes-wrap"', $expected);
        foreach (['a string', ['stub', 'exceptions', 'queries'], new \ArrayObject(['id' => 'x', 'path' => 'queries', 'sort' => 'name', 'tone' => 'bad', 'text' => 'x', 'legend' => true, 'definition' => 'x']), new \stdClass(), true, false, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tile', 'tag', 'column', 'title', 'label', 'chip', 'chip_linked', 'linked', 'element', 'heading', 'target', 'period_query', 'part', 'word', 'section', 'screens'], $global)));
        }
    }

    public function testAPageThatOpensOnASectionOpensOnItsNameWithoutSentence(): void
    {
        $crawler = new Crawler($this->composed(self::part('cache', 'Cache', rows: 1), self::part('http', 'HTTP', rows: 1)));

        static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
        static::assertSame(['div', 'section', 'section'], $crawler->filter('.jm-screen > :not(template)')->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertCount(0, $crawler->filter('.jm-heading__text, .jm-visually-hidden'));
        static::assertSame(['Cache', 'HTTP'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertCount(0, $crawler->filter('[aria-label="Summary"]'));
        static::assertCount(1, (new Crawler($this->composed(self::part('cache', 'Cache', rows: 0))))->filter('h1.jm-heading__title'));
    }

    public function testACauseBeforeTheSectionsBringsTheSentenceUnderTheName(): void
    {
        $crawler = new Crawler($this->composed(Block::unavailable(Block::TABLE, BlockState::RecordingDisabled), self::part('cache', 'Cache', rows: 1)));

        static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
        static::assertSame('Work done in the background, last hour.', $crawler->filter('.jm-heading > .jm-heading__text')->text());
        static::assertCount(0, $crawler->filter('.jm-visually-hidden'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfASection(): void
    {
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('cache')]);

        foreach ([[self::part('cache', 'Cache', rows: 2), self::part('http', 'HTTP', rows: 0)], [Block::unavailable(Block::TABLE, BlockState::RecordingDisabled), self::part('cache', 'Cache', rows: 1)]] as $i => $blocks) {
            $context = ['page' => new Page($screen, $blocks, Period::OneHour, '', '', []), 'path' => 'background', 'screens' => ['background']];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('<section class="jm-part jm-card" id="jm-cache" aria-labelledby="jm-section-cache-title">', $expected, (string) $i);
            foreach (['a string', ['background', 'pools'], new \ArrayObject(['id' => 'x', 'tiled' => false, 'title' => 'x', 'summary' => 'x', 'blocks' => [], 'empty' => null, 'sort' => 'name', 'table' => 'missing', 'tone' => 'bad', 'text' => 'x']), new \stdClass(), true, false, null] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tile', 'tag', 'table', 'target', 'section', 'part', 'opening', 'lead_titles', 'title_id', 'inner', 'row', 'here', 'anchor', 'tile_query', 'linked', 'element', 'heading', 'titled', 'page_title', 'screens'], $global)), (string) $i);
            }
        }
    }

    public function testTheHeadOfAComponentShowsItsNameItsVersionThenItsNotesOnOneLine(): void
    {
        $html = $this->screen(Block::componentHead(new ComponentHead('mysql.default', 'MySQL · default', 'ok', 'MySQL 8.4.3', ['read 2 min ago'], readAt: 1800000000, address: 'db.internal:3306')));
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
        static::assertSame([null, null, null, null], $head->filter('.jm-chead__name, .jm-chead__version, .jm-chead__note')->each(static fn(Crawler $part): ?string => $part->attr('title')));
        static::assertSame('MySQL · default MySQL 8.4.3 db.internal:3306 read 2 min ago', $head->text());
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

    public function testTheNameOfAHeadIsTheTitleOfThePageOrAHiddenSecondLevelTitleUnderTheHeaderOfTheHost(): void
    {
        $block = Block::componentHead(new ComponentHead('php', 'PHP', 'ok', '8.5.13'));
        $names = fn(bool $titles, bool $hostHeader): array => (new Crawler($this->render('block/component_head.html.twig', ['block' => $block, 'page_title' => $titles, 'host_header' => $hostHeader])))
            ->filter('.jm-chead__line > *, .jm-chead > h2')->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text());

        static::assertSame(['h1.jm-chead__name PHP', 'span.jm-chead__version 8.5.13'], $names(true, false));
        static::assertSame(['h2.jm-chead__name jm-visually-hidden PHP'], $names(true, true), 'under the header of the host, the version of a component is not shown');
        static::assertSame(['h2.jm-chead__name PHP', 'span.jm-chead__version 8.5.13'], $names(false, false));
        static::assertSame(['h2.jm-chead__name PHP', 'span.jm-chead__version 8.5.13'], $names(false, true));

        $page = new Crawler($this->screen($block, Block::componentHead(new ComponentHead('php', 'PHP', 'ok', '8.5.13'))));
        static::assertSame(['PHP'], $page->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()), 'only the head that opens the page titles it');
        static::assertSame(['PHP'], $page->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
    }

    public function testUnderTheHeaderOfTheHostAHeadOnlyShowsTheAgeTheNextTryOrReadingAndTakesNoRoomWithoutThem(): void
    {
        $render = fn(Block $head, bool $hostHeader): Crawler => (new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('mysql'), [$head], null, '', '', []), 'path' => 'stack/mysql', 'host_header' => $hostHeader])))->filter('.jm-chead');
        $older = ["read 2\u{00A0}min ago"];
        $failed = ["read 2\u{00A0}min ago", "next try in 30\u{00A0}s"];

        foreach ([
            'read' => [Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'ok', 'MySQL 8.4.3', [], false, 1800000000, 'db.internal:3306')), [], ''],
            'an older value' => [Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'warn', 'MySQL 8.4.3', $older, false, 1800000000, 'db.internal:3306')), $older, ''],
            'a failed read' => [Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'bad', 'MySQL 8.4.3', $failed, false, 1800000000, 'db.internal:3306')), $failed, ''],
            'never read' => [Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'unknown', reading: true, address: 'db.internal:3306'))->withReading(), [], 'Reading…'],
        ] as $case => [$block, $notes, $reading]) {
            $hosted = $render($block, true);
            $own = $render($block, false);

            static::assertSame(['mysql.main', $block->content->verdict], [$hosted->attr('data-jm-component'), $hosted->attr('data-jm-verdict')], $case);
            static::assertSame([$own->attr('data-jm-read-at'), $own->attr('data-jm-reading')], [$hosted->attr('data-jm-read-at'), $hosted->attr('data-jm-reading')], $case);
            static::assertSame(['MySQL · main'], $hosted->filter('h2.jm-chead__name.jm-visually-hidden')->each(static fn(Crawler $name): string => $name->text()), $case);
            static::assertCount(0, $hosted->filter('.jm-chead__version, h1'), $case);
            static::assertStringNotContainsString('db.internal:3306', $hosted->html(), $case);
            static::assertSame($notes, $hosted->filter('.jm-chead__line > .jm-chead__note')->each(static fn(Crawler $note): string => $note->text()), $case);
            static::assertSame($reading, $hosted->filter('.jm-chead__reading')->count() > 0 ? $hosted->filter('.jm-chead__reading')->text() : '', $case);
            static::assertSame($notes === [] && $reading === '' ? 'jm-chead jm-chead--bare' : 'jm-chead', $hosted->attr('class'), $case);

            static::assertSame('jm-chead', $own->attr('class'), $case);
            static::assertSame(
                ['h1.jm-chead__name MySQL · main', ...($block->content->version === null ? [] : ['span.jm-chead__version MySQL 8.4.3']), 'span.jm-chead__note db.internal:3306', ...array_map(static fn(string $note): string => 'span.jm-chead__note ' . $note, $notes)],
                $own->filter('.jm-chead__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()),
                $case,
            );
        }
    }

    public function testAHeadNeverReadSaysReadingUnderItsLineAndMarksItself(): void
    {
        $waiting = Block::componentHead(new ComponentHead('redis.cache', 'Redis · redis:6379', 'unknown', reading: true));
        $crawler = new Crawler($this->screen($waiting, Block::componentHead(new ComponentHead('php', 'PHP', 'ok', '8.5.13', readAt: 1800000000))));
        $head = $crawler->filter('[data-jm-component="redis.cache"]');

        static::assertSame(['', 'unknown', null], array_map($head->attr(...), ['data-jm-reading', 'data-jm-verdict', 'data-jm-read-at']));
        static::assertSame(['div.jm-chead__line', 'p.jm-chead__reading'], $head->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['h1.jm-chead__name'], $head->filter('.jm-chead__line')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame('Reading…', $head->filter('.jm-chead__reading')->text());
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
        $crawler = new Crawler($this->screen(Block::componentHead(new ComponentHead('postgresql.' . $name, $name, 'ok', $version, address: 'db.internal:5432'))));

        static::assertSame([64, 60], [\strlen($name), \strlen($version)]);
        static::assertSame([$name], $crawler->filter('.jm-chead__name')->each(static fn(Crawler $part): string => $part->text()));
        static::assertSame([$version], $crawler->filter('.jm-chead__version')->each(static fn(Crawler $part): string => $part->text()));
        static::assertSame('postgresql.' . $name, $crawler->filter('.jm-chead')->attr('data-jm-component'));
    }

    public function testACardTitleSaysOnHoverTheWholeOfWhatItShortens(): void
    {
        $crawler = new Crawler($this->screen(Block::detailRow(new DetailRow([
            new DetailCard('workers-1', 'Workers · index.php', [new DetailZone([new BigValue('Mode', 'Worker')])], hint: '/app/public/"index".php'),
            new DetailCard('workers-2', 'Workers · api', [new DetailZone([new BigValue('Mode', 'Worker')])]),
        ]))));

        static::assertSame(
            ['/app/public/"index".php', null],
            $crawler->filter('.jm-dcard .jm-card__title')->each(static fn(Crawler $title): ?string => $title->attr('title')),
        );
        static::assertSame(['Workers · index.php', 'Workers · api'], $crawler->filter('.jm-dcard')->each(static fn(Crawler $card): ?string => $card->attr('aria-label')));
    }

    public function testAShareBarDrawsItsPartsAndNamesEachWithItsCountUnderIt(): void
    {
        $bar = new ShareBar('Slots', [
            new SharePart('used', 'Busy', 150, '150'),
            new SharePart('spare', 'Idle', 0, '0', 'waiting for a connection'),
            new SharePart('free', 'Open slots', 250, '250'),
        ], 'info', '37.5 % of the 400 slots');
        $html = $this->screen(Block::detailRow(new DetailRow([new DetailCard('workers', 'Workers', [new DetailZone([$bar])])])));
        $crawler = new Crawler($html);
        $drawn = $crawler->filter('#jm-detail-workers .jm-dbar');

        static::assertSame(['jm-dbar jm-dbar--info', 'Slots', '37.5 % of the 400 slots'], [$drawn->attr('class'), $drawn->attr('data-jm-figure'), $drawn->attr('title')]);
        static::assertStringContainsString('<svg class="jm-dbar__bar" viewBox="0 0 400 10" preserveAspectRatio="none" aria-hidden="true" focusable="false">', $html);
        static::assertSame(
            [['jm-dbar__part jm-dbar__part--used', '0', '150'], ['jm-dbar__part jm-dbar__part--free', '150', '250']],
            $drawn->filter('svg.jm-dbar__bar > rect')->each(static fn(Crawler $rect): array => [$rect->attr('class'), $rect->attr('x'), $rect->attr('width')]),
            'a part that counts none is not drawn',
        );
        static::assertSame(
            [['Busy', '150', null, 'Busy 150'], ['Idle', '0', 'waiting for a connection', 'Idle 0'], ['Open slots', '250', null, 'Open slots 250']],
            $drawn->filter('ul.jm-dbar__legend > li.jm-dbar__share')->each(static fn(Crawler $share): array => [$share->attr('data-jm-figure'), $share->attr('data-jm-value'), $share->attr('title'), $share->text()]),
            'and keeps its line under the bar',
        );
        static::assertSame(
            ['jm-dbar__part jm-dbar__part--used', 'jm-dbar__part jm-dbar__part--spare', 'jm-dbar__part jm-dbar__part--free'],
            $drawn->filter('li.jm-dbar__share > svg.jm-dbar__swatch[aria-hidden="true"] > rect')->each(static fn(Crawler $rect): string => (string) $rect->attr('class')),
        );
    }

    public function testTheLimitABarEndsOnIsWrittenAloneAtTheEndOfItsLegend(): void
    {
        $bar = new ShareBar('Memory', [
            new SharePart('used', 'Used', 40, '40 MB'),
            new SharePart('free', 'Limit', 60, '100 MB', 'maxmemory', bare: true),
        ], 'ok', tick: new ShareTick('Peak', 90, '90 MB'));
        $crawler = new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('memory', 'Memory', [new DetailZone([$bar, new FigureList([new Figure('RSS', '50 MB')], narrow: true)])])]))));
        $shares = $crawler->filter('#jm-detail-memory ul.jm-dbar__legend > li');

        static::assertSame(
            [['jm-dbar__share', 'Used', 'Used 40 MB'], ['jm-dbar__share', 'Peak', 'Peak 90 MB'], ['jm-dbar__share jm-dbar__share--bare', 'Limit', 'Limit 100 MB']],
            $shares->each(static fn(Crawler $share): array => [$share->attr('class'), $share->attr('data-jm-figure'), $share->text()]),
        );

        $limit = $shares->eq(2);

        static::assertSame(['maxmemory', '100 MB'], [$limit->attr('title'), $limit->attr('data-jm-value')]);
        static::assertSame('Limit', trim($limit->filter('span.jm-visually-hidden')->text()), 'its label is only read aloud');
        static::assertCount(0, $limit->filter('svg'), 'and it has no swatch: the end of the bar shows it');
        static::assertCount(1, $crawler->filter('#jm-detail-memory .jm-dbar + .jm-dlist.jm-dlist--narrow'));
        static::assertCount(0, $crawler->filter('#jm-detail-memory .jm-dlist--titled, #jm-detail-memory .jm-dzone--aligned'));

        $aligned = new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('connections', 'Connections', [
            new DetailZone([new FigureList([new Figure('Blocked', '0')])], aligned: true),
            new DetailZone([new FigureList([new Figure('Received', '12')], 'Since the server started')], 2),
        ])]))));

        static::assertSame(
            ['jm-dzone jm-dzone--w1 jm-dzone--aligned', 'jm-dzone jm-dzone--w2'],
            $aligned->filter('#jm-detail-connections .jm-dzone')->each(static fn(Crawler $zone): string => (string) $zone->attr('class')),
        );
    }

    public function testAPlotDrawsItsScaleItsBarsAndALegendThatHidesAndShowsEachSeries(): void
    {
        $block = Block::detailRow(new DetailRow([new DetailCard('plot', 'Responses per minute', [new DetailZone([self::statusPlot(['3xx'])])], weight: 2)]));
        $page = new Page(new StubBlockScreen('stack'), [$block], Period::OneHour, '', '', [], ['hide' => '3xx', 'connection' => 'reports']);
        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'stack']);
        $plot = (new Crawler($html))->filter('#jm-detail-plot figure#jm-plot-responses');

        static::assertSame('jm-plot jm-plot--bars', $plot->attr('class'));
        static::assertSame(['0', '5', '10'], $plot->filter('.jm-plot__scale > .jm-plot__tick')->each(static fn(Crawler $tick): string => $tick->text()));
        $area = $plot->filter('.jm-plot__area.jm-curve');
        static::assertSame(['1800000000', '60', '[[0,"2xx 8 \u00b7 5xx 2"],[90,"5xx 1"]]'], [$area->attr('data-jm-curve-last'), $area->attr('data-jm-curve-step'), $area->attr('data-jm-curve-points')]);
        static::assertStringContainsString('<svg class="jm-plot__svg" viewBox="0 0 600 100" preserveAspectRatio="none" role="img" aria-label="Responses over the period: 2xx, 5xx, peak 10" focusable="false">', $html);
        static::assertSame(
            ['jm-plot__bar jm-plot__bar--2xx', 'jm-plot__bar jm-plot__bar--5xx', 'jm-plot__bar jm-plot__bar--5xx'],
            $area->filter('svg > rect')->each(static fn(Crawler $bar): string => (string) $bar->attr('class')),
        );
        static::assertCount(3, $area->filter('svg > path.jm-plot__grid'));
        static::assertCount(0, $area->filter('svg > path.jm-plot__line, svg > path.jm-plot__limit'));
        static::assertSame(
            [['1799999940', ''], ['1800000000', '']],
            [$plot->filter('.jm-plot__times > time')->first()->extract(['data-jm-at', 'hidden'])[0], $plot->filter('.jm-plot__times > time')->last()->extract(['data-jm-at', 'hidden'])[0]],
        );
        static::assertSame(
            [
                ['jm-plot-responses-2xx', 'jm-plot__toggle', '/host/page/stack?menu=3&period=1h&connection=reports&hide=2xx%2C3xx', '/host/fragment/stack?menu=3&period=1h&connection=reports&hide=2xx%2C3xx', 'Success', 'Hide 2xx'],
                ['jm-plot-responses-3xx', 'jm-plot__toggle jm-plot__toggle--off', '/host/page/stack?menu=3&period=1h&connection=reports', '/host/fragment/stack?menu=3&period=1h&connection=reports', null, 'Show 3xx'],
                ['jm-plot-responses-5xx', 'jm-plot__toggle', '/host/page/stack?menu=3&period=1h&connection=reports&hide=3xx%2C5xx', '/host/fragment/stack?menu=3&period=1h&connection=reports&hide=3xx%2C5xx', null, 'Hide 5xx'],
            ],
            $plot->filter('ul.jm-plot__keys > li.jm-plot__key > a')->each(static fn(Crawler $key): array => [$key->attr('id'), $key->attr('class'), $key->attr('href'), $key->attr('data-jm-modal'), $key->attr('title'), $key->text()]),
            'a key keeps the rest of the address and leads to no anchor, so that the modal stays where it is',
        );
        static::assertSame(
            ['jm-plot__mark jm-plot__mark--2xx', 'jm-plot__mark jm-plot__mark--3xx', 'jm-plot__mark jm-plot__mark--5xx'],
            $plot->filter('.jm-plot__keys .jm-plot__mark')->each(static fn(Crawler $mark): string => (string) $mark->attr('class')),
        );
    }

    public function testAPlotOfLinesDrawsItsLimitAndNamesItInALegendWithoutLink(): void
    {
        $plot = new Plot('time', 'Response time', Plot::LINES, [new PlotSeries('average', 'Average', [120.0, 200.0, 300.0], filled: true), new PlotSeries('p95', 'p95', [200.0, 300.0, 1400.0], hint: 'a hint')], 1800000000, 60, 'duration', 1000.0, 'slow, from 1.0 s');
        $drawn = (new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('time', 'Response time', [new DetailZone([$plot])])])))))->filter('#jm-plot-time');

        static::assertSame(['0', '500 ms', '1.0 s', '1.5 s'], $drawn->filter('.jm-plot__tick')->each(static fn(Crawler $tick): string => $tick->text()));
        static::assertSame(
            ['jm-plot__grid jm-plot__grid--base', 'jm-plot__grid', 'jm-plot__grid', 'jm-plot__grid', 'jm-plot__line jm-plot__line--p95', 'jm-plot__wash jm-plot__wash--average', 'jm-plot__line jm-plot__line--average', 'jm-plot__limit'],
            $drawn->filter('svg > path')->each(static fn(Crawler $path): string => (string) $path->attr('class')),
        );
        static::assertSame('M0,33.33 H600', $drawn->filter('path.jm-plot__limit')->attr('d'));
        static::assertCount(0, $drawn->filter('svg > rect, a'));
        static::assertSame(
            [['jm-plot__key', null, 'Average'], ['jm-plot__key', 'a hint', 'p95'], ['jm-plot__key', null, 'slow, from 1.0 s']],
            $drawn->filter('.jm-plot__keys > li')->each(static fn(Crawler $key): array => [$key->attr('class'), $key->attr('title'), $key->text()]),
        );
    }

    public function testAPlotThatNamesProblemsDrawsThemOnAStripUnderItsLinesAndNamesTheirTonesInItsLegend(): void
    {
        $series = [new PlotSeries('handled', 'Handled', [4, 0, 2, 6, 1], filled: true), new PlotSeries('sent', 'Sent', [4, 1, 2, 5, 1])];
        $plot = new Plot('flow', 'Messages', Plot::LINES, $series, 1800000000, 60, problems: [0 => ['tone' => 'warn', 'text' => '1 retried'], 3 => ['tone' => 'bad', 'text' => '2 failed']], problemKeys: ['warn' => 'Retried', 'bad' => 'Failed']);
        $drawn = (new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('flow', 'Messages', [new DetailZone([$plot])])])))))->filter('#jm-plot-flow');

        static::assertSame(
            [['jm-sheet__cell jm-sheet__cell--warn', '-4', '7'], ['jm-sheet__cell jm-sheet__cell--bad', '446', '10']],
            $drawn->filter('svg.jm-sheet__strip > rect')->each(static fn(Crawler $cell): array => [(string) $cell->attr('class'), (string) $cell->attr('x'), (string) $cell->attr('height')]),
        );
        static::assertSame('true', $drawn->filter('svg.jm-sheet__strip')->attr('aria-hidden'));
        static::assertSame(['Handled', 'Sent', 'Retried', 'Failed'], $drawn->filter('.jm-plot__keys > li')->each(static fn(Crawler $key): string => $key->text()));
        static::assertSame(['jm-sheet__cell jm-sheet__cell--warn', 'jm-sheet__cell jm-sheet__cell--bad'], $drawn->filter('.jm-plot__keys svg.jm-plot__state > rect')->each(static fn(Crawler $cell): string => (string) $cell->attr('class')));
        static::assertSame('Handled 6 · Sent 5 · 2 failed', json_decode((string) $drawn->filter('.jm-plot__area')->attr('data-jm-curve-points'), true)[3][1]);

        $plain = (new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('flow', 'Messages', [new DetailZone([new Plot('flow', 'Messages', Plot::LINES, $series, 1800000000, 60)])])])))))->filter('#jm-plot-flow');

        static::assertCount(0, $plain->filter('.jm-sheet__strip, .jm-plot__state'));
    }

    public function testAPlotOfOneSeriesHasNoLegend(): void
    {
        $plot = new Plot('traffic', 'Requests', Plot::AREA, [new PlotSeries('requests', 'Requests', [1, 4, 2], filled: true)], 1800000000, 60);
        $drawn = (new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('traffic', 'Requests per minute', [new DetailZone([$plot])])])))))->filter('#jm-plot-traffic');

        static::assertCount(1, $drawn->filter('svg > path.jm-plot__wash--requests'));
        static::assertCount(0, $drawn->filter('.jm-plot__keys'));
        static::assertCount(0, $drawn->filter('.jm-plot__times > time:not([hidden])'), 'the browser writes the times in its own zone');
    }

    public function testAShareListNamesEachLineWithItsBarItsCountAndItsShare(): void
    {
        $list = new ShareList('Responses by status', [
            new ShareLine('2xx', '2xx', 98, '98', 98.0, '98 %', hint: 'Success'),
            new ShareLine('3xx', '3xx', 0, '0', 0.0, '0 %'),
            new ShareLine('5xx', '5xx', 2, '2', 0.02, '<0.1 %', 'bad', 'Server error'),
        ]);
        $drawn = (new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('responses', 'Responses', [new DetailZone([$list])], untitled: true)])))))->filter('#jm-detail-responses ul.jm-slist');

        static::assertSame('Responses by status', $drawn->attr('aria-label'));
        static::assertSame(
            [
                ['jm-slist__line', '2xx', '98', 'Success', '2xx Success', '98', '98 %'],
                ['jm-slist__line jm-slist__line--zero', '3xx', '0', null, '3xx', '0', '0 %'],
                ['jm-slist__line', '5xx', '2', 'Server error', '5xx Server error', '2', '<0.1 %'],
            ],
            $drawn->filter('li')->each(static fn(Crawler $line): array => [
                $line->attr('class'), $line->attr('data-jm-figure'), $line->attr('data-jm-value'), $line->attr('title'),
                $line->filter('.jm-slist__name')->text(), $line->filter('.jm-slist__count')->text(), $line->filter('.jm-slist__share')->text(),
            ]),
        );
        static::assertSame(['98', null, '1.5'], $drawn->filter('li')->each(static fn(Crawler $line): ?string => $line->filter('rect.jm-slist__fill')->count() > 0 ? $line->filter('rect.jm-slist__fill')->attr('width') : null), 'a line that counts stays visible');
        static::assertSame(['jm-tag jm-tag--bad'], $drawn->filter('.jm-slist__count > .jm-tag')->each(static fn(Crawler $tag): string => (string) $tag->attr('class')));
    }

    public function testADonutDrawsItsPartsAroundItsTotalAndNamesEachUnderItWithItsCountAndItsShare(): void
    {
        $donut = new Donut('Queries', '200', 'queries', [
            new ShareLine('select', 'SELECT', 150, '150', 75.0, '75 %'),
            new ShareLine('insert', 'INSERT', 0, '0', 0.0, '0 %'),
            new ShareLine('other', 'Other', 50, '50', 25.0, '25 %', hint: 'Any other statement'),
        ], [new Figure('Average rate', '3.3 / min'), new Figure('Peak', '12 / min', 'In one minute')]);
        $html = $this->screen(Block::detailRow(new DetailRow([new DetailCard('activity', 'Queries', [new DetailZone([$donut])], untitled: true)])));
        $drawn = (new Crawler($html))->filter('#jm-detail-activity .jm-donut');

        static::assertSame(['Queries', '200', '200 queries'], [$drawn->filter('.jm-donut__ring')->attr('data-jm-figure'), $drawn->filter('.jm-donut__ring')->attr('data-jm-value'), $drawn->filter('.jm-donut__total')->text()]);
        static::assertSame('true', $drawn->filter('svg')->attr('aria-hidden'));
        static::assertSame(
            [['jm-donut__slice jm-donut__slice--select', '74.2 25.8', '24.6'], ['jm-donut__slice jm-donut__slice--other', '24.2 75.8', '-50.4']],
            $drawn->filter('circle.jm-donut__slice')->each(static fn(Crawler $slice): array => [$slice->attr('class'), $slice->attr('stroke-dasharray'), $slice->attr('stroke-dashoffset')]),
        );
        static::assertSame(
            [['Average rate', '3.3 / min', null, 'Average rate', '3.3 / min'], ['Peak', '12 / min', 'In one minute', 'Peak', '12 / min In one minute']],
            $drawn->filter('dl.jm-donut__figures > div')->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title'), $figure->filter('dt')->text(), $figure->filter('dd')->text()]),
        );
        static::assertSame('Queries', $drawn->filter('ul.jm-donut__keys')->attr('aria-label'));
        static::assertSame(
            [
                ['jm-donut__key', 'SELECT', '150', 'jm-donut__mark jm-donut__mark--select', 'SELECT', '150', '75 %'],
                ['jm-donut__key jm-donut__key--zero', 'INSERT', '0', 'jm-donut__mark jm-donut__mark--insert', 'INSERT', '0', '0 %'],
                ['jm-donut__key', 'Other', '50', 'jm-donut__mark jm-donut__mark--other', 'Other Any other statement', '50', '25 %'],
            ],
            $drawn->filter('li')->each(static fn(Crawler $key): array => [
                $key->attr('class'), $key->attr('data-jm-figure'), $key->attr('data-jm-value'), $key->filter('.jm-donut__mark')->attr('class'),
                $key->filter('.jm-donut__name')->text(), $key->filter('.jm-donut__count')->text(), $key->filter('.jm-donut__share')->text(),
            ]),
        );
        static::assertStringNotContainsString(' style=', $html);

        $bare = (new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('activity', 'Queries', [new DetailZone([new Donut('Queries', '0', 'queries', [])])], untitled: true)])))))->filter('.jm-donut');

        static::assertCount(0, $bare->filter('dl, circle.jm-donut__slice'));
        static::assertCount(1, $bare->filter('circle.jm-donut__track'));
    }

    public function testTheTextsOfADonutAreEscaped(): void
    {
        $h = self::HOSTILE;
        $html = $this->screen(Block::detailRow(new DetailRow([new DetailCard('activity', 'Queries', [new DetailZone([new Donut($h, $h, $h, [new ShareLine('select', $h, 1, $h, 100.0, $h, hint: $h)], [new Figure($h, $h, $h)])])], untitled: true)])));

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('"x', $html);
        static::assertSame($h, (new Crawler($html))->filter('.jm-donut__key')->attr('data-jm-figure'));
    }

    public function testATableThatFoldsEndsOnALinkToTheAddressThatShowsItWholeOrFoldsItAgain(): void
    {
        $render = function (Table $table, bool $inModal, array $query = []): Crawler {
            $page = new Page(new StubScreen(), [Block::table($table)], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts(), query: $query);

            return new Crawler($this->render('block/table.html.twig', ['page' => $page, 'block' => Block::table($table), 'in_modal' => $inModal]));
        };
        $slim = self::slimTable();
        $folded = new Table($slim->id, $slim->title, $slim->columns, $slim->rows, 0, $slim->noun, titled: false, fold: new Fold('all', 'slow,routes', false, 'Show all 7'));
        $link = $render($folded, true, ['hide' => 'select', 'all' => 'slow'])->filter('p.jm-panel__footer--fold > a');

        static::assertSame(['jm-fold-link', 'jm-routes-fold', 'Show all 7'], [$link->attr('class'), $link->attr('id'), $link->text()]);
        static::assertSame('true', $link->filter('svg')->attr('aria-hidden'));
        static::assertSame(
            ['/host/page/stub?menu=3&period=1h&sort=name&dir=asc&hide=select&all=slow%2Croutes#jm-routes-wrap', '/host/fragment/stub?menu=3&period=1h&sort=name&dir=asc&hide=select&all=slow%2Croutes'],
            [$link->attr('href'), $link->attr('data-jm-modal')],
        );

        $whole = new Table($slim->id, $slim->title, $slim->columns, $slim->rows, 3, $slim->noun, titled: false, fold: new Fold('all', '', true, 'Show fewer'));
        $footer = $render($whole, false, ['all' => 'routes'])->filter('p.jm-panel__footer--fold');

        static::assertSame(['3 more routes not shown', 'Show fewer'], $footer->children()->each(static fn(Crawler $part): string => $part->text()));
        static::assertSame(['jm-fold-link jm-fold-link--open', '/host/page/stub?menu=3&period=1h&sort=name&dir=asc#jm-routes-wrap', null], [$footer->filter('a')->attr('class'), $footer->filter('a')->attr('href'), $footer->filter('a')->attr('data-jm-modal')]);
        static::assertCount(0, $render($slim, true)->filter('.jm-fold-link, .jm-panel__footer--fold'));
    }

    public function testAHistogramDrawsABarPerBoundWithItsCountItsMarksAndItsLimit(): void
    {
        $histogram = new Histogram('Requests by response time', [
            new HistogramBar('500 ms', 50, '50', ['median']),
            new HistogramBar('1 s', 0, '0'),
            new HistogramBar('more', 100, '100', ['p95']),
        ], 1, 'slow', 'Up to each bound.');
        $html = $this->screen(Block::detailRow(new DetailRow([new DetailCard('distribution', 'Distribution', [new DetailZone([$histogram])])])));
        $drawn = (new Crawler($html))->filter('#jm-detail-distribution figure.jm-histo');

        static::assertStringContainsString('aria-label="Requests by response time: up to 500 ms 50, up to 1 s 0, more 100"', $html);
        static::assertSame([['27.333%', '42'], ['27.333%', '84']], $drawn->filter('rect.jm-histo__bar')->each(static fn(Crawler $bar): array => [$bar->attr('width'), $bar->attr('height')]), 'a bound that counts none has no bar');
        static::assertSame(['50', '', '100'], $drawn->filter('text.jm-histo__count')->each(static fn(Crawler $count): string => $count->text()));
        static::assertSame(['500 ms', '1 s', 'more'], $drawn->filter('text.jm-histo__bound')->each(static fn(Crawler $bound): string => $bound->text()));
        static::assertSame(['median', 'p95'], $drawn->filter('text.jm-histo__mark')->each(static fn(Crawler $mark): string => $mark->text()));
        static::assertSame(['66.667%', '66.667%', 'slow'], [$drawn->filter('line.jm-histo__limit')->attr('x1'), $drawn->filter('line.jm-histo__limit')->attr('x2'), $drawn->filter('text.jm-histo__limitword')->text()]);
        static::assertNotSame($drawn->filter('text.jm-histo__mark')->last()->attr('y'), $drawn->filter('text.jm-histo__limitword')->attr('y'), 'a mark over the bar after the limit is not written over its word');
        static::assertSame('median: up to 500 ms. p95: above the last bound. slow: above 1 s.', $drawn->filter('p.jm-visually-hidden')->text());
        static::assertSame('Up to each bound.', $drawn->filter('figcaption.jm-histo__note')->text());
    }

    public function testAHeadingNamesTheRowsUnderItAndACardUnderItKeepsItsTitleForScreenReadersOnly(): void
    {
        $row = Block::detailRow(new DetailRow([new DetailCard('responses', 'Responses', [new DetailZone([new BigValue('Requests', '12', labelled: true)])], untitled: true)]));
        $crawler = new Crawler($this->screen(Block::heading(new Heading('requests-responses', 'Responses', new Mark('bad', 'Critical'))), Block::heading(new Heading('requests-traffic', 'Traffic')), $row));

        static::assertSame(
            [['jm-heading-requests-responses', 'Responses Critical'], ['jm-heading-requests-traffic', 'Traffic']],
            $crawler->filter('h2.jm-dheading')->each(static fn(Crawler $heading): array => [$heading->attr('id'), $heading->text()]),
        );
        static::assertSame(['jm-tag jm-tag--bad'], $crawler->filter('.jm-dheading > .jm-tag')->each(static fn(Crawler $tag): string => (string) $tag->attr('class')));
        $card = $crawler->filter('#jm-detail-responses');
        static::assertSame('Responses', $card->attr('aria-label'));
        static::assertStringContainsString('jm-dcard--untitled', (string) $card->attr('class'));
        static::assertCount(0, $card->filter('.jm-card__head, h2, h3'));
        static::assertSame('12', $card->filter('[data-jm-figure="Requests"]')->attr('data-jm-value'));
    }

    public function testTheSortLinksAndTheStatusOfARowKeepWhatThePageHides(): void
    {
        $table = new Table('stubs', 'Stubs', [new Column('name', 'Name', false, 'name'), new Column('status', 'Status', false)], [
            new Row('k1', ['name' => new Cell('a'), 'status' => Cell::statuses(['2xx' => 3, '5xx' => 1])]),
        ]);
        $page = new Page(new StubScreen(), [Block::table($table)], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts(), ['hide' => '2xx']);
        $crawler = new Crawler($this->render('block/table.html.twig', ['page' => $page, 'block' => Block::table($table)]));

        static::assertStringEndsWith('&hide=2xx', (string) $crawler->filter('thead a.jm-sort')->attr('href'));
        $status = $crawler->filter('tbody .jm-split');
        static::assertSame(['jm-split jm-split--status', '2xx 3, 5xx 1', '2xx 3, 5xx 1'], [$status->attr('class'), $status->attr('title'), $status->filter('.jm-visually-hidden')->text()]);
        static::assertSame(['jm-split__part jm-split__part--2xx', 'jm-split__part jm-split__part--5xx'], $status->filter('rect')->each(static fn(Crawler $part): string => (string) $part->attr('class')));
    }

    public function testATickOfAShareBarIsDrawnOverItsPartsAndNamedBeforeWhatIsFree(): void
    {
        $bar = new ShareBar('Connections', [
            new SharePart('used', 'Open', 30, '30'),
            new SharePart('free', 'Limit', 70, '100', 'max_connections'),
        ], 'ok', tick: new ShareTick('Peak', 100, '100', 'since the server started', new Mark('warn', 'Limit reached')));
        $crawler = new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('connections', 'Connections', [new DetailZone([$bar])])]))));
        $drawn = $crawler->filter('#jm-detail-connections .jm-dbar');

        static::assertSame(
            [['jm-dbar__part jm-dbar__part--used', '0', '120'], ['jm-dbar__part jm-dbar__part--free', '120', '280'], ['jm-dbar__tick', '397', '3']],
            $drawn->filter('svg.jm-dbar__bar > rect')->each(static fn(Crawler $rect): array => [$rect->attr('class'), $rect->attr('x'), $rect->attr('width')]),
        );
        static::assertSame(
            [['Open', '30', null, 'Open 30'], ['Peak', '100', 'since the server started', 'Peak 100 Limit reached'], ['Limit', '100', 'max_connections', 'Limit 100']],
            $drawn->filter('ul.jm-dbar__legend > li.jm-dbar__share')->each(static fn(Crawler $share): array => [$share->attr('data-jm-figure'), $share->attr('data-jm-value'), $share->attr('title'), $share->text()]),
        );
        static::assertSame(['jm-tag jm-tag--warn'], $drawn->filter('li[data-jm-figure="Peak"] > span.jm-tag')->each(static fn(Crawler $tag): string => (string) $tag->attr('class')));
        static::assertSame(
            ['jm-dbar__part jm-dbar__part--used', 'jm-dbar__tick', 'jm-dbar__part jm-dbar__part--free'],
            $drawn->filter('li.jm-dbar__share > svg.jm-dbar__swatch[aria-hidden="true"] > rect')->each(static fn(Crawler $rect): string => (string) $rect->attr('class')),
            'a tick has a shape of its own in the legend',
        );

        $last = new ShareBar('Statements', [new SharePart('used', 'Reads', 9, '9'), new SharePart('spare', 'Writes', 1, '1')], 'info', tick: new ShareTick('Peak', 0, '0'));
        $crawler = new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('queries', 'Queries', [new DetailZone([$last])])]))));

        static::assertCount(0, $crawler->filter('svg.jm-dbar__bar > rect.jm-dbar__tick'), 'a tick that counts none is not drawn');
        static::assertSame(['Reads', 'Writes', 'Peak'], $crawler->filter('li.jm-dbar__share')->each(static fn(Crawler $share): string => (string) $share->attr('data-jm-figure')), 'and is named last where nothing is free');
    }

    public function testWhatAFigureIsMadeOfIsWrittenBesideItsValueAndLeftOutOfIt(): void
    {
        $list = new FigureList([
            new Figure('Table lock waits', '12.5 %', 'over the last 60 s', new Mark('warn', 'Lock contention'), detail: '25 / 200'),
            new Figure('Slow queries', '0'),
        ]);
        $crawler = new Crawler($this->screen(Block::detailRow(new DetailRow([new DetailCard('queries', 'Queries', [new DetailZone([$list])])]))));
        $figure = $crawler->filter('#jm-detail-queries [data-jm-figure="Table lock waits"]');

        static::assertSame(['12.5 %', '12.5 % 25 / 200 Lock contention'], [$figure->attr('data-jm-value'), $figure->filter('dd.jm-dlist__value')->text()]);
        static::assertSame(['25 / 200'], $figure->filter('dd > span.jm-dlist__detail')->each(static fn(Crawler $detail): string => $detail->text()));
        static::assertCount(0, $crawler->filter('[data-jm-figure="Slow queries"] .jm-dlist__detail'));
    }

    public function testWithoutACheckOfTheComponentTheCardSaysThatNoProblemIsDetectedAndThatItCanBeWrong(): void
    {
        $crawler = new Crawler($this->screen(Block::componentChecks([])));
        $card = $crawler->filter('.jm-screen > section.jm-cchecks[aria-label="Checks"] > div.jm-card');

        static::assertCount(1, $card);
        static::assertCount(0, $crawler->filter('details, summary, [data-jm-check], [data-jm-severity], .jm-tag'), 'nothing to fold, and no check to count');
        static::assertSame('Checks', $card->filter('#jm-checks > h2.jm-card__title')->text());
        static::assertSame(['No problem detected'], $card->filter('li.jm-ccheck .jm-ccheck__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $card->filter('li.jm-ccheck > .jm-card__dot--ok[aria-hidden="true"] svg'), 'the title says what the dot shows');
        static::assertSame(['JMonitor only judges what it reads, and it can be wrong.'], $card->filter('li.jm-ccheck p.jm-ccheck__text')->each(static fn(Crawler $text): string => $text->text()));
    }

    public function testWhileAValueIsStillReadTheCardOfTheChecksDoesNotSayThatNoProblemIsDetected(): void
    {
        $crawler = new Crawler($this->screen(Block::componentChecks([])->withReading()));
        $card = $crawler->filter('.jm-screen > section.jm-cchecks > div.jm-card');

        static::assertSame('Checks', $card->filter('#jm-checks > h2.jm-card__title')->text());
        static::assertSame(['Some values are still being read.'], $card->filter('.jm-card__body > p.jm-ccheck__text')->each(static fn(Crawler $text): string => $text->text()));
        static::assertCount(0, $crawler->filter('.jm-ccheck, .jm-card__dot, ul'));
        static::assertStringNotContainsString('No problem detected', $crawler->text());
    }

    public function testTheFoldedChecksCountOnlyTheSeveritiesTheyHold(): void
    {
        $crawler = new Crawler($this->screen(Block::componentChecks([
            new ComponentCheck('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', ''),
            new ComponentCheck('php.opcache_hit_rate', 'Warning', 'warn', 'The OPcache hit rate is 80 %', ''),
        ])));

        static::assertSame(['2 warnings'], $crawler->filter('.jm-cchecks summary .jm-tag')->each(static fn(Crawler $tag): string => $tag->text()));
    }

    public function testACheckOfTheComponentIsAFoldingCardWithItsWordItsTitleItsIdThenItsCauseAndItsExplanation(): void
    {
        $refused = 'An exception occurred in the driver: SQLSTATE[HY000] [2002] Connection refused';
        $why = 'The application reaches this server through the same connection. Fix the cause given, then refresh.';
        $html = $this->screen(Block::componentChecks([
            new ComponentCheck('mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', $why, $refused, 'read 2 min ago'),
            new ComponentCheck('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', 'Once full, OPcache caches no new script.'),
            new ComponentCheck('redis.hit_rate', 'Info', 'info', 'The hit rate is 61.2 % over the last 14 s', ''),
        ]));
        $crawler = new Crawler($html);
        $card = $crawler->filter('.jm-screen > section.jm-cchecks[aria-label="Checks"] > details.jm-card.jm-fold[data-jm-fold="checks"][open]');
        $list = $card->filter('ul.jm-card__list');
        $cards = $list->children();
        $parts = static fn(Crawler $element): array => $element->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text());

        static::assertCount(1, $card);
        static::assertSame(
            ['h2.jm-card__title Checks', 'span.jm-tag jm-tag--bad 1 critical', 'span.jm-tag jm-tag--warn 1 warning', 'span.jm-tag jm-tag--info 1 info'],
            $parts($card->filter('summary.jm-card__head#jm-checks')),
            'folded, the card still counts its checks by severity',
        );
        static::assertSame(['li', 'li', 'li'], $cards->each(static fn(Crawler $card): string => $card->nodeName()));
        static::assertSame(
            ['jm-ccheck jm-ccheck--bad', 'jm-ccheck jm-ccheck--warn', 'jm-ccheck jm-ccheck--info'],
            $cards->each(static fn(Crawler $card): string => (string) $card->attr('class')),
        );
        static::assertSame(
            [['mysql.failed', 'bad'], ['php.opcache_memory', 'warn'], ['redis.hit_rate', 'info']],
            $cards->each(static fn(Crawler $card): array => [$card->attr('data-jm-check'), $card->attr('data-jm-severity')]),
        );
        static::assertSame(
            ['jm-card__dot jm-card__dot--bad', 'jm-card__dot jm-card__dot--warn', 'jm-card__dot jm-card__dot--info'],
            $cards->each(static fn(Crawler $card): string => (string) $card->children()->eq(0)->attr('class')),
            'an Info check has an icon of its own',
        );
        static::assertSame(
            ['p.jm-ccheck__head Critical MySQL cannot be reached mysql.failed read 2 min ago', 'p.jm-ccheck__cause ' . $refused, 'p.jm-ccheck__text ' . $why],
            $parts($cards->eq(0)->filter('.jm-ccheck__body')),
        );
        static::assertSame(
            ['strong.jm-ccheck__title Critical MySQL cannot be reached', 'code.jm-ccheck__id mysql.failed', 'span.jm-ccheck__age read 2 min ago'],
            $parts($cards->eq(0)->filter('.jm-ccheck__head')),
        );
        static::assertSame(
            ['p.jm-ccheck__head Warning OPcache memory is 92.4 % full php.opcache_memory', 'p.jm-ccheck__text Once full, OPcache caches no new script.'],
            $parts($cards->eq(1)->filter('.jm-ccheck__body')),
            'neither cause nor age unless given',
        );
        static::assertSame(['strong.jm-ccheck__title Warning OPcache memory is 92.4 % full', 'code.jm-ccheck__id php.opcache_memory'], $parts($cards->eq(1)->filter('.jm-ccheck__head')));
        static::assertSame(['p.jm-ccheck__head Info The hit rate is 61.2 % over the last 14 s redis.hit_rate'], $parts($cards->eq(2)->filter('.jm-ccheck__body')), 'no line for an explanation that says nothing');
        static::assertSame(['Critical', 'Warning', 'Info'], $cards->filter('.jm-ccheck__title > .jm-visually-hidden')->each(static fn(Crawler $word): string => trim($word->text())), 'a tone is never told by its colour alone');
        static::assertSame(['true', 'true', 'true'], $cards->filter('.jm-card__dot')->each(static fn(Crawler $dot): string => (string) $dot->attr('aria-hidden')));
        static::assertCount(0, $list->filter('a, [id], [title], .jm-mark, .jm-tag, h2'));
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

    public function testABoxBeingReadOnlySaysReadingAndItsRowMarksItself(): void
    {
        $crawler = new Crawler($this->screen(Block::figureBoxes([FigureBox::beingRead('More figures')])));
        $box = $crawler->filter('.jm-screen > div.jm-fboxes > div.jm-fboxes__row > section');

        static::assertSame(['jm-tile jm-fbox', 'More figures'], [$box->attr('class'), $box->attr('aria-label')]);
        static::assertSame(['p.jm-fbox__reading Reading…'], $box->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertCount(0, $crawler->filter('h2'), 'a box being read has no visible title');
        static::assertSame('', $crawler->filter('.jm-fboxes')->attr('data-jm-reading'));
        static::assertSame('', $crawler->filter('.jm-screen')->attr('data-jm-reading'));
    }

    public function testTheHeadOfAComponentIsTheOnlyTitleOfItsPage(): void
    {
        $head = Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'ok', 'MySQL 8.4.3'));
        $notice = Block::notice(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown.'));
        $nav = Block::instances(new InstanceNav([new InstanceNavRow('Databases', [new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], true), new InstanceNavItem('reports', 'stack/mysql', ['connection' => 'reports'])])]));
        $boxes = Block::figureBoxes([FigureBox::beingRead('More figures')]);
        $table = Block::table(new Table('mysql-slow-queries', 'Slowest queries', [new Column('query', 'Query', false)], [new Row('k1', ['query' => new Cell('SELECT 1', kind: 'sql')])]));
        $page = fn(Block ...$blocks): Crawler => new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('mysql'), array_values($blocks), null, '', '', []), 'path' => 'stack/mysql']));

        foreach ([
            'alone' => $page($head, $boxes, $table),
            'before the selector' => $page($head, $nav, $boxes),
            'before the notice of the cache' => $page($head, $notice, $boxes),
            'before both' => $page($head, $nav, $notice, $boxes, $table),
            'reading' => $page($head->withReading(), $boxes),
        ] as $case => $crawler) {
            static::assertSame(['h1.jm-chead__name MySQL · main'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()), $case);
            static::assertSame('jm-chead', $crawler->filter('.jm-screen > :not(template)')->first()->attr('class'), $case);
            static::assertCount(0, $crawler->filter('.jm-heading, .jm-heading__title, .jm-heading__text, .jm-visually-hidden'), $case);
            static::assertStringNotContainsString('Stub heading', $crawler->filter('.jm-screen')->text(), $case);
            static::assertCount(0, $crawler->filter('.jm-chead h2'), $case);
        }

        foreach ([
            'after boxes' => $page($boxes, $head),
            'after a table' => $page($table, $head),
            'after a state' => $page(Block::unavailable(Block::TABLE, BlockState::Error), $head),
        ] as $case => $crawler) {
            static::assertSame(['h1.jm-heading__title Mysql'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()), $case);
            static::assertSame(['MySQL · main'], $crawler->filter('.jm-chead h2.jm-chead__name')->each(static fn(Crawler $h2): string => $h2->text()), $case);
        }

        foreach ([
            'a notice alone' => $page($notice),
            'the selector and a notice' => $page(Block::notice(new Notice('warn', 'No connection named "x" is read')), $nav),
            'a head that is not ready' => $page(Block::unavailable(Block::COMPONENT_HEAD, BlockState::Error)),
        ] as $case => $crawler) {
            static::assertSame(['h1.jm-heading__title Mysql'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()), $case);
            static::assertCount(0, $crawler->filter('.jm-chead'), $case);
        }
    }

    public function testATableSaysItsHintOnHoverOfItsTitle(): void
    {
        $rows = [new Row('k1', ['query' => new Cell('SELECT 1', kind: 'sql')])];
        $table = static fn(?string $hint): Table => new Table('slow', 'Slowest queries', [new Column('query', 'Query', false)], $rows, noun: 'query', pluralNoun: 'queries', hint: $hint);
        $render = fn(Table $shown): string => $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$shown])), 'block' => Block::table($shown)]);
        $hinted = new Crawler($render($table(self::HOSTILE)));

        static::assertSame(['Slowest queries', self::HOSTILE], [$hinted->filter('h2.jm-panel__title')->text(), $hinted->filter('h2.jm-panel__title')->attr('title')]);
        static::assertStringNotContainsString('<b>', $render($table(self::HOSTILE)));
        static::assertSame(['div.jm-card__head jm-panel__header', 'div.jm-table-wrap'], $hinted->filter('section.jm-panel')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertStringContainsString('<h2 class="jm-card__title jm-panel__title" id="jm-slow-title">Slowest queries</h2>', $render($table(null)), 'a table without a hint is rendered as before');
    }

    public function testATableOfOlderValuesSaysItsAgeBesideItsTitleAndItsReasonOnHoverAndToAScreenReader(): void
    {
        $rows = [new Row('k1', ['query' => new Cell('SELECT 1', kind: 'sql')])];
        $table = new Table('slow', 'Slowest queries', [new Column('query', 'Query', false)], $rows, noun: 'query', pluralNoun: 'queries', hint: 'the slowest on average');
        $render = fn(Table $shown): string => $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$shown])), 'block' => Block::table($shown)]);
        $header = fn(Table $shown): array => (new Crawler($render($shown)))->filter('section.jm-panel > .jm-panel__header')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text());
        $reason = 'Could not be read again: Access denied. (next try in 30 s)';

        static::assertSame(['h2.jm-card__title jm-panel__title Slowest queries'], $header($table));
        static::assertSame(['h2.jm-card__title jm-panel__title Slowest queries', 'span.jm-tag jm-panel__age read 2 min ago'], $header($table->withAge(new BoxAge('read 2 min ago'))));
        static::assertSame(
            ['h2.jm-card__title jm-panel__title Slowest queries', 'span.jm-tag jm-panel__age jm-tag--warn read 12 min ago', 'span.jm-visually-hidden ' . $reason],
            $header($table->withAge(new BoxAge('read 12 min ago', 'warn', $reason))),
        );

        $aged = new Crawler($render($table->withAge(new BoxAge('read 12 min ago', 'warn', self::HOSTILE))));
        static::assertSame([self::HOSTILE, 'the slowest on average'], [$aged->filter('.jm-panel__age')->attr('title'), $aged->filter('h2')->attr('title')]);
        static::assertSame('jm-slow-title', $aged->filter('section.jm-panel')->attr('aria-labelledby'), 'the age is not part of the name of the table');
        static::assertStringNotContainsString('<b>', $render($table->withAge(new BoxAge(self::HOSTILE, 'warn', self::HOSTILE))));
        static::assertNull((new Crawler($render($table->withAge(new BoxAge('read 2 min ago')))))->filter('.jm-panel__age')->attr('title'));

        $plain = static fn(?BoxAge $age): Table => new Table('routes', 'Routes', [new Column('query', 'Query', false)], $rows, 2, 'route', age: $age);
        static::assertStringNotContainsString('jm-panel__age', $render($plain(null)), 'a table without an age writes nothing of it');
        static::assertSame(
            ['h2.jm-card__title jm-panel__title', 'span.jm-tag jm-panel__age'],
            (new Crawler($render($plain(new BoxAge('read 2 min ago')))))->filter('.jm-panel__header')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')),
            'the age follows the title',
        );

        $section = new Section('commands', 'Commands', [Block::table($table->withAge(new BoxAge('read 2 min ago')))], 'count', 'desc', ['count' => 'desc']);
        static::assertCount(0, (new Crawler($this->composed(Block::section($section))))->filter('.jm-panel__age'), 'in a section, whose title is not the one of the table, the age is not written');
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfTheBlocksOfADetail(): void
    {
        $blocks = [
            'head' => ['jm-chead', Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'bad', 'MySQL 8.4.3', ['read 2 min ago'], readAt: 1800000000, address: 'db.internal:3306'))],
            'head never read' => ['jm-chead', Block::componentHead(new ComponentHead('redis', 'Redis', 'unknown', reading: true))->withReading()],
            'checks' => ['jm-cchecks', Block::componentChecks([
                new ComponentCheck('mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', 'Fix the cause given.', 'Connection refused', 'read 2 min ago'),
                new ComponentCheck('redis.hit_rate', 'Info', 'info', 'The hit rate is 61.2 %', ''),
            ])],
            'cards' => ['jm-drow', Block::detailRow(new DetailRow([
                new DetailColumn([new DetailCard('version', 'PHP version', [new DetailZone([new BigValue('Version', '8.4.23', 'a note')])], badges: [new ValueBadge('Active support', 'ok', 'until 2026')])]),
                new DetailCard('config', 'Config', [new DetailZone([new FigureList([new Figure('memory_limit', '128 MB', 'a hint', new Mark('warn', 'Warning'), setting: true, badge: 'warn')], 'Config', true)])], bounded: true),
                new DetailCard('inventory', 'Files', tabs: [new DetailTab('INI files', [new NameList(['php.ini'], true)], 1), new DetailTab('Extensions', [new NameList(['apcu'], inline: true)])], age: new BoxAge('read 2 min ago', 'warn', 'It did not answer.')),
                new DetailCard('opcache', 'OPcache', [new DetailZone([new Gauge('Memory', '92 %', 92.4, 'warn', 'Almost full', '88 MB / 95 MB', 'a hint')], 2), new DetailZone([new Gauge('Hit rate', Tile::NO_VALUE, null, 'info', hint: 'later')])]),
            ]))],
            'boxes' => ['jm-fboxes', Block::figureBoxes([FigureBox::beingRead('More figures')])],
            'heading' => ['jm-dheading', Block::heading(new Heading('responses', 'Responses', new Mark('bad', 'Critical')))],
            'plots' => ['jm-drow', Block::detailRow(new DetailRow([
                new DetailCard('shares', 'Responses', [new DetailZone([new ShareList('Responses by status', [new ShareLine('5xx', '5xx', 2, '2', 2.0, '2 %', 'bad', 'Server error')])])], untitled: true),
                new DetailCard('donut', 'Queries', [new DetailZone([new Donut('Queries', '12', 'queries', [new ShareLine('select', 'SELECT', 12, '12', 100.0, '100 %', hint: 'a hint')], [new Figure('Peak', '9 / min', 'a hint')])])], untitled: true),
                new DetailCard('plot', 'Responses per minute', [new DetailZone([self::statusPlot(['3xx'])])], weight: 2),
                new DetailCard('histogram', 'Distribution', [new DetailZone([new Histogram('Requests by response time', [new HistogramBar('10 ms', 3, '3', ['median']), new HistogramBar('more', 1, '1')], 0, 'slow', 'a note')])]),
            ]))],
        ];
        $names = ['card', 'placed', 'part', 'items', 'item', 'tab', 'zone', 'badge', 'id', 'head', 'heading', 'check', 'checks', 'box', 'boxes', 'row', 'rows', 'head_at', 'head_reached', 'figure', 'name', 'note', 'drawn', 'tone', 'age', 'block', 'section', 'page_title', 'opening', 'lead_titles', 'screens', 'path', 'reading', 'hint', 'mark', 'share', 'title', 'version', 'notes', 'figures', 'names', 'class'];
        $globals = ['a string', ['stack'], new \ArrayObject(['id' => 'x', 'name' => 'x', 'verdict' => 'bad', 'version' => 'x', 'notes' => ['x'], 'reading' => true, 'readAt' => 1, 'word' => 'x', 'tone' => 'bad', 'title' => 'x', 'explanation' => 'x', 'cause' => 'x', 'age' => 'x', 'figures' => [], 'names' => ['x'], 'hint' => 'x', 'label' => 'x', 'value' => 'x', 'mark' => null, 'share' => 50.0, 'setting' => true, 'muted' => true, 'missing' => true, 'empty' => false, 'text' => 'x', 'reason' => 'x', 'content' => null]), new \stdClass(), true, false, null];

        foreach ($blocks as $case => [$class, $block]) {
            $context = ['page' => new Page(new StubBlockScreen('stack'), [$block], null, '', '', []), 'path' => 'stack'];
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
            Block::componentHead(new ComponentHead($h, $h, $h, $h, [$h], true, 1800000000, $h)),
            Block::componentChecks([new ComponentCheck($h, $h, 'bad', $h, $h, $h, $h)]),
            Block::figureBoxes([FigureBox::beingRead($h)]),
        );
        $crawler = new Crawler($html);

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('"x', $html);
        static::assertSame(14, substr_count($html, '&lt;b&gt;&amp;&quot;x'));
        static::assertSame([$h, $h], [$crawler->filter('.jm-chead')->attr('data-jm-component'), $crawler->filter('.jm-chead')->attr('data-jm-verdict')]);
        static::assertSame([$h, 'bad'], [$crawler->filter('.jm-ccheck')->attr('data-jm-check'), $crawler->filter('.jm-ccheck')->attr('data-jm-severity')]);
        static::assertSame([$h], $crawler->filter('.jm-fbox')->each(static fn(Crawler $box): ?string => $box->attr('aria-label')));
        static::assertStringNotContainsString(' style=', $html);
    }

    public function testAFigureCutKeepsItsLabelWholeAndItsValueOnOneLineWholeOnHover(): void
    {
        $address = str_repeat('redis-', 12) . 'host:40502';
        $crawler = new Crawler($this->mapScreen(['stack'], Block::detailRow(new DetailRow([new DetailCard('information', 'Redis information', [new DetailZone([new FigureList([new Figure('Address', $address, cut: true), new Figure('Port', '40502')])])])]))));
        $figures = $crawler->filter('.jm-dlist__figure');

        static::assertSame(['jm-dlist__figure jm-dlist__figure--cut', 'jm-dlist__figure'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertSame([$address, null], $figures->filter('.jm-dlist__value')->each(static fn(Crawler $value): ?string => $value->attr('title')));
    }

    public function testAPathBreaksAfterASlashAndKeepsItsLabelWhole(): void
    {
        $html = $this->mapScreen(['stack'], Block::detailRow(new DetailRow([new DetailCard('config', 'Config', [new DetailZone([new FigureList([
            new Figure('access_log', '/var/log/<nginx>/access.log', setting: true, path: true),
            new Figure('user', 'www-data', setting: true),
        ])])])])));
        $figures = (new Crawler($html))->filter('.jm-dlist__figure');

        static::assertSame(['jm-dlist__figure jm-dlist__figure--path', 'jm-dlist__figure'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertStringContainsString('<dd class="jm-dlist__value">/<wbr>var/<wbr>log/<wbr>&lt;nginx&gt;/<wbr>access.log</dd>', $html);
        static::assertSame('/var/log/<nginx>/access.log', $figures->first()->attr('data-jm-value'));
    }

    private static function part(string $id, string $title, int $rows): Block
    {
        $table = new Table($id === 'cache' ? 'pools' : 'hosts', 'Rows', [new Column('name', 'Name', false, 'name'), new Column('reads', 'Reads', sort: 'reads')], array_map(
            static fn(int $i): Row => new Row('k' . $i, ['name' => new Cell('row ' . $i, kind: 'code'), 'reads' => new Cell((string) $i)]),
            $rows === 0 ? [] : range(1, $rows),
        ), titled: false);

        return Block::section(new Section($id, $title, $rows === 0 ? [] : [Block::table($table)], 'reads', 'desc', ['reads' => 'desc', 'name' => 'asc', 'problems' => 'desc']));
    }

    private static function slimTable(): Table
    {
        return new Table('routes', 'Routes', [
            new Column('route', 'Route', false, 'route'),
            new Column('problems', 'Problems', false),
        ], [
            new Row('k1', ['route' => Cell::route('GET app_checkout'), 'problems' => Cell::tags([new Tag('12 × 5xx', 'bad', 'exceptions'), new Tag('N+1', 'warn', 'queries')])]),
            new Row('k2', ['route' => Cell::route('GET (unmatched)', definition: 'Requests that matched no route.'), 'problems' => Cell::tags([])]),
        ], 3, 'route', titled: false);
    }

    private static function repeatedTable(): Table
    {
        return new Table('nplus1', 'Repeated queries', [
            new Column('query', 'Query', false),
            new Column('calls', 'Calls'),
        ], [
            new Row('q1', ['query' => new Cell('SELECT * FROM food WHERE id = ?', kind: 'sql'), 'calls' => new Cell('4')]),
        ], 2, 'query', 'queries');
    }

    /** @param list<Tag> $tags */
    private static function taggedTable(array $tags): Table
    {
        return new Table('stubs', 'Stubs', [new Column('name', 'Name', false), new Column('problems', 'Problems', false)], [
            new Row('k1', ['name' => new Cell('a'), 'problems' => Cell::tags($tags)]),
        ]);
    }

    /** @param list<Block> $blocks */
    private function stubPage(array $blocks, ?Period $period = Period::OneHour): string
    {
        $page = new Page(new StubScreen(), $blocks, $period, $period === null ? '' : 'count', $period === null ? '' : 'desc', $period === null ? [] : (new StubScreen())->sorts());

        return $this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'screens' => ['stub', 'exceptions']]);
    }

    /** @param list<string> $screens */
    private function mapScreen(array $screens, Block ...$blocks): string
    {
        return $this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('overview'), $blocks, Period::OneHour, '', '', []), 'path' => 'overview', 'screens' => $screens]);
    }

    private function cells(Column $column, Cell ...$cells): string
    {
        $table = new Table('stubs', 'Stubs', [new Column('name', 'Name', false), $column], array_map(
            static fn(int $i, Cell $cell): Row => new Row('k' . $i, ['name' => new Cell('row ' . $i), $column->id => $cell]),
            array_keys($cells),
            $cells,
        ));

        return $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);
    }

    /** @param list<string> $hidden */
    private static function statusPlot(array $hidden): Plot
    {
        return new Plot('responses', 'Responses', Plot::BARS, [
            new PlotSeries('2xx', '2xx', [8, 0], hint: 'Success'),
            new PlotSeries('3xx', '3xx', [4, 4], hidden: \in_array('3xx', $hidden, true)),
            new PlotSeries('5xx', '5xx', [2, 1]),
        ], 1800000000, 60, parameter: 'hide');
    }

    private function composed(Block ...$blocks): string
    {
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('commands')]);

        return $this->render('_screen.html.twig', ['page' => new Page($screen, $blocks, Period::OneHour, '', '', []), 'path' => 'background']);
    }

    private function sectionPage(SectionInterface $section, ScreenView $view, string $sort, string $direction): Page
    {
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', [$section]);
        $block = Block::section(new Section($section->id(), $section->title(), array_map(Block::table(...), $view->tables), $sort, $direction, $section->sorts()));

        return new Page($screen, [$block], Period::OneHour, '', '', []);
    }

    private function screen(Block ...$blocks): string
    {
        return $this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('stack'), $blocks, null, '', '', []), 'path' => 'stack']);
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

        return $twig->render('@Jmonitor/dashboard/' . $template, $context + ['urls' => new FakeHostUrls(), 'standalone' => false, 'host_header' => false, 'actions' => [], 'token' => null, 'screens' => ['stack'], 'modals' => [], 'in_modal' => false, 'under_modal' => false, 'hosts_modal' => false, 'detail' => null, 'detail_path' => null, 'modal' => null, 'tv' => false, 'period_off' => false, 'as_page' => false, 'tabs_zone' => false, 'tabs' => null, 'pin' => null]);
    }

    private function page(ScreenView $view): Page
    {
        return new Page(new StubScreen(), $this->blocks($view), Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
    }

    /** @return list<Block> */
    private function blocks(ScreenView $view): array
    {
        return array_map(Block::table(...), $view->tables);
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
