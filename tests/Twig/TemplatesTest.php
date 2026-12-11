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
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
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
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\CardRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Cards;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentPill;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTile;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTiles;
use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Drawer;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNav;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNav;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\TallyFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\ServerCard;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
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
        $view = new ScreenView([$table], tiles: [new Tile('<b>', '<b>', self::HOSTILE_SQL, series: [1, 2])]);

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

    public function testABlockThatIsNotReadyShowsItsPanelNextToTheOthers(): void
    {
        $page = new Page(new StubBlockScreen(), [
            Block::tiles([new Tile('Hits', '12')]),
            Block::unavailable(Block::TABLE, BlockState::Empty, '<b>', '<b>'),
        ], null, '', '', []);

        $html = $this->render('_screen.html.twig', ['page' => $page]);

        static::assertStringContainsString('<div class="jm-screen" data-jm-state="mixed">', $html);
        static::assertStringContainsString('<p class="jm-tile__value">12</p>', $html);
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
        $page = new Page($screen, [Block::tiles([new Tile('Hits', '12')])->withReading()], Period::SixHours, 'count', 'asc', $screen->sorts());

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'messages']);

        static::assertStringContainsString('<p class="jm-rest"><a data-jm-rest href="/host/page/messages?menu=3&amp;period=6h&amp;sort=count&amp;dir=asc&amp;rest=1">Load the rest</a></p>', $html);
    }

    public function testTheLinkToTheRestOfAScreenWithoutPeriodOnlyAsksForTheRest(): void
    {
        $page = new Page(new StubBlockScreen('stack'), [Block::tiles([new Tile('Hits', '12')])->withReading()], null, '', '', []);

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
        $pills = '<span class="jm-nav__badges">'
            . '<span class="jm-nav__badge jm-nav__badge--bad" title="1 critical">1<span class="jm-visually-hidden"> critical</span></span>'
            . ' <span class="jm-nav__badge jm-nav__badge--warn" title="2 warnings">2<span class="jm-visually-hidden"> warnings</span></span>'
            . '</span>';

        foreach (['page.html.twig' => '.jm-toolbar [data-jm-slot="alerts"]', '_screen.html.twig' => 'template[data-jm-slot-content="alerts"]'] as $template => $slot) {
            $html = $this->render($template, $context);
            $alerts = (new Crawler($html))->filter($slot);

            static::assertStringContainsString($pills, $html, $template);
            static::assertSame('Raised checks: 1 critical 2 warnings', $alerts->filter('button#jm-raised-toggle')->text(), $template);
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

            foreach (['a string', new \ArrayObject(['alerts' => [], 'pills' => [], 'tone' => 'bad', 'count' => 9, 'words' => 'x', 'mention' => 'x']), new \stdClass(), true, null] as $global) {
                static::assertSame($html, $this->render($template, $context, array_fill_keys(['alert', 'alerts', 'badge', 'pill', 'words', 'root', 'target', 'period_query'], $global)), $template);
            }
        }
    }

    public function testAnAlertOfAScreenThatIsNotAvailableIsNotALink(): void
    {
        $context = self::alertsContext([new Alert('requests.slow', 'warn', '4 slow requests', 'Requests', 'requests')], []);
        $alerts = (new Crawler($this->render('page.html.twig', ['screens' => ['stack'], 'modals' => []] + $context)))->filter('.jm-toolbar .jm-raised__item');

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
        $link = (new Crawler($html))->filter('.jm-toolbar a.jm-raised__item');

        static::assertSame('Critical ' . $h . ' ' . $h, $link->text());
        static::assertSame($h, $link->attr('data-jm-alert'));
        static::assertSame('/host/page/requests?menu=3&period=1h&%3Cb%3E%26%22x=%3Cb%3E%26%22x#' . $h, $link->attr('href'));
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
    }

    public function testTheDrawerHoldsTheChoiceOfTheAvatarsTheVersionsAndTheConfiguration(): void
    {
        $drawer = new Drawer(
            [
                new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0', mark: new Mark('ok', 'Up to date')),
                new CardSetting('jmonitor/collector', 'v2.6.0', mark: new Mark('warn', '2.7.0 available'), link: 'https://github.com/jmonitor/collector/releases/tag/v2.7.0'),
            ],
            [new CardSetting('Storage', 'default', 'jmonitor.storage.connection')],
        );
        $context = ['page' => new Page(new StubBlockScreen(), [], Period::OneHour, '', '', [], drawer: $drawer), 'path' => '', 'periods' => Period::cases(), 'standalone' => true];
        $html = $this->render('page.html.twig', $context);
        $toolbar = (new Crawler($html))->filter('.jm-toolbar');
        $panel = $toolbar->filter('[popover]#jm-drawer');

        static::assertSame('jm-drawer', $toolbar->filter('button#jm-drawer-toggle')->attr('popovertarget'));
        static::assertGreaterThan(strpos($html, 'data-jm-live-toggle'), strpos($html, 'id="jm-drawer-toggle"'), 'the button closes the toolbar');
        static::assertSame('Versions and configuration', $toolbar->filter('#jm-drawer-toggle')->attr('aria-label'));
        static::assertSame(['Display', 'Versions', 'Configuration'], $panel->filter('h3')->each(static fn(Crawler $h3): string => $h3->text()));
        static::assertNotNull($panel->filter('[data-jm-display]')->attr('hidden'), 'the choice is only offered by the script');
        static::assertSame([['initials', true], ['gravatar', false]], $panel->filter('input[data-jm-avatars]')->each(static fn(Crawler $input): array => [$input->attr('value'), $input->attr('checked') !== null]));
        static::assertSame(['span', 'a'], $panel->filter('.jm-drawer__mark')->each(static fn(Crawler $mark): string => $mark->nodeName()));
        static::assertSame(['https://github.com/jmonitor/collector/releases/tag/v2.7.0', 'noreferrer'], [$panel->filter('a.jm-drawer__mark')->attr('href'), $panel->filter('a.jm-drawer__mark')->attr('rel')]);
        static::assertSame('Storage jmonitor.storage.connection default', $panel->filter('[data-jm-setting="Storage"]')->text());

        $refreshed = (new Crawler($this->render('_screen.html.twig', $context)))->filter('template[data-jm-slot-content="drawer"]');

        static::assertSame(trim($panel->filter('[data-jm-slot="drawer"]')->html()), trim($refreshed->html()), 'a refresh that changes nothing leaves the drawer as it is');

        foreach (['a string', new \ArrayObject(['versions' => [], 'settings' => []]), new \stdClass(), true, null] as $global) {
            static::assertSame($html, $this->render('page.html.twig', $context, array_fill_keys(['drawer', 'version', 'setting', 'mark'], $global)));
        }
    }

    public function testWithoutDrawerTheToolbarHasNoButtonForIt(): void
    {
        $context = ['page' => new Page(new StubBlockScreen(), [], Period::OneHour, '', '', []), 'path' => '', 'periods' => Period::cases(), 'standalone' => true];

        static::assertStringNotContainsString('jm-drawer', $this->render('page.html.twig', $context));
        static::assertStringNotContainsString('jm-drawer', $this->render('_screen.html.twig', $context));
    }

    public function testTheTextsOfTheDrawerAreEscaped(): void
    {
        $h = self::HOSTILE;
        $drawer = new Drawer([new CardSetting($h, $h, $h, new Mark('warn', $h), $h)], [new CardSetting($h, $h, $h)]);
        $html = $this->render('page.html.twig', ['page' => new Page(new StubBlockScreen(), [], Period::OneHour, '', '', [], drawer: $drawer), 'path' => '', 'periods' => Period::cases()]);

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        static::assertSame($h, (new Crawler($html))->filter('[data-jm-setting]')->attr('data-jm-setting'));
    }

    public function testAUserShowsItsAvatarBeforeItsNameInATableAndInADigest(): void
    {
        $user = Cell::user('alice@example.com');
        $avatar = '<span class="jm-avatar jm-avatar--' . $user->data['tint'] . '" aria-hidden="true" data-jm-gravatar="' . hash('sha256', 'alice@example.com') . '">A</span>alice@example.com';
        $table = new Table('users', 'Users', [new Column('user', 'User', false)], [new Row('h1', ['user' => $user]), new Row('h2', ['user' => Cell::user('bob')])]);
        $html = $this->render('block/table.html.twig', ['page' => $this->page(new ScreenView([$table])), 'block' => Block::table($table)]);

        static::assertStringContainsString($avatar, $html);
        static::assertStringContainsString('aria-hidden="true">B</span>bob', $html, 'a name that is not an email address keeps its initial alone');

        $digest = new Digest('users', 'Users', 'ok', [[new DigestFigure('Users', '1')]], [DigestLine::valued($user, '3', 'requests')]);
        $html = $this->render('block/digests.html.twig', ['page' => $this->page(new ScreenView()), 'block' => Block::digests([$digest])]);

        static::assertStringContainsString($avatar, $html);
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

    public function testTheHeaderHoldsNoMenuAndTheRefreshedPartNoBadgeOfIt(): void
    {
        $context = ['page' => new Page(new StubBlockScreen(), [], Period::OneHour, '', '', []), 'path' => 'probe', 'periods' => Period::cases()];

        foreach ([false, true] as $standalone) {
            $html = $this->render('page.html.twig', $context + ['standalone' => $standalone]);

            static::assertStringNotContainsString('jm-nav', $html);
            static::assertSame(['alerts', 'subnav'], array_values(array_unique((new Crawler($html))->filter('[data-jm-slot], [data-jm-slot-content]')->each(static fn(Crawler $slot): string => (string) ($slot->attr('data-jm-slot') ?? $slot->attr('data-jm-slot-content'))))));
        }

        $hosted = new Crawler($this->render('page.html.twig', $context + ['host_header' => true]));

        static::assertCount(0, $hosted->filter('.jm-header__inner, .jm-toolbar'), 'the host shows the toolbar in its own header');
        static::assertSame('', $hosted->filter('.jm-header > .jm-header__screens')->html());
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

    public function testATabLabelIsEscaped(): void
    {
        $h = self::HOSTILE;
        $tabs = new SubNav($h, [new SubNavItem($h, 'probe', true, null, ['period' => $h]), new SubNavItem('Other', 'other')]);
        $page = new Page(new StubBlockScreen(), [Block::subnav($tabs)], null, '', '', []);

        $html = $this->render('_screen.html.twig', ['page' => $page, 'path' => 'probe']);
        $tab = (new Crawler($html))->filter('.jm-subnav__item')->eq(0);

        static::assertSame($h, (new Crawler($html))->filter('nav.jm-subnav')->attr('aria-label'));
        static::assertSame($h, $tab->filter('span')->eq(0)->text());
        static::assertSame('/host/page/probe?menu=3&period=%3Cb%3E%26%22x', $tab->attr('href'));
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
    }

    public function testEveryIconIsADecorativeDrawingInTheColourOfItsText(): void
    {
        $line = ['line', '0 0 24 24', '1.8', false];
        $expected = [
            'requests' => $line,
            'queries' => $line,
            'cache' => $line,
            'http' => $line,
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

    public function testACardShowsItsIconItsNameThenItsMark(): void
    {
        $html = $this->screen(Block::subnav(new SubNav('Stack', [
            new SubNavItem('All components', 'stack', true, icon: 'stack'),
            new SubNavItem('PHP', 'stack/php', false, new Mark('warn', 'Warning'), icon: 'php'),
            new SubNavItem('Memcached', 'stack/memcached', false, icon: 'memcached'),
            new SubNavItem('Requests', 'requests', false, icon: 'requests'),
            new SubNavItem('Plain', 'plain'),
        ], 'web-1')));
        $crawler = new Crawler($html);
        $items = $crawler->filter('template[data-jm-slot-content="subnav"] > nav.jm-subnav > a.jm-subnav__item');

        static::assertSame(
            [['svg', 'span'], ['svg', 'span', 'span'], ['span'], ['svg', 'span'], ['span']],
            $items->each(static fn(Crawler $item): array => $item->children()->each(static fn(Crawler $child): string => $child->nodeName())),
        );
        static::assertSame(['All components', 'PHP Warning', 'Memcached', 'Requests', 'Plain'], $items->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame(['page', null, null, null, null], $items->each(static fn(Crawler $item): ?string => $item->attr('aria-current')));
        static::assertSame('jm-mark jm-mark--warn', $items->eq(1)->children()->eq(2)->attr('class'));
        static::assertSame(['jm-icon jm-icon--line', 'jm-icon jm-icon--logo', 'jm-icon jm-icon--line'], $crawler->filter('.jm-subnav svg')->each(static fn(Crawler $svg): string => (string) $svg->attr('class')));
        static::assertSame(['nav'], $crawler->filter('template[data-jm-slot-content="subnav"]')->children()->each(static fn(Crawler $child): string => $child->nodeName()), 'the web server that answered stays in the content');
        static::assertSame('web-1', $crawler->filter('.jm-screen > p.jm-node strong')->text());
        static::assertSame(['jm-tab-stack', 'jm-tab-stack%2Fphp', 'jm-tab-stack%2Fmemcached', 'jm-tab-requests', 'jm-tab-plain'], $items->each(static fn(Crawler $item): ?string => $item->attr('id')), 'the id of a card is made of the screen it leads to');
    }

    public function testGlobalsOfTheHostNamedLikeTheVariablesOfACardChangeNothing(): void
    {
        $stack = Block::subnav(new SubNav('Stack', [
            new SubNavItem('All components', 'stack', icon: 'stack'),
            new SubNavItem('PHP', 'stack/php', true, new Mark('warn', 'Warning'), icon: 'php'),
            new SubNavItem('Memcached', 'stack/memcached'),
        ], 'web-1'));
        $context = ['page' => new Page(new StubBlockScreen('stack'), [$stack], null, '', '', []), 'path' => 'stack'];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertSame(2, substr_count($expected, '<svg class="jm-icon'));
        foreach (['a string', 'requests', 'redis', new \ArrayObject(['icon' => 'redis', 'label' => 'x', 'path' => 'x', 'current' => true, 'mark' => null, 'query' => []]), new \stdClass(), true, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['icon', 'name', 'item'], $global)), get_debug_type($global));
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
        yield 'component tiles' => [Block::componentTiles(new ComponentTiles([
            new ComponentTile($h, $h, 'bad', [new Vital($h, $h, $h), new Vital($h, Tile::NO_VALUE, $h)], [new ComponentLine($h, $h, 'bad', $h, $h)], $h, $h, [$h => $h], $h, false, 1800000000),
            new ComponentTile($h, $h, 'unknown', lines: [new ComponentLine($h, $h, 'unknown', $h)], reading: true),
        ], $h, [new AbsentComponent($h, $h)]))];
        yield 'absent components alone' => [Block::componentTiles(new ComponentTiles([], absent: [new AbsentComponent($h, $h)]))];
        yield 'component head' => [Block::componentHead(new ComponentHead($h, $h, 'bad', $h, [$h], true, 1800000000, $h))];
        yield 'component checks' => [Block::componentChecks([new ComponentCheck($h, $h, 'bad', $h, $h, $h, $h), new ComponentCheck($h, $h, 'info', $h, $h)])];
        yield 'figure boxes' => [Block::figureBoxes([FigureBox::ofFigures($h, [new Figure($h, $h, $h, $mark, 42.0, true), new Figure($h, hint: $h)], $h, new BoxAge($h, 'warn', $h)), FigureBox::ofNames($h, [$h]), FigureBox::beingRead($h)])];
        $parts = [
            new Gauge($h, $h, 42.0, 'warn', $h, $h, $h),
            new Gauge($h, Tile::NO_VALUE, null, 'info', hint: $h),
            new FigureList([new Figure($h, $h, $h, $mark, setting: true, badge: 'ok'), new Figure($h, hint: $h)], $h, true),
            new BigValue($h, $h, $h),
            new BigValue($h, $h, labelled: true, mark: $mark, hint: $h),
            new BigValue($h, Tile::NO_VALUE, labelled: true, hint: $h),
            new NameList([$h, $h], true),
            new NameList([$h], inline: true),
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
        ], bounded: true);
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
            ['jm-drow__item jm-drow__item--w2 jm-dcolumn', 'jm-card jm-dcard jm-drow__item jm-drow__item--w3 jm-dcard--bounded', 'jm-card jm-dcard jm-drow__item jm-drow__item--w1 jm-dcard--bounded'],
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

            foreach ([
                Block::subnav(new SubNav('Stack', [new SubNavItem('PHP', 'stack/php', false, $mark)])),
                Block::instances(new InstanceNav([new InstanceNavRow('Connections', [new InstanceNavItem('main', 'stack/mysql', [], mark: $mark)])])),
            ] as $block) {
                static::assertStringContainsString($expected, $this->screen($block), $block->type . ' ' . $tone);
            }
        }
    }

    public function testNeighbouringWordsAreSeparatedInTheText(): void
    {
        $warning = new Mark('warn', 'Warning');
        $crawler = new Crawler($this->screen(
            Block::subnav(new SubNav('Stack', [new SubNavItem('PHP', 'stack/php', false, $warning)])),
            Block::notice(new Notice('bad', 'The stack could not be read')),
            Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'warn', 'MySQL 8.4.3', ['read 2 min ago'], address: 'db.internal:3306')),
            Block::componentChecks([new ComponentCheck('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', 'Raise it.', null, 'read 2 min ago')]),
            Block::figureBoxes([FigureBox::ofFigures('OPcache', [new Figure('Memory', '92.4 %', mark: $warning, share: 92.4)], age: new BoxAge('read 2 min ago', 'warn', 'It did not answer.'))]),
        ));

        static::assertSame('PHP Warning', $crawler->filter('.jm-subnav__item')->text());
        static::assertSame('Error The stack could not be read', $crawler->filter('.jm-notice__title')->text());
        static::assertSame('MySQL · main MySQL 8.4.3 db.internal:3306 read 2 min ago', $crawler->filter('.jm-chead__line')->text());
        static::assertSame('Warning OPcache memory is 92.4 % full php.opcache_memory read 2 min ago Raise it.', $crawler->filter('.jm-ccheck')->text());
        static::assertSame('Checks', $crawler->filter('.jm-cchecks .jm-card__title')->text());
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
        $line = (new Crawler($html))->filter('.jm-screen > p.jm-node');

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
        ], null, '', '', []), 'path' => 'stack/php']);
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
            Block::componentTiles(new ComponentTiles([new ComponentTile('php', 'PHP', 'ok', path: 'stack/php')])),
        ));

        static::assertSame(
            ['/host/page/stack/php?menu=3', '/host/page/stack?menu=3', '/host/page/stack/php?menu=3'],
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
        ));

        $links = $crawler->filter('a[href]')->each(static fn(Crawler $a): string => (string) $a->attr('href'));

        static::assertCount(6, $links);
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
        $stack = Block::subnav(new SubNav('Stack', [new SubNavItem('All components', 'stack'), new SubNavItem('PHP', 'stack/php', true)]));
        $tabs = new SubNav('Application', [new SubNavItem('Stub', 'stub', true), new SubNavItem('Other', 'other')]);
        $screen = new Page(new StubScreen(), [Block::subnav($tabs), Block::table($table), $stack], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
        $section = new Section('commands', 'Commands', [Block::table($table)], 'count', 'desc', ['count' => 'desc', 'name' => 'asc']);
        $composed = new Page(new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('commands')]), [Block::section($section)], Period::OneHour, '', '', []);

        foreach (['screen' => [$screen, 'stub'], 'composed' => [$composed, 'background']] as $kind => [$page, $path]) {
            $context = ['page' => $page, 'path' => $path];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('aria-sort=', $expected, $kind);
            foreach (['a string', new \ArrayObject(['id' => 'x', 'sort' => 'name', 'items' => []]), new \stdClass()] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, ['section' => $global, 'subnav' => $global]), $kind);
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
        $tabs = new SubNav('Application', [new SubNavItem('Stub', 'stub', true), new SubNavItem('Other', 'other')]);
        $screen = new Page(new StubScreen(), [Block::subnav($tabs), ...$blocks], Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
        $section = new Section('commands', 'Commands', $blocks, 'total', 'desc', ['total' => 'desc', 'name' => 'asc']);
        $composed = new Page(new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('commands')]), [Block::section($section)], Period::OneHour, '', '', []);

        foreach (['screen' => [$screen, 'stub'], 'composed' => [$composed, 'background']] as $kind => [$page, $path]) {
            $context = ['page' => $page, 'path' => $path, 'screens' => ['stub', 'stack']];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('jm-split', $expected, $kind);
            foreach (['a string', ['stub', 'stack', 'queries'], new \ArrayObject(['id' => 'x', 'sort' => 'name', 'items' => [], 'lines' => []]), new \stdClass(), true] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['screens', 'legend', 'section', 'subnav', 'list', 'table', 'cell', 'page_title'], $global)), $kind);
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
        $crawler = new Crawler($this->mapScreen(['overview'], Block::server('web-1'), Block::tiles([new Tile('Requests', '12')])));

        static::assertSame(['Overview'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame(['h1.jm-heading__title'], $crawler->filter('.jm-screen > .jm-heading')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['jm-heading', 'jm-server', 'jm-tiles jm-tiles--compact'], $crawler->filter('.jm-screen > :not(template)')->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertCount(0, $crawler->filter('h2, .jm-screen > .jm-visually-hidden, .jm-heading .jm-visually-hidden'));
    }

    public function testTheSentenceUnderTheNameOnlyTellsWhatAScreenThatShowsNothingIsAbout(): void
    {
        foreach ([
            'a cause' => [Block::unavailable(Block::TABLE, BlockState::NoConnection)],
            'a cause after the web server' => [Block::server('web-1'), Block::unavailable(Block::TABLE, BlockState::NoConnection)],
            'an empty state' => [Block::unavailable(Block::TABLE, BlockState::Empty, 'Nothing yet', 'Why.')],
            'a notice' => [Block::notice(new Notice('info', 'Note')), Block::tiles([new Tile('Requests', '12')])],
            'no block' => [],
        ] as $case => $blocks) {
            static::assertSame('Stub heading, last hour.', (new Crawler($this->mapScreen(['overview'], ...$blocks)))->filter('.jm-heading > h1 + p.jm-heading__text')->text(), $case);
        }

        foreach ([
            'tiles' => [Block::tiles([new Tile('Requests', '12')])],
            'the web server and tiles' => [Block::server('web-1'), Block::tiles([new Tile('Requests', '12')])],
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

        $tiles = $render(Block::server('web-1'), Block::tiles([new Tile('Requests', '12')]));
        static::assertCount(0, $tiles->filter('h1, .jm-heading'));
        static::assertSame(['h2.jm-visually-hidden Overview'], $tiles->filter('.jm-screen > h2')->each(static fn(Crawler $h2): string => $h2->nodeName() . '.' . $h2->attr('class') . ' ' . $h2->text()));
        static::assertSame('h2', $tiles->filter('.jm-screen > :not(template)')->first()->nodeName());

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

        $standalone = $render(false, Block::server('web-1'), $digests);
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

    public function testTheCardOfTheServerNamesWhoAnsweredAndDrawsItsThreeGauges(): void
    {
        $server = new ServerCard('warn', [
            new Gauge('CPU', '7 %', 7.0, 'ok', 'Healthy', '4 cores', 'The load over 1 minute, against the CPU cores'),
            new Gauge('Memory', '91.4 %', 91.4, 'warn', 'Warning', '14 GB / 16 GB'),
            new Gauge('Disk', Tile::NO_VALUE, null, 'info'),
        ], 'Debian GNU/Linux 13', path: 'stack/system', readAt: 1_780_000_000);
        $html = $this->mapScreen(['overview', 'stack'], Block::stack(new StackGlance($server, node: 'web-1')));
        $card = (new Crawler($html))->filter('.jm-stack > section.jm-srv');

        static::assertSame(['system', 'warn', '1780000000', 'jm-stack-server'], [$card->attr('data-jm-component'), $card->attr('data-jm-verdict'), $card->attr('data-jm-read-at'), $card->attr('aria-labelledby')]);
        static::assertSame('Warning', $card->filter('.jm-digest__head > .jm-visually-hidden')->text());
        static::assertSame('Server', $card->filter('h2#jm-stack-server')->text());
        static::assertSame('web-1', $card->filter('.jm-srv__mention [data-jm-node]')->attr('data-jm-node'));
        static::assertSame('Web server that answered web-1 · Debian GNU/Linux 13', $card->filter('.jm-srv__mention')->text());

        $open = $card->filter('a.jm-digest__open#jm-component-system');

        static::assertSame(['/host/page/stack/system?menu=3&period=1h', '/host/fragment/stack/system?menu=3&period=1h', 'Server details'], [$open->attr('href'), $open->attr('data-jm-modal'), $open->attr('aria-label')]);
        static::assertSame(
            [['CPU', '7 %', 'CPU · 4 cores'], ['Memory', '91.4 %', 'Memory · 14 GB / 16 GB'], ['Disk', '', 'Disk']],
            $card->filter('.jm-srv__gauge')->each(static fn(Crawler $gauge): array => [$gauge->attr('data-jm-figure'), $gauge->attr('data-jm-value'), $gauge->filter('.jm-srv__label')->text()]),
        );
        static::assertSame('The load over 1 minute, against the CPU cores', $card->filter('.jm-srv__gauge')->attr('title'));
        static::assertSame(['7 %', '91.4 % Warning', Tile::NO_VALUE], $card->filter('.jm-digest__value')->each(static fn(Crawler $value): string => $value->text()), 'a raised gauge says its word to a screen reader');
        static::assertStringContainsString('jm-digest__value--warn', (string) $card->filter('.jm-digest__value')->eq(1)->attr('class'));
        static::assertStringContainsString('jm-digest__value--zero', (string) $card->filter('.jm-digest__value')->eq(2)->attr('class'));
        static::assertSame([['jm-digest__fill jm-srv__fill--ok', '7'], ['jm-digest__fill jm-srv__fill--warn', '91']], $card->filter('rect.jm-digest__fill')->each(static fn(Crawler $fill): array => [$fill->attr('class'), $fill->attr('width')]), 'a gauge without value draws no bar');
        static::assertStringContainsString('viewBox="0 0 100 6"', $html);
        static::assertCount(0, (new Crawler($html))->filter('.jm-pills'), 'without another component, the server stands alone');
    }

    public function testAGaugeOfTheServerWithACurveDrawsItInPlaceOfItsShare(): void
    {
        $curve = [null, 10.0, 20.0];
        $server = new ServerCard('ok', [
            new Gauge('CPU', '20 %', 20.0, 'ok', curve: $curve),
            new Gauge('Memory', '40 %', 40.0, 'ok'),
        ], path: 'stack/system');
        $card = (new Crawler($this->mapScreen(['overview', 'stack'], Block::stack(new StackGlance($server)))))->filter('.jm-srv');

        static::assertSame(['CPU over the period, peak 20' . "\u{a0}" . '%'], $card->filter('svg.jm-sparkline')->each(static fn(Crawler $svg): string => (string) $svg->attr('aria-label')));
        static::assertSame([[1, 0], [0, 1]], $card->filter('.jm-srv__gauge')->each(static fn(Crawler $gauge): array => [$gauge->filter('svg.jm-sparkline')->count(), $gauge->filter('svg.jm-digest__bar')->count()]));

        $detail = new DetailCard('cpu', 'CPU usage', [new DetailZone([new Gauge('CPU usage', '20 %', 20.0, 'ok', 'Healthy', '4 cores', titled: true, curve: $curve)])]);
        $gauge = (new Crawler($this->screen(Block::detailRow(new DetailRow([$detail])))))->filter('figure.jm-dgauge');

        static::assertSame('jm-dgauge jm-dgauge--ok jm-dgauge--curve', $gauge->attr('class'));
        static::assertSame([0, 1, '20 %', '4 cores'], [$gauge->filter('.jm-dgauge__arc')->count(), $gauge->filter('svg.jm-sparkline')->count(), $gauge->filter('.jm-dgauge__value')->text(), $gauge->filter('.jm-dgauge__detail')->text()]);
    }

    public function testAServerNeverReadOrInErrorSaysSoInPlaceOfItsGaugesAndIsOnlyALinkWhileItsScreenIsAvailable(): void
    {
        $reading = (new Crawler($this->mapScreen(['overview'], Block::stack(new StackGlance(new ServerCard('unknown', reading: true, path: 'stack/system'), reading: true)))))->filter('.jm-stack');

        static::assertNotNull($reading->attr('data-jm-reading'));
        static::assertSame('Reading…', $reading->filter('.jm-srv__reading')->text());
        static::assertCount(0, $reading->filter('.jm-srv__gauges, a'));
        static::assertSame('Unknown', $reading->filter('.jm-srv .jm-digest__head > .jm-visually-hidden')->text());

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
                new ComponentPill('php', 'PHP', 'ok', '8.4.3', path: 'stack/php'),
                new ComponentPill('mysql', 'MySQL', 'bad', hint: 'MySQL does not <b>answer</b>', path: 'stack/mysql', query: ['connection' => 'a/b é']),
                new ComponentPill('redis', 'Redis', 'unknown', reading: true, path: 'stack/redis'),
            ],
            more: '2 more connections',
            absent: [new AbsentComponent('PostgreSQL', 'No PostgreSQL Doctrine connection found.'), new AbsentComponent('Web server', 'None was found.')],
            read: 'read 12 s ago',
        );
        $html = $this->mapScreen(['overview', 'stack'], Block::stack($stack));
        $card = (new Crawler($html))->filter('.jm-stack > section.jm-pills');

        static::assertSame('Critical', $card->filter('.jm-pills__head > .jm-visually-hidden')->text(), 'the worst of its pills');
        static::assertSame(['Stack', 'read 12 s ago'], [$card->filter('h2#jm-stack-components')->text(), $card->filter('.jm-pills__head .jm-card__mention')->text()]);
        static::assertSame(
            [
                ['a', 'jm-component-php', 'jm-pill jm-pill--ok', '/host/page/stack/php?menu=3&period=1h', '/host/fragment/stack/php?menu=3&period=1h', 'php', 'ok', null],
                ['a', 'jm-component-mysql', 'jm-pill jm-pill--bad', '/host/page/stack/mysql?menu=3&period=1h&connection=a%2Fb%20%C3%A9', '/host/fragment/stack/mysql?menu=3&period=1h&connection=a%2Fb%20%C3%A9', 'mysql', 'bad', 'MySQL does not <b>answer</b>'],
                ['a', 'jm-component-redis', 'jm-pill jm-pill--unknown', '/host/page/stack/redis?menu=3&period=1h', '/host/fragment/stack/redis?menu=3&period=1h', 'redis', 'unknown', null],
            ],
            $card->filter('.jm-pills__list > li.jm-pills__item > .jm-pill')->each(static fn(Crawler $pill): array => [$pill->nodeName(), $pill->attr('id'), $pill->attr('class'), $pill->attr('href'), $pill->attr('data-jm-modal'), $pill->attr('data-jm-component'), $pill->attr('data-jm-verdict'), $pill->attr('title')]),
        );
        static::assertSame(
            ['Healthy PHP 8.4.3', 'Critical MySQL MySQL does not <b>answer</b>', 'Unknown Redis Reading…'],
            $card->filter('.jm-pill')->each(static fn(Crawler $pill): string => $pill->text()),
            'the word of its tone first, what its worst check says last, both for a screen reader',
        );
        static::assertCount(0, $card->filter('.jm-pill b'));
        static::assertCount(3, $card->filter('.jm-pill > .jm-pill__dot'));
        static::assertSame('Not detected PostgreSQL No PostgreSQL Doctrine connection found., Web server None was found.', $card->filter('.jm-pills__absent')->text());
        static::assertSame(['No PostgreSQL Doctrine connection found.', 'None was found.'], $card->filter('.jm-pills__missing')->each(static fn(Crawler $missing): ?string => $missing->attr('title')));
        static::assertSame('2 more connections', $card->filter('.jm-card__more')->text());

        $unlinked = (new Crawler($this->mapScreen(['overview'], Block::stack($stack))))->filter('.jm-pill');

        static::assertSame(['span', 'span', 'span'], $unlinked->each(static fn(Crawler $pill): string => $pill->nodeName()), 'without the screens of the stack, a pill is no link');
        static::assertSame([null, null, null], $unlinked->each(static fn(Crawler $pill): ?string => $pill->attr('href')));
    }

    public function testAStackWithoutComponentSaysSoUnlessItsNoticeSaysWhy(): void
    {
        $card = fn(StackGlance $stack): Crawler => (new Crawler($this->mapScreen(['overview', 'stack'], Block::stack($stack))))->filter('.jm-stack > section.jm-pills');

        $none = $card(new StackGlance());

        static::assertSame('No component of the stack is read.', $none->filter('.jm-card__more')->text());
        static::assertCount(0, $none->filter('.jm-pills__head .jm-card__dot, .jm-pills__head .jm-card__mention, .jm-pills__list'));

        $failed = $card(new StackGlance(notice: new Notice('bad', 'The stack could not be read', 'Refused.')));

        static::assertSame('The stack could not be read', $failed->filter('.jm-notice__title strong')->text());
        static::assertCount(0, $failed->filter('.jm-card__more'));

        $absent = $card(new StackGlance(absent: [new AbsentComponent('PHP', 'turned off')]));

        static::assertSame('No component of the stack is read.', $absent->filter('.jm-card__more')->text());
        static::assertSame('PHP turned off', $absent->filter('.jm-pills__missing')->text());
    }

    public function testACardOfAScreenTellsItsToneItsFiguresAndItsLinesAndOpensItsScreen(): void
    {
        $requests = new Digest('requests', 'Requests', 'bad', [[
            new DigestFigure('Requests', '3,814', 'Requests answered', [1, 4, 2]),
            new DigestFigure('p95', '23 ms'),
            new DigestFigure('Server errors', '50', tone: 'bad'),
        ]], [
            DigestLine::tagged(Cell::route('GET app_boom'), new Tag('50 × 5xx', 'bad', 'exceptions')),
            DigestLine::valued(Cell::route('POST app_save', true), '975 ms', 'p95'),
            DigestLine::valued(new Cell('SELECT 1', kind: 'sql'), '12'),
            DigestLine::valued(new Cell('never shown'), '1'),
        ]);
        $background = new Digest('background', 'Background', 'ok', [
            [new DigestFigure('Messages sent', '276', series: [0, 0]), new DigestFigure('Failed', '0', series: [3, 1])],
            [new DigestFigure('Command runs', Tile::NO_VALUE, 'Not recorded')],
        ], [DigestLine::valued(new Cell('App\Message\Ping'), '3')], true, ['Messages', 'Commands']);
        $cache = new Digest('cache', 'Cache', 'warn', [[new DigestFigure('Hit rate', '76 %', share: 0.756), new DigestFigure('Reads', '798')]]);

        $crawler = new Crawler($this->mapScreen(['requests', 'cache'], Block::digests([$requests, $background, $cache])));
        $cards = $crawler->filter('.jm-digests > section.jm-card.jm-digest');

        static::assertSame(['jm-card jm-digest jm-digest--requests', 'jm-card jm-digest jm-digest--background', 'jm-card jm-digest jm-digest--cache'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('class')));
        static::assertSame(['Critical Requests', 'Healthy Background', 'Warning Cache'], $cards->each(static fn(Crawler $card): string => $card->filter('.jm-digest__head')->text()));
        static::assertSame(['jm-card__dot jm-card__dot--bad', 'jm-card__dot jm-card__dot--ok', 'jm-card__dot jm-card__dot--warn'], $cards->each(static fn(Crawler $card): string => (string) $card->filter('.jm-digest__head .jm-card__dot')->attr('class')));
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
        static::assertSame([null, null], [$cards->eq(0)->filter('.jm-digest__group')->attr('role'), $cards->eq(0)->filter('.jm-digest__group')->attr('aria-label')], 'a lone group needs no name');
        static::assertCount(1, $cards->eq(0)->filter('.jm-digest__group > svg.jm-sparkline'));

        static::assertSame([2, 1], $cards->eq(1)->filter('.jm-digest__group')->each(static fn(Crawler $group): int => $group->filter('.jm-digest__figure')->count()));
        static::assertSame([['group', 'Messages'], ['group', 'Commands']], $cards->eq(1)->filter('.jm-digest__group')->each(static fn(Crawler $group): array => [$group->attr('role'), $group->attr('aria-label')]));
        static::assertSame(['jm-digest__value', 'jm-digest__value jm-digest__value--zero', 'jm-digest__value jm-digest__value--zero'], $cards->eq(1)->filter('.jm-digest__value')->each(static fn(Crawler $value): string => (string) $value->attr('class')));
        static::assertCount(1, $cards->eq(1)->filter('svg.jm-sparkline'), 'a figure at zero draws no curve');
        static::assertSame('Not recorded', $cards->eq(1)->filter('.jm-digest__figure')->eq(2)->attr('title'));

        $share = $cards->eq(2)->filter('.jm-digest__figure--share');
        static::assertSame('Hit rate 76 %', $share->text());
        static::assertSame(['100', '76'], $share->filter('svg.jm-digest__bar rect')->each(static fn(Crawler $rect): string => (string) $rect->attr('width')));
        static::assertSame('true', $share->filter('svg')->attr('aria-hidden'));
        static::assertCount(0, $cards->eq(2)->filter('.jm-digest__lines'));

        $lines = $cards->eq(0)->filter('ul.jm-digest__lines > li.jm-digest__line');
        static::assertSame(['GETapp_boom 50 × 5xx', 'POSTapp_save p95 975 ms', 'SELECT 1 12'], $lines->each(static fn(Crawler $line): string => $line->text()), 'the first three');
        static::assertSame(['app_boom', 'app_save', 'SELECT 1'], $lines->each(static fn(Crawler $line): ?string => $line->filter('.jm-digest__name')->attr('title')));
        static::assertSame(['jm-method jm-method--get', 'jm-method jm-method--post'], $lines->filter('.jm-method')->each(static fn(Crawler $method): string => (string) $method->attr('class')));
        static::assertSame(['app_boom', 'app_save', 'SELECT 1'], $lines->filter('code.jm-digest__code')->each(static fn(Crawler $code): string => $code->text()));
        static::assertSame('jm-tag jm-tag--bad', $lines->eq(0)->children()->last()->attr('class'));
        static::assertSame('p95', $lines->eq(1)->filter('.jm-digest__fact > .jm-digest__unit')->text());
        static::assertCount(0, $lines->eq(2)->filter('.jm-digest__unit'));
        static::assertCount(0, $lines->filter('a'), 'a line is not a link');
        static::assertSame('App\Message\Ping 3', $cards->eq(1)->filter('.jm-digest__line')->text());
    }

    public function testACardOfAScreenIsEscapedAndReadsNoHostGlobal(): void
    {
        $h = self::HOSTILE;
        $digest = new Digest('requests', $h, 'ok', [[new DigestFigure($h, $h, $h, [1, 2], 0.5)]], [
            DigestLine::tagged(new Cell($h, kind: 'route', data: ['method' => $h, 'title' => $h]), new Tag($h, 'bad')),
            DigestLine::valued(new Cell($h, kind: 'sql'), $h, $h),
            DigestLine::valued(new Cell($h), $h),
        ], names: [$h]);
        $context = ['page' => new Page(new StubBlockScreen('overview'), [Block::digests([$digest])], Period::OneHour, '', '', []), 'path' => 'overview', 'screens' => ['requests']];
        $html = $this->render('_screen.html.twig', $context);

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        static::assertSame(20, substr_count($html, '&lt;b&gt;&amp;&quot;x'));
        static::assertSame('jm-method jm-method--other', (new Crawler($html))->filter('.jm-method')->attr('class'));

        foreach (['a string', ['requests'], new \ArrayObject(['id' => 'x', 'tone' => 'bad', 'groups' => [], 'lines' => []]), new \stdClass(), true, false, null] as $global) {
            static::assertSame($html, $this->render('_screen.html.twig', $context, array_fill_keys(['digest', 'words', 'group', 'figure', 'line', 'cell', 'method', 'period', 'digested'], $global)));
        }
    }

    public function testAHostGlobalDoesNotStandInForTheVariablesOfTheNameOfTheScreen(): void
    {
        foreach ([[Block::server('web-1'), Block::tiles([new Tile('Requests', '12')])], [Block::unavailable(Block::TABLE, BlockState::NoConnection)], [Block::server('web-1'), Block::digests([new Digest('requests', 'Requests', 'ok', [[new DigestFigure('Requests', '12')]])])]] as $blocks) {
            foreach ([false, true] as $hostHeader) {
                $context = ['page' => new Page(new StubBlockScreen('overview'), $blocks, Period::OneHour, '', '', []), 'path' => 'overview', 'screens' => ['overview'], 'host_header' => $hostHeader];
                $expected = $this->render('_screen.html.twig', $context);
                foreach (['a string', ['overview'], new \ArrayObject(['type' => 'notice', 'state' => 'error']), new \stdClass(), true, false, null] as $global) {
                    static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['opening', 'explained', 'headed', 'digested', 'framed', 'heading', 'host_header', 'screens'], $global)));
                }
            }
        }
    }

    public function testATileNeverTitlesThePage(): void
    {
        $crawler = new Crawler($this->tilesPage([Block::tiles(self::requestTiles()), Block::table(self::slimTable())]));

        static::assertSame(['Stub'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
        static::assertCount(0, $crawler->filter('.jm-heading__text, .jm-tiles h1, .jm-tiles h2'));
        static::assertSame(['Requests', 'Average', 'Server errors', 'Slow requests', 'Failed'], $crawler->filter('.jm-tiles span.jm-tile__label')->each(static fn(Crawler $label): string => $label->text()));

        $notice = new Crawler($this->tilesPage([Block::notice(new Notice('info', 'Note')), Block::tiles(self::requestTiles()), Block::table(self::slimTable())]));

        static::assertSame(['Stub'], $notice->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('Stub heading, last hour.', $notice->filter('.jm-heading > .jm-heading__text')->text());
        static::assertCount(0, $notice->filter('.jm-tiles h1, .jm-tiles h2'));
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
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub/mirror', 'screens' => ['stub']]));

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
        $tile = (new Crawler($this->render('_screen.html.twig', ['page' => $ascending, 'path' => 'stub/mirror', 'screens' => ['stub']])))->filter('.jm-tile')->first();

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
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'screens' => ['stub']]));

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
        $crawler = new Crawler($this->render('_screen.html.twig', ['page' => $page, 'path' => 'stub', 'screens' => ['stub']]));

        static::assertSame('/host/page/stub?menu=3&period=6h#jm-nplus1-wrap', $crawler->filter('a.jm-tile')->attr('href'));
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
            Block::tiles([new Tile('Repeated queries', '2', tag: new Tag('Warning', 'warn'), table: 'nplus1'), new Tile('Slow queries', '3', tag: new Tag('Warning', 'warn'), sort: 'problems', table: 'nplus1')]),
            Block::table(self::taggedTable([new Tag('N+1', 'warn', table: 'nplus1'), new Tag('slow', 'warn', table: 'missing'), new Tag('N+1', 'warn', 'queries', 'nplus1')])),
            Block::table(self::repeatedTable()),
        ];
        $context = ['page' => new Page(new StubScreen(), $blocks, Period::OneHour, 'count', 'desc', (new StubScreen())->sorts()), 'path' => 'stub', 'screens' => ['stub', 'queries']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('href="/host/page/stub?menu=3&amp;period=1h&amp;sort=count&amp;dir=desc#jm-nplus1-wrap"', $expected);
        static::assertStringContainsString('href="/host/page/stub?menu=3&amp;period=1h&amp;sort=problems&amp;dir=desc#jm-nplus1-wrap"', $expected);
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

    public function testTheTextsOfTheTilesAndOfTheBareTableAreEscaped(): void
    {
        $h = self::HOSTILE;
        $table = new Table('routes', $h, [new Column('route', $h, false), new Column('p95', $h, definition: $h), new Column('split', $h, false, legend: true), new Column('problems', $h, false)], [
            new Row('k1', ['route' => Cell::route('GET ' . $h, definition: $h), 'problems' => Cell::tags([new Tag($h, 'bad', 'stub'), new Tag($h, 'warn')])]),
        ], 2, titled: false);
        $html = $this->tilesPage([Block::tiles([new Tile($h, $h, $h, new Tag($h, 'bad'), [1, 2], 'problems'), new Tile($h, '0', $h)]), Block::table($table)]);

        static::assertStringContainsString('&lt;b&gt;&amp;&quot;x', $html);
        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('&"x', $html);
        static::assertDoesNotMatchRegularExpression('/\sstyle=/', $html);
        static::assertSame($h, (new Crawler($html))->filter('#jm-routes-wrap')->attr('aria-label'));
        static::assertSame($h, (new Crawler($html))->filter('code.jm-route')->attr('title'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfTheTilesOrOfTheBareTable(): void
    {
        $context = ['page' => new Page(new StubScreen(), [Block::tiles(self::requestTiles()), Block::table(self::slimTable())], Period::OneHour, 'count', 'desc', (new StubScreen())->sorts()), 'path' => 'stub', 'screens' => ['stub', 'exceptions']];
        $expected = $this->render('_screen.html.twig', $context);

        static::assertStringContainsString('<span class="jm-tile__label">Requests</span>', $expected);
        static::assertStringContainsString('<h1 class="jm-heading__title">Stub</h1>', $expected);
        static::assertStringContainsString('href="/host/page/exceptions?menu=3&amp;period=1h"', $expected);
        static::assertStringContainsString('#jm-routes-wrap', $expected);
        foreach (['a string', ['stub', 'exceptions', 'queries'], new \ArrayObject(['id' => 'x', 'path' => 'queries', 'sort' => 'name', 'tone' => 'bad', 'text' => 'x', 'legend' => true, 'definition' => 'x']), new \stdClass(), true, false, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tile', 'tag', 'column', 'title', 'label', 'chip', 'chip_linked', 'linked', 'element', 'heading', 'target', 'period_query', 'part', 'word', 'section', 'screens'], $global)));
        }
    }

    public function testATiledSectionShowsItsTitleItsTilesThenItsTableInItsOwnPanelWithoutFrameNorSentence(): void
    {
        $html = $this->composed(self::tiledPart('cache', 'Cache', rows: 2));
        $crawler = new Crawler($html);
        $part = $crawler->filter('.jm-screen > section#jm-cache');

        static::assertSame('jm-part jm-card', $part->attr('class'));
        static::assertSame('jm-section-cache-title', $part->attr('aria-labelledby'));
        static::assertSame(['jm-card__head', 'jm-card__body jm-part__body'], $part->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-tiles jm-tiles--fit', 'jm-panel'], $part->filter('.jm-part__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame('Cache', $part->filter('.jm-card__head > h2#jm-section-cache-title')->text());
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

        static::assertSame(['jm-tiles jm-tiles--fit'], $part->filter('.jm-part__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertCount(0, $crawler->filter('table, .jm-panel, .jm-state, .jm-section__empty'));
        static::assertSame(['div', 'div', 'div'], $part->filter('.jm-tile')->each(static fn(Crawler $tile): string => $tile->nodeName()));
        static::assertCount(0, $crawler->filter('[href*="#jm-pools-wrap"]'));
    }

    public function testAPageThatOpensOnATiledSectionOpensOnItsNameWithoutSentence(): void
    {
        $crawler = new Crawler($this->composed(self::tiledPart('cache', 'Cache', rows: 1), self::tiledPart('http', 'HTTP', rows: 1)));

        static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
        static::assertSame(['div', 'section', 'section'], $crawler->filter('.jm-screen > :not(template)')->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertCount(0, $crawler->filter('.jm-heading__text, .jm-visually-hidden'));
        static::assertSame(['Cache', 'HTTP'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertCount(0, $crawler->filter('[aria-label="Summary"]'));
        static::assertCount(1, (new Crawler($this->composed(self::tiledPart('cache', 'Cache', rows: 0))))->filter('h1.jm-heading__title'));
    }

    public function testACauseBeforeTheSectionsBringsTheSentenceUnderTheName(): void
    {
        $crawler = new Crawler($this->composed(Block::unavailable(Block::TABLE, BlockState::RecordingDisabled), self::tiledPart('cache', 'Cache', rows: 1)));

        static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
        static::assertSame('Work done in the background, last hour.', $crawler->filter('.jm-heading > .jm-heading__text')->text());
        static::assertCount(0, $crawler->filter('.jm-visually-hidden'));

        $simple = new Crawler($this->tilesPage([Block::tiles([new Tile('Average', '7 ms')]), Block::table(self::slimTable())]));

        static::assertSame(['Stub'], $simple->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(0, $simple->filter('.jm-heading__text'));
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
        $withoutTable = new Crawler($this->composed(Block::section(new Section('cache', 'Cache', [$raised])), self::tiledPart('http', 'HTTP', rows: 1)));

        static::assertSame('div', $withoutTable->filter('#jm-cache .jm-tile')->nodeName());
        static::assertNull($withoutTable->filter('#jm-cache .jm-tile')->attr('href'));
        static::assertCount(0, $withoutTable->filter('#jm-pools-wrap'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfATiledSection(): void
    {
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('cache')]);

        foreach ([[self::tiledPart('cache', 'Cache', rows: 2), self::tiledPart('http', 'HTTP', rows: 0)], [Block::unavailable(Block::TABLE, BlockState::RecordingDisabled), self::tiledPart('cache', 'Cache', rows: 1)]] as $i => $blocks) {
            $context = ['page' => new Page($screen, $blocks, Period::OneHour, '', '', []), 'path' => 'background', 'screens' => ['background']];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('id="jm-cache-tile-3" href="/host/page/background?menu=3&amp;period=1h&amp;sort=cache.problems&amp;dir=desc#jm-cache"', $expected, (string) $i);
            foreach (['a string', ['background', 'pools'], new \ArrayObject(['id' => 'x', 'tiled' => false, 'title' => 'x', 'summary' => 'x', 'blocks' => [], 'empty' => null, 'sort' => 'name', 'table' => 'missing', 'tone' => 'bad', 'text' => 'x']), new \stdClass(), true, false, null] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tile', 'tag', 'table', 'target', 'section', 'part', 'opening', 'lead_titles', 'title_id', 'inner', 'row', 'here', 'anchor', 'tile_query', 'linked', 'element', 'heading', 'titled', 'page_title', 'screens'], $global)), (string) $i);
            }
        }
    }

    public function testEachLinkedTileHasAnIdOfItsOwnThatNoOtherIdOfThePageTakes(): void
    {
        $part = Block::section(new Section('cache', 'Cache', [Block::tiles([
            new Tile('Reads', '12'),
            new Tile('Error responses', '2', tag: new Tag('Warning', 'warn'), sort: 'cache.problems', table: 'pools'),
            new Tile('No answer', '1', tag: new Tag('Critical', 'bad'), sort: 'cache.problems', table: 'pools'),
        ]), Block::table(new Table('pools', 'Pools', [new Column('name', 'Name', false, 'name')], [new Row('k1', ['name' => new Cell('a')])], titled: false))]));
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

    public function testAPageAtZeroOpensOnItsNameAndShowsItsTilesAlone(): void
    {
        $html = $this->tilesPage([Block::tiles(self::zeroTiles())]);
        $crawler = new Crawler($html);

        static::assertSame(['Stub'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
        static::assertCount(0, $crawler->filter('.jm-heading__text, .jm-visually-hidden'));
        static::assertStringNotContainsString('Stub heading', $html);
        static::assertCount(0, $crawler->filter('table, .jm-panel, .jm-table-wrap, .jm-state'));
        static::assertSame('ready', $crawler->filter('.jm-screen')->attr('data-jm-state'));
        static::assertSame(['div', 'section'], $crawler->filter('.jm-screen > :not(template)')->each(static fn(Crawler $child): string => $child->nodeName()));
        $tiles = $crawler->filter('.jm-screen > section.jm-tiles[aria-label="Summary"] > .jm-tile');
        static::assertSame(['Exceptions 0', 'Classes 0', 'Last one —'], $tiles->each(static fn(Crawler $tile): string => $tile->text()));
        static::assertSame(['jm-tile jm-tile--zero', 'jm-tile jm-tile--zero', 'jm-tile jm-tile--zero'], $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));
        static::assertSame(['div', 'div', 'div'], $tiles->each(static fn(Crawler $tile): string => $tile->nodeName()));
        static::assertCount(0, $crawler->filter('[href], svg, .jm-tag'));
    }

    public function testARowWithoutCurveOutsideASectionKeepsTheWidthOfItsContent(): void
    {
        $compact = new Crawler($this->tilesPage([Block::tiles([
            new Tile('Users', '12'),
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

        static::assertSame('jm-tiles jm-tiles--fit', $part->filter('#jm-cache > .jm-part__body > .jm-tiles')->attr('class'));
        static::assertCount(0, $part->filter('.jm-tiles--compact'));
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfAPageAtZeroOrOfARowWithoutCurve(): void
    {
        foreach ([
            'at zero' => [Block::tiles(self::zeroTiles())],
            'without curve' => [Block::tiles([new Tile('Users', '12'), new Tile('Server errors', '2', tag: new Tag('Critical', 'bad'), sort: 'problems')]), Block::table(self::slimTable())],
        ] as $case => $blocks) {
            $context = ['page' => new Page(new StubScreen(), $blocks, Period::OneHour, 'count', 'desc', (new StubScreen())->sorts()), 'path' => 'stub', 'screens' => ['stub']];
            $expected = $this->render('_screen.html.twig', $context);

            static::assertStringContainsString('<section class="jm-tiles jm-tiles--compact" aria-label="Summary">', $expected, $case);
            static::assertStringContainsString('<span class="jm-tile__label">' . ($case === 'at zero' ? 'Exceptions' : 'Users') . '</span>', $expected, $case);
            foreach (['a string', ['stub', 'routes'], new \ArrayObject(['id' => 'x', 'series' => [1, 2], 'tiled' => true, 'sort' => 'name', 'table' => 'missing', 'tone' => 'bad', 'text' => 'x']), new \stdClass(), true, false, null] as $global) {
                static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys(['tile', 'tag', 'table', 'target', 'section', 'part', 'row', 'fit', 'here', 'anchor', 'tile_query', 'linked', 'element', 'heading', 'opening', 'explained', 'screens'], $global)), $case);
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
            Block::section(new Section('messages', 'Messages', [$tiles, $table], tallies: [$tally->withReading()])),
            Block::section(new Section('tasks', 'Scheduled tasks', [Block::tiles([])], tallies: [$tally, $tally])),
            Block::section(new Section('commands', 'Commands', [$tiles])),
        ));

        $messages = $crawler->filter('.jm-screen > section#jm-messages');
        static::assertSame(['jm-tiles jm-tiles--fit', 'jm-panel'], $messages->filter('.jm-part__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-tile', 'jm-tile jm-tile--zero', 'jm-tile jm-tally'], $messages->filter('.jm-tiles')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame('', $messages->filter('.jm-tally')->attr('data-jm-reading'));
        static::assertSame('div', $messages->filter('.jm-tiles')->nodeName());
        static::assertNull($messages->filter('.jm-tiles')->attr('aria-label'));
        $tasks = $crawler->filter('.jm-screen > section#jm-tasks');
        static::assertSame(['jm-tiles jm-tiles--fit'], $tasks->filter('.jm-part__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-tile jm-tally', 'jm-tile jm-tally'], $tasks->filter('.jm-tiles')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertCount(0, $tasks->filter('[data-jm-reading]'));
        static::assertSame(['jm-tile', 'jm-tile jm-tile--zero'], $crawler->filter('#jm-commands > .jm-part__body > .jm-tiles')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertCount(0, $crawler->filter('.jm-tiles--compact, .jm-section, .jm-section__empty, .jm-tiles .jm-tiles'));
        static::assertSame(['Background'], $crawler->filter('h1.jm-heading__title')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame(['Messages', 'Scheduled tasks', 'Commands'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
    }

    public function testAPageThatOpensOnASectionTiledWithoutTilesOpensOnItsNameAndTellsItsSentenceAfterACause(): void
    {
        $tally = Block::tally(new Tally('Queues', [new TallyFigure('async', '3')], tag: 'now'));
        $bare = Block::section(new Section('messages', 'Messages', []));
        $alone = Block::section(new Section('messages', 'Messages', [Block::tiles([])], tallies: [$tally]));

        foreach (['a tally alone' => $alone, 'a title alone' => $bare] as $case => $section) {
            $crawler = new Crawler($this->composed($section));

            static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()), $case);
            static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'), $case);
            static::assertSame(['div', 'section'], $crawler->filter('.jm-screen > :not(template)')->each(static fn(Crawler $child): string => $child->nodeName()), $case);
            static::assertCount(0, $crawler->filter('.jm-heading__text'), $case);
            static::assertSame(['Messages'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()), $case);
        }
        static::assertSame(['jm-card__head'], (new Crawler($this->composed($bare)))->filter('#jm-messages')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));

        foreach ([BlockState::NoConnection, BlockState::StorageError, BlockState::RecordingDisabled, BlockState::BufferUnavailable] as $cause) {
            $crawler = new Crawler($this->composed(Block::unavailable(Block::TABLE, $cause), $alone));

            static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()), $cause->value);
            static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'), $cause->value);
            static::assertSame(['jm-heading', 'jm-state jm-state--' . (\in_array($cause, [BlockState::RecordingDisabled], true) ? 'info' : 'bad'), 'jm-part jm-card'], $crawler->filter('.jm-screen > :not(template)')->each(static fn(Crawler $child): string => (string) $child->attr('class')), $cause->value);
            static::assertSame(['jm-tiles jm-tiles--fit'], $crawler->filter('#jm-messages > .jm-part__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), $cause->value);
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
        $screen = new ComposedScreen('background', 'Background', 'Work done in the background', [new StubSection('messages')]);

        foreach ([
            'alone on a page' => $tallies,
            'in a row of tiles' => [Block::section(new Section('messages', 'Messages', [$tiles], tallies: $tallies))],
            'alone in a row' => [Block::section(new Section('messages', 'Messages', [Block::tiles([])], tallies: $tallies))],
            'in a frame' => [Block::section(new Section('messages', 'Messages', $tallies))],
        ] as $case => $blocks) {
            $context = ['page' => new Page($screen, $blocks, Period::OneHour, '', '', []), 'path' => 'background', 'screens' => ['background']];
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
        static::assertSame(['jm-card jm-ctile', 'jm-card jm-ctile'], $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));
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

    public function testAComponentTileShowsItsDotItsNameAndItsVersionInItsHeadThenItsLinesThenItsFigures(): void
    {
        $crawler = new Crawler($this->screen(Block::componentTiles(new ComponentTiles([
            new ComponentTile('redis.cache', 'Redis · cache', 'bad', [new Vital('Memory', '38.2 MB', 'of 256 MB')], [new ComponentLine('redis.end_of_life', 'Critical', 'bad', 'Redis 8.4.0 has reached its end of life')], 'Redis 8.4.0', 'stack/redis'),
            new ComponentTile('symfony', 'Symfony', 'ok'),
        ]))));
        $tile = $crawler->filter('[data-jm-component="redis.cache"]');
        $bare = $crawler->filter('[data-jm-component="symfony"]');

        static::assertSame(['div.jm-card__head jm-ctile__head', 'div.jm-card__body jm-ctile__body'], $tile->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(
            ['span.jm-visually-hidden Critical', 'h2.jm-card__title jm-ctile__name Redis · cache', 'span.jm-card__mention jm-ctile__version Redis 8.4.0'],
            $tile->filter('.jm-ctile__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()),
        );
        static::assertSame(['span.jm-card__dot jm-card__dot--bad jm-ctile__dot true'], $tile->filter('h2')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->attr('aria-hidden')));
        static::assertSame(['p.jm-card__message jm-card__message--bad jm-ctile__line', 'dl.jm-ctile__figures'], $tile->filter('.jm-ctile__body')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame('Critical Redis · cache Redis 8.4.0 Critical Redis 8.4.0 has reached its end of life Memory 38.2 MB', $tile->text());
        static::assertSame(['div.jm-card__head jm-ctile__head'], $bare->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['span.jm-visually-hidden Healthy', 'h2.jm-card__title jm-ctile__name Symfony'], $bare->filter('.jm-ctile__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame('jm-card__dot jm-card__dot--ok jm-ctile__dot', $bare->filter('.jm-card__dot')->attr('class'));
        static::assertSame(['Redis · cache', 'Symfony'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
    }

    public function testAFigureOfAComponentTileNamesItsLabelAndItsValueAndTellsItsHintOnHover(): void
    {
        $crawler = new Crawler($this->screen(Block::componentTiles(new ComponentTiles([
            new ComponentTile('mysql.main', 'MySQL · main', 'ok', [new Vital('Connections', '9 / 151'), new Vital('Queries', '8.4 q/s', 'over the last 14 s'), new Vital('Buffer pool hit rate', '99.9 %', 'since the server started')], path: 'stack/mysql', hint: 'db.internal:3306'),
        ]))));
        $figures = $crawler->filter('[data-jm-component="mysql.main"] > .jm-ctile__body > dl.jm-ctile__figures > div');

        static::assertSame(['jm-card__setting jm-ctile__figure', 'jm-card__setting jm-ctile__figure', 'jm-card__setting jm-ctile__figure'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertSame(
            [['Connections', '9 / 151', null], ['Queries', '8.4 q/s', 'over the last 14 s'], ['Buffer pool hit rate', '99.9 %', 'since the server started']],
            $figures->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title')]),
        );
        static::assertSame(
            [['dt.jm-card__label jm-ctile__label Connections', 'dd.jm-card__data jm-ctile__value 9 / 151'], ['dt.jm-card__label jm-ctile__label Queries', 'dd.jm-card__data jm-ctile__value 8.4 q/s'], ['dt.jm-card__label jm-ctile__label Buffer pool hit rate', 'dd.jm-card__data jm-ctile__value 99.9 %']],
            $figures->each(static fn(Crawler $figure): array => $figure->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text())),
        );
        static::assertSame('db.internal:3306', $crawler->filter('[data-jm-component="mysql.main"]')->attr('title'));
        static::assertCount(0, $crawler->filter('.jm-ctile__figures .jm-visually-hidden, .jm-ctile__figures [aria-hidden], .jm-ctile__figure--zero, .jm-ctile__reading, .jm-ctile__line'));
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
            ['jm-card__setting jm-ctile__figure', 'jm-card__setting jm-ctile__figure jm-ctile__figure--zero', 'jm-card__setting jm-ctile__figure jm-ctile__figure--zero', 'jm-card__setting jm-ctile__figure jm-ctile__figure--zero', 'jm-card__setting jm-ctile__figure jm-ctile__figure--zero jm-ctile__figure--reading'],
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
        static::assertCount(1, $crawler->filter('.jm-ctile__figures [aria-hidden]'));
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
        static::assertSame(['p.jm-ctile__reading'], $waiting->filter('.jm-ctile__body')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame('Unknown MySQL · main Reading…', $waiting->text());
        static::assertSame('', $figured->attr('data-jm-reading'));
        static::assertSame(['dl.jm-ctile__figures'], $figured->filter('.jm-ctile__body')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertCount(2, $figured->filter('.jm-ctile__figure--zero.jm-ctile__figure--reading'));
        static::assertSame(['Unknown PHP', 0], [$crawler->filter('[data-jm-component="php"]')->text(), $crawler->filter('[data-jm-component="php"] .jm-ctile__body')->count()], 'a tile without figures that is not being read says nothing in their place');
        static::assertCount(2, $crawler->filter('.jm-ctile[data-jm-reading]'));
        static::assertCount(1, $crawler->filter('.jm-ctile__reading'));
        static::assertNull($crawler->filter('.jm-screen')->attr('data-jm-reading'), 'the page only asks for its rest when the block says so');
        static::assertSame('', (new Crawler($this->screen(Block::componentTiles(new ComponentTiles([new ComponentTile('php', 'PHP', 'ok')]))->withReading())))->filter('.jm-screen')->attr('data-jm-reading'));
    }

    public function testEachLineOfAComponentTileCarriesItsWordAndTheFirstOneColoursTheDot(): void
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
        $dot = static fn(string $id): array => [$crawler->filter('[data-jm-component="' . $id . '"] .jm-card__dot')->attr('class'), $crawler->filter('[data-jm-component="' . $id . '"] > .jm-ctile__head > .jm-visually-hidden')->text()];
        $lines = static fn(string $id): array => $crawler->filter('[data-jm-component="' . $id . '"] > .jm-ctile__body > p.jm-ctile__line')->each(static fn(Crawler $line): array => [
            $line->attr('class'),
            $line->attr('data-jm-check'),
            $line->attr('data-jm-severity'),
            $line->attr('title'),
            $line->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()),
        ]);

        static::assertSame([
            ['jm-card__dot jm-card__dot--bad jm-ctile__dot', 'Critical'],
            ['jm-card__dot jm-card__dot--warn jm-ctile__dot', 'Warning'],
            ['jm-card__dot jm-card__dot--bad jm-ctile__dot', 'Critical'],
            ['jm-card__dot jm-card__dot--unknown jm-ctile__dot', 'Unknown'],
            ['jm-card__dot jm-card__dot--bad jm-ctile__dot', 'Critical'],
        ], array_map($dot, ['php', 'symfony', 'mysql.main', 'frankenphp', 'redis']));
        static::assertSame(['jm-card jm-ctile'], array_values(array_unique($crawler->filter('.jm-ctile')->each(static fn(Crawler $tile): string => (string) $tile->attr('class')))), 'no tone frames a card');
        static::assertSame([
            ['jm-card__message jm-card__message--bad jm-ctile__line', 'php.end_of_life', 'bad', null, ['span.jm-visually-hidden Critical', 'span.jm-ctile__title PHP 8.1.2 has reached its end of life']],
            ['jm-card__message jm-card__message--warn jm-ctile__line', 'php.opcache_memory', 'warn', null, ['span.jm-visually-hidden Warning', 'span.jm-ctile__title OPcache memory is 92.4 % full']],
        ], $lines('php'));
        static::assertSame([['jm-card__message jm-card__message--bad jm-ctile__line', 'mysql.failed', 'bad', $refused, ['span.jm-visually-hidden Critical', 'span.jm-ctile__title MySQL cannot be reached', 'span.jm-visually-hidden ' . $refused]]], $lines('mysql.main'));
        static::assertSame([['jm-card__message jm-card__message--unknown jm-ctile__line', 'frankenphp.failed', 'unknown', 'It answered HTTP 404.', ['span.jm-visually-hidden Unknown', 'span.jm-ctile__title FrankenPHP could not be read', 'span.jm-visually-hidden It answered HTTP 404.']]], $lines('frankenphp'));
        static::assertSame([], $lines('redis'), 'without a line, the verdict colours the dot');
        static::assertSame('bad', $crawler->filter('[data-jm-component="redis"]')->attr('data-jm-verdict'));
        static::assertSame('Critical MySQL · main Critical MySQL cannot be reached ' . $refused, $crawler->filter('[data-jm-component="mysql.main"]')->text());
        static::assertSame('db.internal:3306', $crawler->filter('[data-jm-component="mysql.main"]')->attr('title'));
        static::assertCount(5, $crawler->filter('.jm-ctile__line'));
        static::assertSame(5, $crawler->filter('.jm-ctile__line > .jm-visually-hidden:first-child')->reduce(static fn(Crawler $word): bool => trim($word->text()) !== '')->count(), 'a tone is never told by its colour alone');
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

    public function testAPageThatOpensOnTheTilesOfTheComponentsOpensOnItsNameWithoutSentenceUnlessNoTileIsShown(): void
    {
        $subnav = Block::subnav(new SubNav('Stack', [new SubNavItem('All components', 'stack', true), new SubNavItem('PHP', 'stack/php')], 'web-1'));
        $tiles = Block::componentTiles(new ComponentTiles([new ComponentTile('php', 'PHP', 'ok', [new Vital('OPcache memory', '38.2 %')], path: 'stack/php')], absent: [new AbsentComponent('Redis', 'No Redis DSN found.')]));
        $notice = Block::notice(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown.'));
        $absent = Block::componentTiles(new ComponentTiles([], absent: [new AbsentComponent('Symfony', 'No kernel')]));
        $page = fn(Block ...$blocks): Crawler => new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('stack'), array_values($blocks), null, '', '', []), 'path' => 'stack']));

        foreach (['after the tabs' => $page($subnav, $tiles), 'reading' => $page($subnav, $tiles->withReading()), 'without tabs' => $page($tiles), 'another block first' => $page($subnav, Block::tiles([new Tile('Hits', '12')]), $tiles)] as $case => $crawler) {
            static::assertSame(['jm-heading__title'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => (string) $h1->attr('class')), $case);
            static::assertSame('Stack', $crawler->filter('h1')->text(), $case);
            static::assertCount(0, $crawler->filter('.jm-heading__text, h1.jm-visually-hidden'), $case);
            static::assertSame(['PHP'], $crawler->filter('.jm-ctiles h2')->each(static fn(Crawler $h2): string => $h2->text()), $case);
        }

        foreach (['a notice first' => $page($subnav, $notice, $tiles), 'no component' => $page($subnav, $notice, $absent), 'a notice alone' => $page($subnav, $notice), 'the absent components alone' => $page($subnav, $absent)] as $case => $crawler) {
            static::assertSame(['jm-heading__title'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => (string) $h1->attr('class')), $case);
            static::assertSame('Stack', $crawler->filter('.jm-heading > h1')->text(), $case);
            static::assertSame('Stub heading.', $crawler->filter('.jm-heading > p.jm-heading__text')->text(), $case);
            static::assertCount(0, $crawler->filter('h1.jm-visually-hidden'), $case);
        }
    }

    public function testTilesOfTheComponentsThatAreNotReadyKeepTheVisibleTitleOfThePage(): void
    {
        $subnav = Block::subnav(new SubNav('Stack', [new SubNavItem('All components', 'stack', true)], 'web-1'));

        foreach ([BlockState::Error, BlockState::Empty] as $state) {
            $crawler = new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('stack'), [$subnav, Block::unavailable(Block::COMPONENT_TILES, $state, 'The components could not be shown', 'Why.')], null, '', '', []), 'path' => 'stack']));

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
        $names = ['row', 'footed', 'tile', 'element', 'figure', 'line', 'absent', 'block', 'section', 'page_title', 'opening', 'lead_titles', 'screens', 'path', 'card', 'components', 'tiles', 'more', 'reading', 'tone', 'hint', 'class'];

        foreach ($rows as $case => $row) {
            $context = ['page' => new Page(new StubBlockScreen('stack'), [Block::componentTiles($row)->withReading()], null, '', '', []), 'path' => 'stack'];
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
        $crawler = new Crawler($this->screen(Block::componentHead(new ComponentHead('postgresql.' . $name, $name, 'ok', $version, address: 'db.internal:5432'))));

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
        $card = $crawler->filter('.jm-screen > section.jm-cchecks[aria-label="Checks"] > details.jm-card.jm-cchecks__card[data-jm-checks][open]');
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
            ['jm-card__item jm-ccheck jm-ccheck--bad', 'jm-card__item jm-ccheck jm-ccheck--warn', 'jm-card__item jm-ccheck jm-ccheck--info'],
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

    public function testTheHeadOfAComponentIsTheOnlyTitleOfItsPage(): void
    {
        $subnav = Block::subnav(new SubNav('Stack', [new SubNavItem('All components', 'stack'), new SubNavItem('MySQL', 'stack/mysql', true)], 'web-1'));
        $head = Block::componentHead(new ComponentHead('mysql.main', 'MySQL · main', 'ok', 'MySQL 8.4.3'));
        $notice = Block::notice(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown.'));
        $nav = Block::instances(new InstanceNav([new InstanceNavRow('Databases', [new InstanceNavItem('main', 'stack/mysql', ['connection' => 'main'], true), new InstanceNavItem('reports', 'stack/mysql', ['connection' => 'reports'])])]));
        $boxes = Block::figureBoxes([FigureBox::ofFigures('Usage', [new Figure('Connections', '9 / 151', share: 6.0)])]);
        $table = Block::table(new Table('mysql-slow-queries', 'Slowest queries', [new Column('query', 'Query', false)], [new Row('k1', ['query' => new Cell('SELECT 1', kind: 'sql')])]));
        $page = fn(Block ...$blocks): Crawler => new Crawler($this->render('_screen.html.twig', ['page' => new Page(new StubBlockScreen('mysql'), array_values($blocks), null, '', '', []), 'path' => 'stack/mysql']));

        foreach ([
            'alone' => $page($subnav, $head, $boxes, $table),
            'without tabs' => $page($head, $boxes),
            'before the selector' => $page($subnav, $head, $nav, $boxes),
            'before the notice of the cache' => $page($subnav, $head, $notice, $boxes),
            'before both' => $page($subnav, $head, $nav, $notice, $boxes, $table),
            'reading' => $page($subnav, $head->withReading(), $boxes),
        ] as $case => $crawler) {
            static::assertSame(['h1.jm-chead__name MySQL · main'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()), $case);
            static::assertSame('jm-chead', $crawler->filter('.jm-screen > :not(template):not(.jm-node)')->first()->attr('class'), $case);
            static::assertCount(0, $crawler->filter('.jm-heading, .jm-heading__title, .jm-heading__text, .jm-visually-hidden'), $case);
            static::assertStringNotContainsString('Stub heading', $crawler->filter('.jm-screen')->text(), $case);
            static::assertCount(0, $crawler->filter('.jm-chead h2'), $case);
        }

        foreach ([
            'after boxes' => $page($subnav, $boxes, $head),
            'after a table' => $page($subnav, $table, $head),
            'after a state' => $page($subnav, Block::unavailable(Block::TABLE, BlockState::Error), $head),
        ] as $case => $crawler) {
            static::assertSame(['h1.jm-heading__title Mysql'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->nodeName() . '.' . $h1->attr('class') . ' ' . $h1->text()), $case);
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
            'boxes' => ['jm-fboxes', Block::figureBoxes([
                FigureBox::ofFigures('Usage', [new Figure('Memory', '92.4 %', '236 MB of 256 MB', new Mark('warn', 'Warning'), 92.4), new Figure('Requests', Tile::NO_VALUE, 'at the next refresh'), new Figure('max_connections', '0', setting: true)], 'A note', new BoxAge('read 2 min ago', 'warn', 'It did not answer.')),
                FigureBox::ofNames('Bundles', ['FrameworkBundle', 'TwigBundle']),
                FigureBox::ofFigures('Nothing', []),
                FigureBox::beingRead('More figures'),
            ])],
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
            Block::figureBoxes([
                FigureBox::ofFigures($h, [new Figure($h, $h, $h, new Mark('warn', $h), 50.0, true), new Figure($h, Tile::NO_VALUE, $h)], $h, new BoxAge($h, 'warn', $h)),
                FigureBox::ofNames($h, [$h, $h], $h),
                FigureBox::beingRead($h),
            ]),
        );
        $crawler = new Crawler($html);

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('"x', $html);
        static::assertSame(35, substr_count($html, '&lt;b&gt;&amp;&quot;x'));
        static::assertSame([$h, $h], [$crawler->filter('.jm-chead')->attr('data-jm-component'), $crawler->filter('.jm-chead')->attr('data-jm-verdict')]);
        static::assertSame([$h, 'bad'], [$crawler->filter('.jm-ccheck')->attr('data-jm-check'), $crawler->filter('.jm-ccheck')->attr('data-jm-severity')]);
        static::assertSame([$h, $h, $h], $crawler->filter('.jm-fbox')->each(static fn(Crawler $box): ?string => $box->attr('aria-label')));
        static::assertSame([[$h, $h, $h], [$h, '', $h]], $crawler->filter('.jm-fbox [data-jm-figure]')->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value'), $figure->attr('title')]));
        static::assertSame([$h, $h, $h], [$crawler->filter('.jm-fbox__title')->eq(0)->attr('title'), $crawler->filter('.jm-fbox__title')->eq(1)->attr('title'), $crawler->filter('.jm-fbox__head > .jm-tag')->attr('title')]);
        static::assertStringNotContainsString(' style=', $html);
    }

    public function testACardOfRowsShowsItsTitleItsMentionItsNoticeItsRowsAndWhatWasLeftOut(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview', 'stack'], Block::cards(new Cards([self::componentsCard()]))));
        $card = $crawler->filter('.jm-screen > .jm-columns > .jm-columns__grid > .jm-columns__col > section.jm-card');

        static::assertCount(1, $card);
        static::assertSame(['jm-card', 'jm-card-components'], [$card->attr('class'), $card->attr('aria-labelledby')]);
        static::assertSame(['div.jm-card__head', 'div.jm-card__body'], $card->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['h2.jm-card__title#jm-card-components Components', 'span.jm-card__mention# read now'], $card->filter('.jm-card__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . '#' . $child->attr('id') . ' ' . $child->text()));
        static::assertSame(['div', 'ul', 'p'], $card->filter('.jm-card__body')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame('warn', $card->filter('.jm-card__body > div.jm-notice')->attr('data-jm-notice'));
        static::assertSame('Warning The live stack needs a working cache', $card->filter('.jm-card__body > .jm-notice > .jm-notice__title')->text());
        static::assertSame('2 more connections', $card->filter('.jm-card__body > p.jm-card__more')->text());
        static::assertSame(['jm-card__item'], array_values(array_unique($card->filter('ul.jm-card__list > li')->each(static fn(Crawler $item): string => (string) $item->attr('class')))));
        static::assertSame(
            ['Warning PHP 8.4.1', 'Critical MySQL main 8.4.3', 'Unknown Redis ' . str_repeat('cache-', 13) . 'x Reading…', 'Healthy Memcached 1.6.38', 'Healthy Apache'],
            $card->filter('.jm-card__row')->each(static fn(Crawler $row): string => $row->text()),
        );
    }

    public function testARowOfACardTellsItsToneByAHiddenWordAndADecorativeIconOfItsShape(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview', 'stack'], Block::cards(new Cards([self::componentsCard()]))));
        $rows = $crawler->filter('.jm-card__row');

        static::assertSame(
            [['jm-visually-hidden', 'Warning'], ['jm-visually-hidden', 'Critical'], ['jm-visually-hidden', 'Unknown'], ['jm-visually-hidden', 'Healthy'], ['jm-visually-hidden', 'Healthy']],
            $rows->each(static fn(Crawler $row): array => [$row->children()->first()->attr('class'), $row->children()->first()->text()]),
        );
        static::assertSame(
            ['warn', 'bad', 'unknown', 'ok', 'ok'],
            $rows->each(static fn(Crawler $row): string => substr((string) $row->filter('.jm-card__dot')->attr('class'), \strlen('jm-card__dot jm-card__dot--'))),
        );
        static::assertSame(['true'], array_values(array_unique($rows->filter('span.jm-card__dot')->each(static fn(Crawler $dot): ?string => $dot->attr('aria-hidden')))));
        static::assertSame([1, 1, 1, 1, 1], $rows->each(static fn(Crawler $row): int => $row->filter('.jm-card__dot > svg')->count()), 'every tone is an icon of one size');
        static::assertSame(['false'], array_values(array_unique($rows->filter('.jm-card__dot > svg')->each(static fn(Crawler $icon): ?string => $icon->attr('focusable')))));
        static::assertSame(
            ['span.jm-visually-hidden', 'span.jm-card__dot jm-card__dot--bad', 'span.jm-card__line', 'span.jm-card__value'],
            $rows->eq(1)->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')),
        );
    }

    public function testAComponentNotDetectedEndsTheRowsWithItsReasonInViewAndAnEmptyRing(): void
    {
        $card = Card::ofRows('components', 'Components', [new CardRow('component-php', 'PHP', 'ok', value: '8.4.1', path: 'stack/php')], absent: [new AbsentComponent('PostgreSQL', 'No PostgreSQL Doctrine connection found.')]);
        $crawler = new Crawler($this->mapScreen(['overview', 'stack'], Block::cards(new Cards([$card]))));
        $rows = $crawler->filter('ul.jm-card__list > li.jm-card__item > .jm-card__row');

        static::assertSame(['a', 'div'], $rows->each(static fn(Crawler $row): string => $row->nodeName()));
        static::assertSame(
            ['span.jm-visually-hidden Not detected', 'span.jm-card__dot jm-card__dot--off ', 'span.jm-card__line PostgreSQL', 'span.jm-card__value No PostgreSQL Doctrine connection found.'],
            $rows->eq(1)->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()),
        );
        static::assertSame(['jm-card__row jm-card__row--absent', 'true', 1], [$rows->eq(1)->attr('class'), $rows->eq(1)->filter('.jm-card__dot')->attr('aria-hidden'), $rows->eq(1)->filter('.jm-card__dot > svg')->count()]);

        $alone = new Crawler($this->mapScreen(['overview', 'stack'], Block::cards(new Cards([Card::ofRows('components', 'Components', [], more: 'No component of the stack is read.', absent: [new AbsentComponent('PHP', 'turned off')])]))));

        static::assertSame(['ul', 'p'], $alone->filter('.jm-card__body')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
    }

    public function testAFigureCutKeepsItsLabelWholeAndItsValueOnOneLineWholeOnHover(): void
    {
        $address = str_repeat('redis-', 12) . 'host:40502';
        $crawler = new Crawler($this->mapScreen(['stack'], Block::detailRow(new DetailRow([new DetailCard('information', 'Redis information', [new DetailZone([new FigureList([new Figure('Address', $address, cut: true), new Figure('Port', '40502')])])])]))));
        $figures = $crawler->filter('.jm-dlist__figure');

        static::assertSame(['jm-dlist__figure jm-dlist__figure--cut', 'jm-dlist__figure'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertSame([$address, null], $figures->filter('.jm-dlist__value')->each(static fn(Crawler $value): ?string => $value->attr('title')));
    }

    public function testARowSaysReadingUnderItsNameAndNothingElse(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview', 'stack'], Block::cards(new Cards([self::componentsCard()]))));
        $rows = $crawler->filter('.jm-card__row');

        static::assertSame([0, 0, 1, 0, 0], $rows->each(static fn(Crawler $row): int => $row->filter('.jm-card__reading')->count()));
        static::assertSame(['span', 'Reading…'], [$rows->eq(2)->filter('.jm-card__reading')->nodeName(), $rows->eq(2)->filter('.jm-card__reading')->text()]);
        static::assertCount(0, $crawler->filter('.jm-card__message, .jm-card__messages'));
    }

    public function testARowIsALinkWithTheIdItIsGivenOnlyWhileItsScreenIsAvailable(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview', 'stack'], Block::cards(new Cards([self::componentsCard()]))));
        $rows = $crawler->filter('.jm-card__row');

        static::assertSame(['a', 'a', 'a', 'div', 'div'], $rows->each(static fn(Crawler $row): string => $row->nodeName()));
        static::assertSame(
            [['jm-component-php', '/host/page/stack/php?menu=3'], ['jm-component-mysql.main', '/host/page/stack/mysql?menu=3&instance=main'], ['jm-component-redis%3Acache', '/host/page/stack/redis?menu=3'], [null, null], [null, null]],
            $rows->each(static fn(Crawler $row): array => [$row->attr('id'), $row->attr('href')]),
        );

        $without = new Crawler($this->mapScreen(['overview'], Block::cards(new Cards([self::componentsCard()]))));

        static::assertSame(['div'], array_values(array_unique($without->filter('.jm-card__row')->each(static fn(Crawler $row): string => $row->nodeName()))));
        static::assertCount(0, $without->filter('.jm-card [id^="jm-component"], .jm-card [href]'));
        static::assertSame('Warning PHP 8.4.1', $without->filter('.jm-card__row')->first()->text(), 'its text stays without the link');
    }

    public function testARowLeadsToItsScreenOnlyWhileThatScreenIsAvailable(): void
    {
        $card = Card::ofRows('application', 'Application', [
            new CardRow('screen-cache', 'Cache', 'ok', value: '525', path: 'cache', query: ['period' => '1h']),
            new CardRow('screen-http', 'HTTP', 'bad', value: '84', path: 'http', query: ['period' => '1h']),
            new CardRow('screen-exceptions', 'Exceptions', 'ok', value: '7', path: 'exceptions', query: ['period' => '1h']),
        ]);
        $crawler = new Crawler($this->mapScreen(['overview', 'cache', 'http', 'exceptions'], Block::cards(new Cards([$card]))));

        static::assertSame(
            [['jm-screen-cache', '/host/page/cache?menu=3&period=1h'], ['jm-screen-http', '/host/page/http?menu=3&period=1h'], ['jm-screen-exceptions', '/host/page/exceptions?menu=3&period=1h']],
            $crawler->filter('a.jm-card__row')->each(static fn(Crawler $row): array => [(string) $row->attr('id'), (string) $row->attr('href')]),
        );

        $partly = new Crawler($this->mapScreen(['overview', 'http'], Block::cards(new Cards([$card]))));

        static::assertSame(['jm-screen-http'], $partly->filter('a.jm-card__row')->each(static fn(Crawler $row): string => (string) $row->attr('id')));
        static::assertSame(['div', 'a', 'div'], $partly->filter('.jm-card__row')->each(static fn(Crawler $row): string => $row->nodeName()));
    }

    public function testADetailIsShownWholeOnHoverAndARowWithoutDetailOrValueHasNeither(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview', 'stack'], Block::cards(new Cards([self::componentsCard()]))));
        $rows = $crawler->filter('.jm-card__row');

        static::assertSame([null, 'main', str_repeat('cache-', 13) . 'x', null, null], $rows->each(static fn(Crawler $row): ?string => $row->filter('.jm-card__detail')->count() > 0 ? $row->filter('.jm-card__detail')->attr('title') : null));
        static::assertSame(['main', str_repeat('cache-', 13) . 'x'], $rows->filter('span.jm-card__line > span.jm-card__detail')->each(static fn(Crawler $detail): string => $detail->text()));
        static::assertSame(['8.4.1', '8.4.3', null, '1.6.38', null], $rows->each(static fn(Crawler $row): ?string => $row->filter('.jm-card__value')->count() > 0 ? $row->filter('.jm-card__value')->text() : null));
        static::assertSame(['PHP', 'MySQL', 'Redis', 'Memcached', 'Apache'], $rows->filter('span.jm-card__line > span.jm-card__name')->each(static fn(Crawler $name): string => $name->text()));
    }

    public function testACardWithNeitherRowNoticeNorLineLeftOutIsItsHeadAlone(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview'], Block::cards(new Cards([Card::ofRows('application', 'Application', [])]))));

        static::assertSame(['div.jm-card__head'], $crawler->filter('section.jm-card')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['h2.jm-card__title'], $crawler->filter('.jm-card__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));

        $notice = new Crawler($this->mapScreen(['overview'], Block::cards(new Cards([Card::ofRows('components', 'Components', [], 'read now', new Notice('bad', 'The stack could not be read', 'Refused.'))]))));

        static::assertSame(['div.jm-notice jm-notice--bad'], $notice->filter('.jm-card__body')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
    }

    public function testACardOfSettingsShowsEachLabelAndValueWithItsKeyOnHover(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview'], Block::cards(new Cards([], [self::versionsCard(), self::settingsCard()]))));
        $card = $crawler->filter('section.jm-card--settings');

        static::assertSame(['jm-card jm-card--settings', 'jm-card-configuration'], [$card->attr('class'), $card->attr('aria-labelledby')]);
        static::assertSame(['h2.jm-card__title Configuration', 'code.jm-card__mention config/packages/jmonitor.yaml'], $card->filter('.jm-card__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        $settings = $card->filter('ul.jm-card__list > li.jm-card__setting');
        static::assertSame(
            [['Recording', 'on, flushed every 10 s', 'jmonitor.recording.enabled, jmonitor.recording.flush_interval'], ['Slow request', 'from 1 000 ms', 'jmonitor.recording.slow_threshold'], ['Storage', 'default', null]],
            $settings->each(static fn(Crawler $setting): array => [$setting->filter('span.jm-card__label')->text(), $setting->filter('span.jm-card__data')->text(), $setting->attr('title')]),
        );
        static::assertCount(0, $card->filter('.jm-card__mark, .jm-card__dot, .jm-card__row, .jm-card__more, .jm-notice'));
    }

    public function testACardOfVersionsShowsAMarkAfterAVersionAndALinkOnTheMarkGivenOne(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview'], Block::cards(new Cards([], [self::versionsCard(), self::settingsCard()]))));
        $card = $crawler->filter('section.jm-card--versions');

        static::assertSame(['jm-card jm-card--versions', 'jm-card-versions'], [$card->attr('class'), $card->attr('aria-labelledby')]);
        static::assertSame(['h2.jm-card__title Versions'], $card->filter('.jm-card__head')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class') . ' ' . $child->text()));
        static::assertSame(
            [
                ['span.jm-card__label', 'span.jm-card__data', 'span.jm-tag jm-tag--ok jm-card__mark'],
                ['span.jm-card__label', 'span.jm-card__data', 'a.jm-tag jm-tag--warn jm-card__mark'],
                ['span.jm-card__label', 'span.jm-card__data'],
            ],
            $card->filter('li.jm-card__setting')->each(static fn(Crawler $setting): array => $setting->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class'))),
        );
        static::assertSame(['jmonitor/jmonitor-bundle v3.0.0 Up to date', 'jmonitor/collector v2.6.0 2.7.0 available', 'acme/monitoring-fork dev-3.x'], $card->filter('li.jm-card__setting')->each(static fn(Crawler $setting): string => $setting->text()));
        static::assertSame('https://github.com/jmonitor/collector/releases/tag/2.7.0', $card->filter('a.jm-card__mark')->attr('href'));
        static::assertNull($card->filter('span.jm-card__mark')->attr('href'));
    }

    public function testCardsStandInAMainColumnThenASideOne(): void
    {
        $crawler = new Crawler($this->mapScreen(['overview', 'stack'], Block::cards(new Cards([self::componentsCard(), Card::ofRows('application', 'Application', [], 'last hour')], [self::versionsCard(), self::settingsCard()]))));
        $columns = $crawler->filter('.jm-screen > div.jm-columns > div.jm-columns__grid > div.jm-columns__col');

        static::assertSame([['components', 'application'], ['versions', 'configuration']], $columns->each(static fn(Crawler $column): array => $column->children('section.jm-card')->each(static fn(Crawler $card): string => substr((string) $card->attr('aria-labelledby'), \strlen('jm-card-')))));
        static::assertSame(['Components', 'Application', 'Versions', 'Configuration'], $crawler->filter('section.jm-card h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertSame(['jm-card-components', 'jm-card-application', 'jm-card-versions', 'jm-card-configuration'], $crawler->filter('section.jm-card h2')->each(static fn(Crawler $h2): string => (string) $h2->attr('id')));
        static::assertCount(1, $crawler->filter('h1'));

        $main = new Crawler($this->mapScreen(['overview', 'stack'], Block::cards(new Cards([self::componentsCard()]))));

        static::assertCount(1, $main->filter('.jm-columns__col'));
        static::assertCount(1, $main->filter('.jm-columns__col > .jm-card'));
    }

    public function testTheWebServerThatAnsweredIsAGreyTagWithItsIconAndItsWordsOnHoverAndForAScreenReader(): void
    {
        $html = $this->mapScreen(['overview'], Block::server('web-1'));
        $crawler = new Crawler($html);
        $tag = $crawler->filter('.jm-screen > div.jm-server > span.jm-server__tag');

        static::assertCount(1, $tag);
        static::assertSame('Web server that answered', $tag->attr('title'));
        static::assertSame(['svg', 'span'], $tag->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertSame(['jm-icon jm-icon--line', 'true'], [$tag->filter('svg')->attr('class'), $tag->filter('svg')->attr('aria-hidden')]);
        static::assertStringContainsString('<svg class="jm-icon jm-icon--line" viewBox="0 0 24 24"', $html);
        static::assertSame(['jm-visually-hidden', 'Web server that answered '], [$tag->children('span')->attr('class'), $tag->children('span')->text(normalizeWhitespace: false)]);
        static::assertSame('Web server that answered web-1', $tag->text());
    }

    public function testAHostGlobalDoesNotStandInForAVariableOfTheCardsOrOfTheWebServer(): void
    {
        $blocks = [Block::server('web-1'), Block::cards(new Cards([self::componentsCard(), Card::ofRows('application', 'Application', [])], [self::versionsCard(), self::settingsCard()]))];
        $context = ['page' => new Page(new StubBlockScreen('overview'), $blocks, Period::OneHour, '', '', []), 'path' => 'overview', 'screens' => ['overview', 'stack']];
        $expected = $this->render('_screen.html.twig', $context);
        $names = ['cards', 'column', 'card', 'words', 'mention', 'row', 'linked', 'element', 'message', 'mark', 'name', 'notice', 'block', 'section', 'page_title', 'screens', 'opening', 'lead_titles', 'tone', 'class'];
        $object = new \ArrayObject(['main' => [], 'side' => [], 'id' => 'x', 'title' => 'x', 'shape' => 'settings', 'rows' => [], 'mention' => 'x', 'code' => true, 'notice' => null, 'more' => 'x', 'name' => 'x', 'tone' => 'bad', 'detail' => 'x', 'value' => 'x', 'reading' => true, 'path' => 'stack', 'query' => [], 'text' => 'x', 'label' => 'x', 'hint' => 'x', 'mark' => null, 'link' => 'x', 'content' => null]);

        static::assertStringContainsString('/host/page/stack/mysql?menu=3&amp;instance=main', $expected);
        static::assertStringContainsString('class="jm-server"', $expected);
        foreach (['a string', ['overview', 'stack'], $object, new \stdClass(), true, false, null] as $global) {
            static::assertSame($expected, $this->render('_screen.html.twig', $context, array_fill_keys($names, $global)), get_debug_type($global));
        }
    }

    public function testTheTextsOfTheCardsAndOfTheWebServerAreEscapedInEveryPlace(): void
    {
        $h = self::HOSTILE;
        $html = $this->mapScreen(['overview', 'stack'], Block::server($h), Block::cards(new Cards(
            [Card::ofRows($h, $h, [new CardRow($h, $h, 'bad', $h, $h, true, 'stack/' . $h, [$h => $h])], $h, new Notice('warn', $h, $h), $h)],
            [Card::ofVersions($h, $h, [new CardSetting($h, $h, $h, new Mark('warn', $h), 'https://example.com/' . $h)]), Card::ofSettings($h, $h, [new CardSetting($h, $h, $h)], $h, true)],
        )));
        $crawler = new Crawler($html);

        static::assertStringNotContainsString('<b>', $html);
        static::assertStringNotContainsString('"x', $html);
        static::assertSame(['jm-card-%3Cb%3E%26%22x', 'jm-card-%3Cb%3E%26%22x', 'jm-card-%3Cb%3E%26%22x'], $crawler->filter('section.jm-card')->each(static fn(Crawler $card): string => (string) $card->attr('aria-labelledby')));
        static::assertSame('jm-%3Cb%3E%26%22x', $crawler->filter('a.jm-card__row')->attr('id'));
        static::assertSame([$h, $h, $h], [$crawler->filter('.jm-card__detail')->attr('title'), $crawler->filter('.jm-card__setting')->eq(0)->attr('title'), $crawler->filter('.jm-card__setting')->eq(1)->attr('title')]);
        static::assertSame('Web server that answered ' . $h, $crawler->filter('.jm-server__tag')->text());
        static::assertSame(22, substr_count($html, '&lt;b&gt;&amp;&quot;x'));
        static::assertSame('https://example.com/' . $h, $crawler->filter('a.jm-card__mark')->attr('href'));
        static::assertDoesNotMatchRegularExpression('/\sstyle=/', $html);
    }

    private static function componentsCard(): Card
    {
        return Card::ofRows('components', 'Components', [
            new CardRow('component-php', 'PHP', 'warn', value: '8.4.1', path: 'stack/php'),
            new CardRow('component-mysql.main', 'MySQL', 'bad', 'main', '8.4.3', path: 'stack/mysql', query: ['instance' => 'main']),
            new CardRow('component-redis:cache', 'Redis', 'unknown', str_repeat('cache-', 13) . 'x', reading: true, path: 'stack/redis'),
            new CardRow('component-memcached', 'Memcached', 'ok', value: '1.6.38'),
            new CardRow('component-apache', 'Apache', 'ok', path: 'missing'),
        ], 'read now', new Notice('warn', 'The live stack needs a working cache'), '2 more connections');
    }

    private static function versionsCard(): Card
    {
        return Card::ofVersions('versions', 'Versions', [
            new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0', mark: new Mark('ok', 'Up to date')),
            new CardSetting('jmonitor/collector', 'v2.6.0', mark: new Mark('warn', '2.7.0 available'), link: 'https://github.com/jmonitor/collector/releases/tag/2.7.0'),
            new CardSetting('acme/monitoring-fork', 'dev-3.x'),
        ]);
    }

    private static function settingsCard(): Card
    {
        return Card::ofSettings('configuration', 'Configuration', [
            new CardSetting('Recording', 'on, flushed every 10 s', 'jmonitor.recording.enabled, jmonitor.recording.flush_interval'),
            new CardSetting('Slow request', 'from 1 000 ms', 'jmonitor.recording.slow_threshold'),
            new CardSetting('Storage', 'default'),
        ], 'config/packages/jmonitor.yaml', true);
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

        return Block::section(new Section($id, $title, $rows === 0 ? [$tiles] : [$tiles, Block::table($table)], 'reads', 'desc', ['reads' => 'desc', 'name' => 'asc', 'problems' => 'desc']));
    }

    /** @return list<Tile> */
    private static function requestTiles(): array
    {
        return [
            new Tile('Requests', '1,284', series: [1, 4, 2, 6]),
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
            new Tile('Exceptions', '0', 'Errors your code did not recover from.'),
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
    private function tilesPage(array $blocks, ?Period $period = Period::OneHour): string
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

        return $twig->render('@Jmonitor/dashboard/' . $template, $context + ['urls' => new FakeHostUrls(), 'standalone' => false, 'host_header' => false, 'actions' => [], 'token' => null, 'screens' => ['stack'], 'modals' => [], 'in_modal' => false, 'under_modal' => false, 'hosts_modal' => false, 'detail' => null, 'detail_path' => null, 'modal' => null]);
    }

    private function page(ScreenView $view): Page
    {
        return new Page(new StubScreen(), $this->blocks($view), Period::OneHour, 'name', 'asc', (new StubScreen())->sorts());
    }

    /** @return list<Block> */
    private function blocks(ScreenView $view): array
    {
        return [...($view->tiles === [] ? [] : [Block::tiles($view->tiles)]), ...array_map(Block::table(...), $view->tables)];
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
